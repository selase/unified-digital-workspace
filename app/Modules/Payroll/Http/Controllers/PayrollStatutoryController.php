<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payroll\Http\Requests\ManageStatutoryRequest;
use App\Modules\Payroll\Models\PayrollContributionRule;
use App\Modules\Payroll\Models\PayrollTaxBand;
use App\Modules\Payroll\Models\PayrollTaxTable;
use App\Modules\Payroll\Services\StatutoryTables;
use App\Modules\Payroll\Support\Money;
use App\Modules\Payroll\Support\ResolvesPayrollTenant;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The organisation's own income tax tables and contribution rules, used by the "Custom" rule pack. */
final class PayrollStatutoryController extends Controller
{
    use ResolvesPayrollTenant;

    public function storeTable(ManageStatutoryRequest $request, StatutoryTables $tables): RedirectResponse
    {
        try {
            $bands = $tables->parseBands((string) $request->validated('bands'));
        } catch (DomainException $error) {
            return back()->withInput()->with('error', $error->getMessage());
        }

        $tables->createTable($this->tenantId($request), (string) $request->validated('code'), (string) $request->validated('name'), (string) $request->validated('period'), (string) $request->validated('effective_from'), $bands);

        return back()->with('success', 'Tax table saved. It applies to pay periods starting on or after its start date, for pay groups using the Custom rule pack.');
    }

    public function toggleTable(Request $request, string $table): RedirectResponse
    {
        $model = PayrollTaxTable::query()->where('tenant_id', $this->allow($request, 'payroll.manage'))->where('uuid', $table)->firstOrFail();
        $model->update(['is_active' => ! $model->is_active]);

        return back()->with('success', $model->is_active ? 'Tax table switched on.' : 'Tax table switched off.');
    }

    public function destroyTable(Request $request, string $table): RedirectResponse
    {
        $model = PayrollTaxTable::query()->where('tenant_id', $this->allow($request, 'payroll.manage'))->where('uuid', $table)->firstOrFail();
        PayrollTaxBand::query()->where('table_id', $model->id)->delete();
        $model->delete();

        return back()->with('success', 'Tax table removed. Payslips already approved keep the tax they were calculated with.');
    }

    public function storeRule(ManageStatutoryRequest $request): RedirectResponse
    {
        PayrollContributionRule::query()->create([
            'tenant_id' => $this->tenantId($request), 'code' => mb_strtoupper((string) $request->validated('code')), 'name' => $request->validated('name'), 'party' => $request->validated('party'),
            'rate_bp' => (int) round((float) $request->validated('rate') * 100), 'base' => $request->validated('base'), 'ceiling' => $request->filled('ceiling') ? Money::fromDecimal($request->validated('ceiling')) : null,
            'pre_tax' => $request->validated('party') === 'employee' && $request->boolean('pre_tax'), 'effective_from' => $request->validated('effective_from'),
            'effective_to' => $request->validated('effective_to'), 'is_active' => true,
        ]);

        return back()->with('success', 'Contribution rule saved.');
    }

    public function toggleRule(Request $request, string $rule): RedirectResponse
    {
        $model = PayrollContributionRule::query()->where('tenant_id', $this->allow($request, 'payroll.manage'))->where('uuid', $rule)->firstOrFail();
        $model->update(['is_active' => ! $model->is_active]);

        return back()->with('success', $model->is_active ? 'Contribution rule switched on.' : 'Contribution rule switched off.');
    }

    public function destroyRule(Request $request, string $rule): RedirectResponse
    {
        PayrollContributionRule::query()->where('tenant_id', $this->allow($request, 'payroll.manage'))->where('uuid', $rule)->firstOrFail()->delete();

        return back()->with('success', 'Contribution rule removed. Payslips already approved keep what they were calculated with.');
    }

    public function ghanaPreset(Request $request, StatutoryTables $tables): RedirectResponse
    {
        try {
            $tables->loadGhanaPreset($this->allow($request, 'payroll.manage'));
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Ghana figures loaded. Review them, have your accountant confirm the SSNIT rates, then choose the Custom rule pack on a pay group.');
    }
}
