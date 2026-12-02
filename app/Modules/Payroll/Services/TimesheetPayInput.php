<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use App\Modules\HrmsCore\Models\Attendance\Timesheet;
use App\Modules\HrmsCore\Models\Attendance\TimesheetEntry;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Support\HourlyPay;
use App\Modules\Payroll\Support\PayInput;
use App\Modules\Payroll\Support\PayInputProvider;

/**
 * Pays hourly groups from approved timesheets. Only entries dated inside the period count, and only on approved
 * timesheets. Overtime is judged on the whole timesheet week, in date order, and only the days inside the period are
 * paid, so a week split across two periods is neither over- nor under-counted.
 */
final class TimesheetPayInput implements PayInputProvider
{
    public function inputFor(PayrollRun $run, Employee $employee, PayProfile $profile): PayInput
    {
        $group = $run->group;
        if ($group->basis !== 'hourly' || $run->kind !== PayrollRun::REGULAR) {
            return new PayInput;
        }

        $warnings = [];
        $unapproved = Timesheet::query()->where('tenant_id', $run->tenant_id)->where('employee_id', $employee->id)
            ->whereIn('status', [Timesheet::STATUS_DRAFT, Timesheet::STATUS_SUBMITTED])
            ->whereHas('entries', fn ($query) => $query->whereBetween('work_date', [$run->period_start->toDateString(), $run->period_end->toDateString()]))->count();
        if ($unapproved > 0) {
            $warnings[] = $unapproved.' timesheet(s) not yet approved are not paid.';
        }

        $entries = TimesheetEntry::query()
            ->whereIn('timesheet_id', Timesheet::query()->where('tenant_id', $run->tenant_id)->where('employee_id', $employee->id)->where('status', Timesheet::STATUS_APPROVED)
                ->whereHas('entries', fn ($query) => $query->whereBetween('work_date', [$run->period_start->toDateString(), $run->period_end->toDateString()]))->select('id'))
            ->orderBy('work_date')->orderBy('id')->get()->groupBy('timesheet_id');

        if ($profile->hourly_rate === null || $profile->hourly_rate <= 0) {
            return new PayInput([], [...$warnings, 'No hourly rate is set for this employee.']);
        }

        $regular = 0;
        $overtime = 0;
        foreach ($entries as $weekEntries) {
            [$weekRegular, $weekOvertime] = HourlyPay::split($weekEntries, $run->period_start, $run->period_end, $group->overtime_after_minutes);
            $regular += $weekRegular;
            $overtime += $weekOvertime;
        }

        $items = HourlyPay::items($regular, $overtime, $profile, $group, 'time');

        return new PayInput($items, $warnings);
    }
}
