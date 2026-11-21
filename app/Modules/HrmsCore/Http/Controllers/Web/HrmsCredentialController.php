<?php

declare(strict_types=1);

namespace App\Modules\HrmsCore\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\HrmsCore\Http\Requests\Credentials\SaveCredentialTypeRequest;
use App\Modules\HrmsCore\Http\Requests\Credentials\SaveEmployeeCredentialRequest;
use App\Modules\HrmsCore\Models\Credentials\CredentialType;
use App\Modules\HrmsCore\Models\Credentials\EmployeeCredential;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\HrmsCore\Services\CredentialService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class HrmsCredentialController extends Controller
{
    public function index(Request $request, CredentialService $credentials): View
    {
        abort_unless($request->user()?->can('hrms.credentials.view'), 403);
        $tenantId = $this->tenantId($request);
        $status = (string) $request->query('status', 'all');
        $employeeId = $request->integer('employee') ?: null;

        $records = EmployeeCredential::query()->where('tenant_id', $tenantId)
            ->when($employeeId, fn ($query) => $query->where('employee_id', $employeeId))
            ->with(['employee:id,first_name,last_name,employee_staff_id', 'type:id,name,category,is_required'])
            ->orderByRaw('expires_on is null, expires_on')->get()
            ->when(in_array($status, [EmployeeCredential::STATUS_VALID, EmployeeCredential::STATUS_EXPIRING, EmployeeCredential::STATUS_EXPIRED], true),
                fn ($collection) => $collection->filter(fn (EmployeeCredential $credential): bool => $credential->statusOn() === $status))
            ->values();

        $employees = Employee::query()->where('tenant_id', $tenantId)->orderBy('first_name')->get(['id', 'tenant_id', 'first_name', 'last_name', 'employee_staff_id']);
        $notCleared = $employees->filter(fn (Employee $employee): bool => ! $credentials->isCleared($employee))->values();

        return view('hrms-core::credentials', [
            'records' => $records,
            'types' => CredentialType::query()->where('tenant_id', $tenantId)->orderBy('name')->get(),
            'employees' => $employees,
            'notCleared' => $notCleared,
            'status' => $status,
            'employeeId' => $employeeId,
            'canManage' => (bool) $request->user()?->can('hrms.credentials.manage'),
        ]);
    }

    public function storeType(SaveCredentialTypeRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $data = $request->validated();
        if (CredentialType::query()->where('tenant_id', $tenantId)->where('name', $data['name'])->exists()) {
            return back()->withInput()->with('error', 'A credential type with that name already exists.');
        }

        CredentialType::query()->create([
            'tenant_id' => $tenantId, 'name' => $data['name'], 'category' => $data['category'],
            'requires_expiry' => $request->boolean('requires_expiry'), 'is_required' => $request->boolean('is_required'), 'is_active' => true,
        ]);

        return back()->with('success', 'Credential type added.');
    }

    public function addStarterTypes(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->can('hrms.credentials.manage'), 403);
        $tenantId = $this->tenantId($request);
        $added = 0;
        foreach (CredentialType::STARTER_TYPES as $type) {
            $created = CredentialType::query()->firstOrCreate(['tenant_id' => $tenantId, 'name' => $type['name']], $type + ['is_required' => false, 'is_active' => true]);
            $added += $created->wasRecentlyCreated ? 1 : 0;
        }

        return back()->with('success', $added === 0 ? 'The common credential types are already in your list.' : $added.' common credential type(s) added. Mark the ones staff must hold as required.');
    }

    public function updateType(SaveCredentialTypeRequest $request, string $type): RedirectResponse
    {
        $model = $this->typeFor($request, $type);
        if (CredentialType::query()->where('tenant_id', $model->tenant_id)->where('name', $request->validated('name'))->whereKeyNot($model->id)->exists()) {
            return back()->withInput()->with('error', 'A credential type with that name already exists.');
        }
        $model->update([
            'name' => $request->validated('name'), 'category' => $request->validated('category'),
            'requires_expiry' => $request->boolean('requires_expiry'), 'is_required' => $request->boolean('is_required'),
            'is_active' => $request->boolean('is_active', true),
        ]);

        return back()->with('success', 'Credential type updated.');
    }

    public function store(SaveEmployeeCredentialRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $employee = Employee::query()->where('tenant_id', $tenantId)->findOrFail($request->integer('employee_id'));
        $type = CredentialType::query()->where('tenant_id', $tenantId)->where('is_active', true)->findOrFail($request->integer('credential_type_id'));
        if ($type->requires_expiry && ! $request->filled('expires_on')) {
            return back()->withInput()->with('error', $type->name.' needs an expiry date.');
        }

        $credential = EmployeeCredential::query()->create([
            'tenant_id' => $tenantId, 'employee_id' => $employee->id, 'credential_type_id' => $type->id,
            'reference_number' => $request->validated('reference_number'), 'issued_on' => $request->validated('issued_on'),
            'expires_on' => $request->validated('expires_on'), 'notes' => $request->validated('notes'),
        ]);
        $this->storeDocument($request, $credential);

        return back()->with('success', 'Credential recorded for '.$employee->first_name.' '.$employee->last_name.'.');
    }

    public function update(SaveEmployeeCredentialRequest $request, string $credential): RedirectResponse
    {
        $model = $this->credentialFor($request, $credential);
        $type = CredentialType::query()->where('tenant_id', $model->tenant_id)->findOrFail($request->integer('credential_type_id'));
        if ($type->requires_expiry && ! $request->filled('expires_on')) {
            return back()->withInput()->with('error', $type->name.' needs an expiry date.');
        }

        $dates = $request->safe()->only(['issued_on', 'expires_on']);
        $renewed = ($dates['expires_on'] ?? null) !== optional($model->expires_on)->toDateString();
        $model->update([
            'credential_type_id' => $type->id, 'reference_number' => $request->validated('reference_number'),
            'issued_on' => $dates['issued_on'] ?? null, 'expires_on' => $dates['expires_on'] ?? null, 'notes' => $request->validated('notes'),
            // A new expiry date is a different record to check, so verification starts again.
            'verified_by' => $renewed ? null : $model->verified_by, 'verified_at' => $renewed ? null : $model->verified_at,
        ]);
        $this->storeDocument($request, $model);

        return back()->with('success', 'Credential updated.');
    }

    public function verify(Request $request, string $credential): RedirectResponse
    {
        abort_unless($request->user()?->can('hrms.credentials.manage'), 403);
        $this->credentialFor($request, $credential)->update(['verified_by' => (string) $request->user()?->uuid, 'verified_at' => now()]);

        return back()->with('success', 'Marked as verified.');
    }

    public function document(Request $request, string $credential): StreamedResponse
    {
        abort_unless($request->user()?->can('hrms.credentials.view'), 403);
        $model = $this->credentialFor($request, $credential);
        abort_unless($model->document_path !== null && Storage::disk('tenant')->exists($model->document_path), 404);

        return Storage::disk('tenant')->download($model->document_path, $model->document_name ?? 'credential');
    }

    public function destroy(Request $request, string $credential): RedirectResponse
    {
        abort_unless($request->user()?->can('hrms.credentials.manage'), 403);
        $model = $this->credentialFor($request, $credential);
        if ($model->document_path !== null) {
            Storage::disk('tenant')->delete($model->document_path);
        }
        $model->delete();

        return back()->with('success', 'Credential removed.');
    }

    private function storeDocument(SaveEmployeeCredentialRequest $request, EmployeeCredential $credential): void
    {
        $file = $request->file('document');
        if ($file === null) {
            return;
        }
        if ($credential->document_path !== null) {
            Storage::disk('tenant')->delete($credential->document_path);
        }
        $path = Storage::disk('tenant')->putFile('hrms/credentials/'.$credential->tenant_id, $file);
        $credential->update(['document_path' => $path, 'document_name' => $file->getClientOriginalName()]);
    }

    private function credentialFor(Request $request, string $uuid): EmployeeCredential
    {
        return EmployeeCredential::query()->where('tenant_id', $this->tenantId($request))->where('uuid', $uuid)->firstOrFail();
    }

    private function typeFor(Request $request, string $uuid): CredentialType
    {
        return CredentialType::query()->where('tenant_id', $this->tenantId($request))->where('uuid', $uuid)->firstOrFail();
    }

    private function tenantId(Request $request): string
    {
        $tenantId = app(TenantContext::class)->activeTenantId() ?? $request->session()->get('active_tenant_id');
        abort_if(! is_string($tenantId) || $tenantId === '', 403, 'No active organisation.');

        return $tenantId;
    }
}
