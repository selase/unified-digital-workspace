<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Models\RunLine;
use App\Modules\Payroll\Support\ResolvesPayrollTenant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class PayslipController extends Controller
{
    use ResolvesPayrollTenant;

    /** Statuses in which an employee may see their own payslip: the run has been checked and approved. */
    private const VISIBLE_TO_EMPLOYEE = [PayrollRun::APPROVED, PayrollRun::LOCKED, PayrollRun::PAID];

    public function show(Request $request, string $run, string $line): View
    {
        $tenantId = $this->tenantId($request);
        $model = PayrollRun::query()->where('tenant_id', $tenantId)->where('uuid', $run)->firstOrFail();
        $payslip = RunLine::query()->where('tenant_id', $tenantId)->where('run_id', $model->id)->where('uuid', $line)->with('items')->firstOrFail();

        $isOwn = $this->myEmployeeId($request, $tenantId) === $payslip->employee_id;
        abort_unless($request->user()?->can('payroll.view') || ($isOwn && $request->user()?->can('payroll.payslips.own') && in_array($model->status, self::VISIBLE_TO_EMPLOYEE, true)), 403);

        return view('payroll::payslip', ['run' => $model->load('group'), 'line' => $payslip]);
    }

    public function mine(Request $request): View
    {
        $tenantId = $this->allow($request, 'payroll.payslips.own');
        $employeeId = $this->myEmployeeId($request, $tenantId);

        $lines = $employeeId === null ? collect() : RunLine::query()->where('tenant_id', $tenantId)->where('employee_id', $employeeId)
            ->whereHas('run', fn ($query) => $query->whereIn('status', self::VISIBLE_TO_EMPLOYEE))->with('run')->get()
            ->sortByDesc(fn (RunLine $line) => $line->run->period_start)->values();

        return view('payroll::my-payslips', ['lines' => $lines, 'linked' => $employeeId !== null]);
    }

    private function myEmployeeId(Request $request, string $tenantId): ?int
    {
        $id = Employee::query()->where('tenant_id', $tenantId)->where('user_id', $request->user()?->id)->value('id');

        return $id === null ? null : (int) $id;
    }
}
