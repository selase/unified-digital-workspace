<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Support;

use App\Modules\Payroll\Models\PayGroup;
use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Models\PayProfile;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** The pay rules shared by every source of worked hours: weekly overtime, and the earnings lines the hours turn into. */
final class HourlyPay
{
    /**
     * Splits one week's worked entries (already in date order) into regular and overtime minutes. Days outside the period still count
     * towards the weekly threshold but are not paid in this run, so a week split across two periods is neither over- nor under-counted.
     *
     * @param  Collection<int, object{work_date: CarbonInterface, minutes: int}>  $week
     * @return array{0: int, 1: int} [regular minutes, overtime minutes] inside the period
     */
    public static function split(Collection $week, CarbonInterface $periodStart, CarbonInterface $periodEnd, ?int $overtimeAfterMinutes): array
    {
        $regular = 0;
        $overtime = 0;
        $worked = 0;

        foreach ($week as $entry) {
            $before = $worked;
            $worked += $entry->minutes;
            if ($entry->work_date->lt($periodStart->copy()->startOfDay()) || $entry->work_date->gt($periodEnd->copy()->endOfDay())) {
                continue;
            }
            $over = $overtimeAfterMinutes === null ? 0 : max(0, $worked - max($before, $overtimeAfterMinutes));
            $overtime += $over;
            $regular += $entry->minutes - $over;
        }

        return [$regular, $overtime];
    }

    /** @return list<LineItem> */
    public static function items(int $regularMinutes, int $overtimeMinutes, PayProfile $profile, PayGroup $group, string $source): array
    {
        $items = [];
        if ($regularMinutes > 0) {
            $items[] = new LineItem('HRS', 'Regular hours ('.self::hours($regularMinutes).')', PayItem::EARNING, $source, intdiv($regularMinutes * $profile->hourly_rate + 30, 60), taxable: true, pensionable: true, minutes: $regularMinutes);
        }
        if ($overtimeMinutes > 0) {
            $items[] = new LineItem('OT', 'Overtime ('.self::hours($overtimeMinutes).')', PayItem::EARNING, $source, intdiv($overtimeMinutes * $profile->hourly_rate * $group->overtime_rate + 300_000, 600_000), taxable: true, pensionable: false, minutes: $overtimeMinutes);
        }

        return $items;
    }

    public static function hours(int $minutes): string
    {
        return mb_rtrim(mb_rtrim(number_format($minutes / 60, 2), '0'), '.').' h';
    }
}
