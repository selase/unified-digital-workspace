<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\TenantModule;
use App\Modules\Beneficiaries\Services\BeneficiaryService;
use App\Modules\Finance\Models\FinContact;
use App\Modules\HomeCare\Http\Requests\ContactRequest;
use App\Modules\HomeCare\Http\Requests\SaveClientRequest;
use App\Modules\HomeCare\Models\HcCaregiver;
use App\Modules\HomeCare\Models\HcCarePlan;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcClientBilling;
use App\Modules\HomeCare\Models\HcClientPreference;
use App\Modules\HomeCare\Models\HcClientScheduling;
use App\Modules\HomeCare\Models\HcContact;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitTemplate;
use App\Modules\HomeCare\Models\HcVisitType;
use App\Modules\HomeCare\Services\ClientService;
use App\Modules\HomeCare\Services\FamilyPortal;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use App\Modules\HrmsCore\Models\Employees\Employee;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ClientController extends Controller
{
    use ResolvesHomeCareTenant;

    public function index(Request $request): View
    {
        $tenantId = $this->allow($request, 'homecare.view');
        $status = (string) $request->query('status', '');
        $search = mb_trim((string) $request->query('q', ''));

        $clients = HcClient::query()->where('tenant_id', $tenantId)->with('beneficiary:id,full_name,reference,phone')
            ->when(array_key_exists($status, HcClient::STATUSES), fn ($query) => $query->where('status', $status))
            ->when($search !== '', fn ($query) => $query->whereHas('beneficiary', fn ($inner) => $inner->where('full_name', 'ilike', '%'.$search.'%')))
            ->latest('id')->get();

        $activePlans = HcCarePlan::query()->where('tenant_id', $tenantId)->where('status', HcCarePlan::ACTIVE)->whereIn('client_id', $clients->pluck('id'))->get()->keyBy('client_id');

        return view('home-care::clients.index', [
            'clients' => $clients, 'plans' => $activePlans, 'status' => $status, 'search' => $search,
            'canManage' => (bool) $request->user()?->can('homecare.manage'),
        ]);
    }

    public function store(SaveClientRequest $request, ClientService $clients): RedirectResponse
    {
        $data = $request->validated();
        $client = $clients->create(
            $this->tenantId($request), $data['full_name'],
            ['date_of_birth' => $data['date_of_birth'] ?? null, 'gender' => $data['gender'] ?? null, 'phone' => $data['phone'] ?? null],
            $this->profile($request), $this->actorId($request),
        );

        return redirect()->route('home-care.clients.show', $client->uuid)->with('success', 'Client added. Record their consent on the Beneficiaries record before sharing their details.');
    }

    public function show(Request $request, string $client, BeneficiaryService $beneficiaries): View
    {
        $tenantId = $this->allow($request, 'homecare.view');
        $model = $this->clientFor($tenantId, $client);
        $beneficiaries->log($tenantId, $this->actorId($request), 'viewed', $model->beneficiary, 'home care profile');
        $clinical = (bool) $request->user()?->can('homecare.clinical');

        return view('home-care::clients.show', [
            'client' => $model, 'person' => $model->beneficiary,
            'contacts' => $model->contacts()->orderByDesc('is_emergency')->orderBy('name')->get(),
            'assessments' => $clinical ? $model->assessments()->with('assessor:id,first_name,last_name')->orderByDesc('version')->get() : collect(),
            'plans' => $clinical ? $model->plans()->with('tasks')->orderByDesc('version')->get() : collect(),
            'employees' => $clinical ? Employee::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('first_name')->get(['id', 'tenant_id', 'first_name', 'last_name']) : collect(),
            'portal' => $this->portalStatus($tenantId, $model),
            'schedule' => $request->user()?->can('homecare.schedule.view') ? $this->scheduleData($request, $tenantId, $model) : null,
            'billing' => $request->user()?->can('homecare.billing') && TenantModule::query()->where('tenant_id', $tenantId)->where('module_slug', 'finance')->where('is_enabled', true)->exists() ? [
                'contacts' => FinContact::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
                'current' => HcClientBilling::query()->where('client_id', $model->id)->first(),
            ] : null,
            'can' => [
                'manage' => (bool) $request->user()?->can('homecare.manage'), 'clinical' => $clinical,
                'sensitive' => (bool) $request->user()?->can('homecare.sensitive'),
            ],
        ]);
    }

    public function update(SaveClientRequest $request, string $client, ClientService $clients): RedirectResponse
    {
        $model = $this->clientFor($this->tenantId($request), $client);
        $clients->updateProfile($model, $this->profile($request), (bool) $request->user()?->can('homecare.sensitive'), $this->actorId($request));

        return back()->with('success', 'Profile saved.');
    }

    public function status(Request $request, string $client, ClientService $clients): RedirectResponse
    {
        $tenantId = $this->allow($request, 'homecare.manage');

        try {
            $clients->setStatus($this->clientFor($tenantId, $client), (string) $request->input('status'), $this->actorId($request));
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Status updated.');
    }

    public function addContact(ContactRequest $request, string $client, ClientService $clients): RedirectResponse
    {
        $clients->addContact($this->clientFor($this->tenantId($request), $client), [
            'name' => $request->validated('name'), 'relationship' => $request->validated('relationship'),
            'phone' => $request->validated('phone'), 'email' => $request->validated('email'),
            'is_emergency' => $request->boolean('is_emergency'), 'may_receive_updates' => $request->boolean('may_receive_updates'),
        ]);

        return back()->with('success', 'Contact added.');
    }

    public function removeContact(Request $request, string $client, string $contact, ClientService $clients): RedirectResponse
    {
        $tenantId = $this->allow($request, 'homecare.manage');
        $model = $this->clientFor($tenantId, $client);

        try {
            $clients->removeContact($model, HcContact::query()->where('tenant_id', $tenantId)->where('uuid', $contact)->firstOrFail());
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Contact removed.');
    }

    /** @return array{url: string, problems: array<int, string|null>} */
    private function portalStatus(string $tenantId, HcClient $client): array
    {
        $family = app(FamilyPortal::class);
        $slug = (string) Tenant::query()->whereKey($tenantId)->value('slug');

        return [
            'url' => route('home-care.family.login', ['tenant' => $slug]),
            'problems' => $client->contacts()->get()->mapWithKeys(fn (HcContact $contact): array => [$contact->id => $contact->may_receive_updates ? $family->problem($contact) : null])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function scheduleData(Request $request, string $tenantId, HcClient $client): array
    {
        $caregiverIds = HcCaregiver::query()->where('tenant_id', $tenantId)->where('is_active', true)->pluck('employee_id');
        $preferences = HcClientPreference::query()->where('client_id', $client->id)->get()->groupBy('kind');

        return [
            'canManage' => (bool) $request->user()?->can('homecare.schedule.manage'),
            'timezone' => app(ScheduleSettings::class)->for($tenantId)->timezone,
            'types' => HcVisitType::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(),
            'templates' => HcVisitTemplate::query()->where('client_id', $client->id)->where('is_active', true)->with(['type', 'defaultEmployee:id,tenant_id,first_name,last_name'])->orderBy('id')->get(),
            'visits' => HcVisit::query()->where('client_id', $client->id)->where('status', '!=', HcVisit::CANCELLED)->where('starts_at', '>=', now())->with(['type', 'employee:id,tenant_id,first_name,last_name'])->orderBy('starts_at')->limit(15)->get(),
            'caregivers' => Employee::query()->where('tenant_id', $tenantId)->whereIn('id', $caregiverIds)->orderBy('first_name')->get(['id', 'tenant_id', 'first_name', 'last_name']),
            'preferred' => ($preferences[HcClientPreference::PREFERRED] ?? collect())->pluck('employee_id')->all(),
            'avoid' => ($preferences[HcClientPreference::AVOID] ?? collect())->pluck('employee_id')->all(),
            'gender' => HcClientScheduling::query()->where('client_id', $client->id)->value('preferred_caregiver_gender'),
        ];
    }

    /** @return array<string, mixed> */
    private function profile(SaveClientRequest $request): array
    {
        return [
            ...$request->safe()->only(['address_line1', 'address_line2', 'area', 'city', 'directions', 'access_instructions', 'language', 'care_needs']),
            'hazards' => array_values($request->validated('hazards') ?? []),
        ];
    }
}
