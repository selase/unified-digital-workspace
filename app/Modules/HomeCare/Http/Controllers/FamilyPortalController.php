<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Mail\Portal\PortalLinkMail;
use App\Models\Tenant;
use App\Modules\Beneficiaries\Services\BeneficiaryService;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\Finance\Services\OnlinePaymentService;
use App\Modules\Finance\Support\ActivateTenant;
use App\Modules\HomeCare\Models\HcContact;
use App\Modules\HomeCare\Services\FamilyPortal;
use App\Services\ModuleManager;
use App\Services\Portal\PortalLinkService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** The family member's own page: when care visits are planned, whether they happened, and the invoice if they are the payer. */
final class FamilyPortalController extends Controller
{
    private const KIND = 'family';

    public function login(string $tenant): View
    {
        return view('home-care::family.login', ['tenant' => $this->tenant($tenant), 'sent' => false]);
    }

    public function sendLink(Request $request, string $tenant, PortalLinkService $portal, FamilyPortal $family): View
    {
        $model = $this->tenant($tenant);
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'website' => ['nullable', 'max:0']], ['email.required' => 'Enter the email address the care team has for you.']);

        if ($portal->allowRequest($request)) {
            foreach ($family->contactsForEmail($model->id, $data['email'])->take(5) as $contact) {
                try {
                    Mail::to($contact->email)->send(new PortalLinkMail(
                        $contact->name, $this->organisation($model),
                        $portal->link('home-care.family.enter', ['tenant' => $model->slug, 'contact' => $contact->uuid]),
                        'see when care visits are planned and whether they happened', PortalLinkService::LINK_MINUTES,
                    ));
                } catch (Throwable $error) {
                    report($error);
                }
            }
        }

        // The same answer whether or not the address is known, so the form cannot be used to find out who is a contact.
        return view('home-care::family.login', ['tenant' => $model, 'sent' => true]);
    }

    public function enter(Request $request, string $tenant, string $contact, PortalLinkService $portal, FamilyPortal $family, BeneficiaryService $beneficiaries): Response|RedirectResponse
    {
        $model = $this->tenant($tenant);
        $record = HcContact::query()->where('tenant_id', $model->id)->where('uuid', $contact)->with('client.beneficiary')->first();

        if (! $record instanceof HcContact || ! $family->isEligible($record) || ! $portal->consume($request)) {
            return response()->view('home-care::family.login', ['tenant' => $model, 'sent' => false, 'problem' => 'That link has already been used or has expired. Request a new one.'], 403);
        }

        $portal->establish($request, self::KIND, $model->id, $record->id);
        $beneficiaries->log($model->id, null, 'viewed', $record->client->beneficiary, 'family portal sign-in: '.$record->name);

        return redirect()->route('home-care.family.me', ['tenant' => $model->slug]);
    }

    public function me(Request $request, string $tenant, PortalLinkService $portal, FamilyPortal $family, BeneficiaryService $beneficiaries, OnlinePaymentService $online): View|RedirectResponse
    {
        $model = $this->tenant($tenant);
        $contact = $this->signedIn($request, $model, $portal, $family);
        if (! $contact instanceof HcContact) {
            return redirect()->route('home-care.family.login', ['tenant' => $model->slug]);
        }

        $beneficiaries->log($model->id, null, 'viewed', $contact->client->beneficiary, 'family portal page: '.$contact->name);
        $summary = $family->summary($contact);

        return view('home-care::family.me', [
            'tenant' => $model, 'organisation' => $this->organisation($model), 'contact' => $contact, 'summary' => $summary,
            'currency' => app(FinanceSettings::class)->for($model->id)->base_currency,
            'payUrls' => $summary['invoices']->mapWithKeys(fn ($invoice): array => [$invoice->id => $invoice->status !== 'paid' && $online->canCollect($invoice) ? $online->paymentUrl($invoice) : null])->all(),
        ]);
    }

    public function logout(Request $request, string $tenant, PortalLinkService $portal): RedirectResponse
    {
        $model = $this->tenant($tenant);
        $portal->forget($request, self::KIND, $model->id);

        return redirect()->route('home-care.family.login', ['tenant' => $model->slug]);
    }

    private function signedIn(Request $request, Tenant $tenant, PortalLinkService $portal, FamilyPortal $family): ?HcContact
    {
        $id = $portal->current($request, self::KIND, $tenant->id);
        $contact = $id === null ? null : HcContact::query()->where('tenant_id', $tenant->id)->with('client.beneficiary')->find($id);

        return $contact instanceof HcContact && $family->isEligible($contact) ? $contact : null;
    }

    private function organisation(Tenant $tenant): string
    {
        return app(FinanceSettings::class)->for($tenant->id)->legal_name ?: $tenant->name;
    }

    private function tenant(string $slug): Tenant
    {
        $tenant = Tenant::query()->where('slug', $slug)->firstOrFail();
        abort_unless(app(ModuleManager::class)->isEnabledForTenant('home-care', $tenant), 404);
        ActivateTenant::for($tenant);

        return $tenant;
    }
}
