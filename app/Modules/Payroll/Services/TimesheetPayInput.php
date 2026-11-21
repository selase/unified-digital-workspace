<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use App\Modules\HrmsCore\Models\Attendance\Timesheet;
use App\Modules\HrmsCore\Models\Attendance\TimesheetEntry;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Support\LineItem;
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

        $threshold = $group->overtime_after_minutes;
        $regular = 0;
        $overtime = 0;
        foreach ($entries as $weekEntries) {
            $worked = 0;
            foreach ($weekEntries as $entry) {
                $before = $worked;
                $worked += $entry->minutes;
                if ($entry->work_date->lt($run->period_start->copy()->startOfDay()) || $entry->work_date->gt($run->period_end->copy()->endOfDay())) {
                    continue;
                }
                $over = $threshold === null ? 0 : max(0, $worked - max($before, $threshold));
                $overtime += $over;
                $regular += $entry->minutes - $over;
            }
        }

        $items = [];
        if ($regular > 0) {
            $items[] = new LineItem('HRS', 'Regular hours ('.$this->hours($regular).')', PayItem::EARNING, 'time', intdiv($regular * $profile->hourly_rate + 30, 60), taxable: true, pensionable: true);
        }
        if ($overtime > 0) {
            $items[] = new LineItem('OT', 'Overtime ('.$this->hours($overtime).')', PayItem::EARNING, 'time', intdiv($overtime * $profile->hourly_rate * $group->overtime_rate + 300_000, 600_000), taxable: true, pensionable: false);
        }

        return new PayInput($items, $warnings);
    }

    private function hours(int $minutes): string
    {
        return mb_rtrim(mb_rtrim(number_format($minutes / 60, 2), '0'), '.').' h';
    }
}
