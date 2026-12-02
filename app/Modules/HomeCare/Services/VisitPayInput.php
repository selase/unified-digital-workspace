<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Support\HourlyPay;
use App\Modules\Payroll\Support\PayInput;
use App\Modules\Payroll\Support\PayInputProvider;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Pays hourly for the approved minutes of Home Care visits, for groups paid by "visit hours". Only visits that were approved
 * (automatically or by a coordinator) count, by the local date they started on. Visits still under review are reported, not paid.
 */
final class VisitPayInput implements PayInputProvider
{
    private const PAID = [HcVisit::REVIEW_AUTO, HcVisit::REVIEW_APPROVED, HcVisit::REVIEW_ADJUSTED];

    public function __construct(private readonly ScheduleSettings $settings) {}

    public function inputFor(PayrollRun $run, Employee $employee, PayProfile $profile): PayInput
    {
        $group = $run->group;
        if ($group->basis !== 'visit_hours' || $run->kind !== PayrollRun::REGULAR) {
            return new PayInput;
        }

        $timezone = $this->settings->for($run->tenant_id)->timezone ?? 'UTC';
        $periodStart = CarbonImmutable::parse($run->period_start->toDateString(), $timezone)->startOfDay();
        $periodEnd = CarbonImmutable::parse($run->period_end->toDateString(), $timezone)->endOfDay();
        $weeksFrom = $periodStart->startOfWeek(CarbonInterface::MONDAY);
        $weeksTo = $periodEnd->endOfWeek(CarbonInterface::SUNDAY);

        $warnings = [];
        $waiting = HcVisit::query()->where('tenant_id', $run->tenant_id)->where('employee_id', $employee->id)->where('status', HcVisit::ASSIGNED)
            ->where('review_status', HcVisit::REVIEW_NEEDS)->whereBetween('starts_at', [$periodStart->utc(), $periodEnd->utc()])->count();
        if ($waiting > 0) {
            $warnings[] = $waiting.' visit(s) awaiting review are not paid yet.';
        }
        if ($profile->hourly_rate === null || $profile->hourly_rate <= 0) {
            return new PayInput([], [...$warnings, 'No hourly rate is set for this employee.']);
        }

        $visits = HcVisit::query()->where('tenant_id', $run->tenant_id)->where('employee_id', $employee->id)->where('status', HcVisit::ASSIGNED)
            ->whereIn('review_status', self::PAID)->where('approved_minutes', '>', 0)->whereBetween('starts_at', [$weeksFrom->utc(), $weeksTo->utc()])->orderBy('starts_at')->get();

        $weeks = $visits->map(fn (HcVisit $visit): object => (object) [
            'work_date' => CarbonImmutable::parse($visit->starts_at->copy()->timezone($timezone)->toDateString()), 'minutes' => (int) $visit->approved_minutes,
            'week' => $visit->starts_at->copy()->timezone($timezone)->startOfWeek(CarbonInterface::MONDAY)->toDateString(),
        ])->groupBy('week');

        $regular = 0;
        $overtime = 0;
        foreach ($weeks as $week) {
            [$weekRegular, $weekOvertime] = HourlyPay::split($week, $run->period_start, $run->period_end, $group->overtime_after_minutes);
            $regular += $weekRegular;
            $overtime += $weekOvertime;
        }

        return new PayInput(HourlyPay::items($regular, $overtime, $profile, $group, 'visits'), $warnings);
    }
}
