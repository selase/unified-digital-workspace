<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Support;

use App\Modules\HomeCare\Models\HcSetting;
use App\Modules\HomeCare\Models\HcVisit;
use Carbon\CarbonInterface;

/**
 * Decides whether a worked visit is clean enough to approve on its own. An empty list means clean; otherwise each
 * code names a reason a coordinator should look at the visit (see `HcVisit::REASONS`).
 */
final class CleanVisitTest
{
    /**
     * @param  list<string>  $flags  Facts recorded when events arrived: `outside_window`, `clock_adjusted`.
     * @return list<string>
     */
    public static function evaluate(HcVisit $visit, HcSetting $settings, array $flags = [], ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $reasons = [];

        if ($visit->incidents()->exists()) {
            $reasons[] = 'incident';
        }
        if ($visit->outcome === HcVisit::OUTCOME_NOT_DELIVERED) {
            $reasons[] = 'not_delivered';
        }
        if ($visit->outcome === HcVisit::OUTCOME_MISSED && $visit->checked_in_at === null) {
            $reasons[] = 'not_started';
        }
        if ($visit->checked_in_at !== null && $visit->checked_out_at === null && $visit->outcome !== HcVisit::OUTCOME_NOT_DELIVERED
            && $now->gt($visit->ends_at->copy()->addMinutes($settings->checkout_grace_minutes))) {
            $reasons[] = 'not_closed';
        }
        foreach (['outside_window', 'clock_adjusted'] as $flag) {
            if (in_array($flag, $flags, true)) {
                $reasons[] = $flag;
            }
        }

        if ($visit->outcome === HcVisit::OUTCOME_COMPLETED && $visit->checked_in_at !== null && $visit->checked_out_at !== null) {
            if ($visit->checked_in_at->gt($visit->starts_at->copy()->addMinutes($settings->late_after_minutes))) {
                $reasons[] = 'late_start';
            }

            $booked = (int) $visit->starts_at->diffInMinutes($visit->ends_at);
            $worked = (int) $visit->worked_minutes;
            if ($booked > 0 && ($booked - $worked) * 100 > $booked * $settings->duration_tolerance_percent) {
                $reasons[] = 'short_visit';
            }
            if ($booked > 0 && ($worked - $booked) * 100 > $booked * $settings->duration_tolerance_percent) {
                $reasons[] = 'long_visit';
            }
            if ($visit->tasks()->where('done', false)->exists()) {
                $reasons[] = 'tasks_incomplete';
            }
            if ($settings->location_mode === 'required' && ($visit->check_in_lat === null || $visit->check_out_lat === null)) {
                $reasons[] = 'no_location';
            }
        }

        return array_values(array_unique($reasons));
    }
}
