<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use App\Models\Tenant;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Mail\PayslipReadyMail;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Models\PayrollSettings;
use App\Modules\Payroll\Models\RunLine;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Emails each employee once that their payslip is ready. A payslip already announced is never announced again. */
final class PayslipNotifier
{
    public function enabled(string $tenantId): bool
    {
        return PayrollSettings::query()->where('tenant_id', $tenantId)->value('email_payslips') ?? true;
    }

    /** Returns how many emails were sent. */
    public function notifyRun(PayrollRun $run): int
    {
        if (! $this->enabled($run->tenant_id)) {
            return 0;
        }

        $run->loadMissing('group');
        $organisation = (string) Tenant::query()->whereKey($run->tenant_id)->value('name');
        $sent = 0;

        foreach (RunLine::query()->where('run_id', $run->id)->whereNull('payslip_emailed_at')->get() as $line) {
            $employee = Employee::query()->where('tenant_id', $run->tenant_id)->find($line->employee_id);
            $email = mb_trim((string) $employee?->email);
            if ($email === '') {
                continue;
            }

            try {
                Mail::to($email)->send(new PayslipReadyMail(
                    $line->employee_name, $organisation, $run->period_start->format('j M').' to '.$run->period_end->format('j M Y'), $run->pay_date->format('j M Y'),
                    route('payroll.payslips.mine'),
                ));
                $line->forceFill(['payslip_emailed_at' => now()])->save();
                $sent++;
            } catch (Throwable $error) {
                report($error);
            }
        }

        return $sent;
    }
}
