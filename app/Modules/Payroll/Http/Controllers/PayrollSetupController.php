<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Http\Requests\SaveGroupRequest;
use App\Modules\Payroll\Http\Requests\SaveItemRequest;
use App\Modules\Payroll\Http\Requests\SaveProfileRequest;
use App\Modules\Payroll\Models\PayGroup;
use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\RulePacks\RulePackRegistry;
use App\Modules\Payroll\Support\Money;
use App\Modules\Payroll\Support\ResolvesPayrollTenant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class PayrollSetupController extends Controller
{
    use ResolvesPayrollTenant;

    public function index(Request $request, RulePackRegistry $packs): View
    {
        $tenantId = $this->allow($request, 'payroll.view');

        return view('payroll::setup', [
            'groups' => PayGroup::query()->where('tenant_id', $tenantId)->withCount('profiles')->orderBy('name')->get(),
            'items' => PayItem::query()->where('tenant_id', $tenantId)->orderBy('kind')->orderBy('code')->get(),
            'profiles' => PayProfile::query()->where('tenant_id', $tenantId)->with(['employee:id,first_name,last_name,employee_staff_id', 'group:id,name'])->get()
                ->sortBy(fn (PayProfile $profile): string => (string) $profile->employee?->first_name)->values(),
            'employees' => Employee::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('first_name')->get(['id', 'tenant_id', 'first_name', 'last_name', 'employee_staff_id']),
            'packs' => $packs->options(),
            'canManage' => (bool) $request->user()?->can('payroll.manage'),
        ]);
    }

    public function storeGroup(SaveGroupRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $data = $request->validated();
        if (PayGroup::query()->where('tenant_id', $tenantId)->where('name', $data['name'])->exists()) {
            return back()->withInput()->with('error', 'A pay group with that name already exists.');
        }

        PayGroup::query()->create([
            'tenant_id' => $tenantId, 'name' => $data['name'], 'currency' => mb_strtoupper($data['currency']), 'rule_pack' => $data['rule_pack'],
            ...$this->timeSettings($request),
            'separate_approver' => $request->boolean('separate_approver', true), 'is_active' => true,
        ]);

        return back()->with('success', 'Pay group created.');
    }

    public function updateGroup(SaveGroupRequest $request, string $group): RedirectResponse
    {
        $model = PayGroup::query()->where('tenant_id', $this->tenantId($request))->where('uuid', $group)->firstOrFail();
        if (PayGroup::query()->where('tenant_id', $model->tenant_id)->where('name', $request->validated('name'))->whereKeyNot($model->id)->exists()) {
            return back()->withInput()->with('error', 'A pay group with that name already exists.');
        }
        $model->update([
            'name' => $request->validated('name'), 'currency' => mb_strtoupper($request->validated('currency')), 'rule_pack' => $request->validated('rule_pack'),
            ...$this->timeSettings($request),
            'separate_approver' => $request->boolean('separate_approver'), 'is_active' => $request->boolean('is_active', true),
        ]);

        return back()->with('success', 'Pay group updated. Runs already started keep the rules they began with.');
    }

    public function storeItem(SaveItemRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        if (PayItem::query()->where('tenant_id', $tenantId)->where('code', mb_strtoupper($request->validated('code')))->exists()) {
            return back()->withInput()->with('error', 'A pay item with that code already exists.');
        }
        $this->assertGroupBelongs($request, $tenantId);
        PayItem::query()->create($this->itemPayload($request) + ['tenant_id' => $tenantId]);

        return back()->with('success', 'Pay item created.');
    }

    public function updateItem(SaveItemRequest $request, string $item): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $this->assertGroupBelongs($request, $tenantId);
        $model = PayItem::query()->where('tenant_id', $tenantId)->where('uuid', $item)->firstOrFail();
        if (PayItem::query()->where('tenant_id', $tenantId)->where('code', mb_strtoupper($request->validated('code')))->whereKeyNot($model->id)->exists()) {
            return back()->withInput()->with('error', 'A pay item with that code already exists.');
        }
        $model->update($this->itemPayload($request));

        return back()->with('success', 'Pay item updated. It applies from the next calculation; approved runs are not changed.');
    }

    public function saveProfile(SaveProfileRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $employee = Employee::query()->where('tenant_id', $tenantId)->findOrFail($request->integer('employee_id'));
        $group = PayGroup::query()->where('tenant_id', $tenantId)->findOrFail($request->integer('pay_group_id'));

        PayProfile::query()->updateOrCreate(
            ['tenant_id' => $tenantId, 'employee_id' => $employee->id],
            [
                'pay_group_id' => $group->id,
                'basic_override' => $request->filled('basic_override') ? Money::fromDecimal($request->input('basic_override')) : null,
                'hourly_rate' => $request->filled('hourly_rate') ? Money::fromDecimal($request->input('hourly_rate')) : null,
                'is_payable' => $request->boolean('is_payable', true),
            ],
        );

        return back()->with('success', $employee->first_name.' '.$employee->last_name.' is set up for '.$group->name.'.');
    }

    /** @return array{basis: string, overtime_after_minutes: int|null, overtime_rate: int} */
    private function timeSettings(SaveGroupRequest $request): array
    {
        return [
            'basis' => $request->validated('basis'),
            'overtime_after_minutes' => $request->filled('overtime_hours') ? (int) round(((float) $request->input('overtime_hours')) * 60) : null,
            'overtime_rate' => $request->filled('overtime_percent') ? (int) round(((float) $request->input('overtime_percent')) * 100) : 15000,
        ];
    }

    /** @return array<string, mixed> */
    private function itemPayload(SaveItemRequest $request): array
    {
        $data = $request->validated();
        $isPercent = $data['calc'] === PayItem::CALC_PERCENT;

        return [
            'code' => mb_strtoupper($data['code']), 'name' => $data['name'], 'kind' => $data['kind'], 'calc' => $data['calc'], 'base' => $data['base'],
            'value' => $isPercent ? (int) round(((float) $data['amount']) * 100) : Money::fromDecimal($data['amount']),
            'pay_group_id' => $data['pay_group_id'] ?? null,
            'is_taxable' => $request->boolean('is_taxable'), 'is_pensionable' => $request->boolean('is_pensionable'),
            'auto_apply' => $request->boolean('auto_apply'), 'is_active' => $request->boolean('is_active', true),
        ];
    }

    private function assertGroupBelongs(Request $request, string $tenantId): void
    {
        if ($request->filled('pay_group_id')) {
            PayGroup::query()->where('tenant_id', $tenantId)->findOrFail($request->integer('pay_group_id'));
        }
    }
}
