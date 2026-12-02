<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Models\Tenant;
use App\Modules\HomeCare\Models\HcVisit;
use App\Services\Alerts\AlertDispatcher;
use App\Services\Alerts\AlertEvent;
use Carbon\CarbonInterface;

/**
 * Runs every few minutes. Tells the office once when an assigned visit has not been started, is overdue, or was never closed,
 * and puts those visits in front of a coordinator. It never changes a decision a coordinator has already made.
 */
final class VisitWatcher
{
    private const LOOKBACK_HOURS = 72;

    public function __construct(
        private readonly AlertDispatcher $alerts,
        private readonly ScheduleSettings $settings,
        private readonly HomeCareTenants $tenants,
        private readonly VisitExecutionService $execution,
    ) {}

    /** Returns how many alerts were raised. */
    public function run(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $raised = 0;
        $this->tenants->each(function (Tenant $tenant) use ($now, &$raised): void {
            $raised += $this->unstarted($tenant, $now) + $this->unclosed($tenant, $now);
        });

        return $raised;
    }

    private function unstarted(Tenant $tenant, CarbonInterface $now): int
    {
        $settings = $this->settings->for($tenant->id);
        $raised = 0;
        $visits = $this->watchable($tenant, $now)->whereNull('checked_in_at')->whereNull('outcome')
            ->where('starts_at', '<=', $now->copy()->subMinutes($settings->late_after_minutes))->with('client.beneficiary')->get();

        foreach ($visits as $visit) {
            $minutesLate = (int) $visit->starts_at->diffInMinutes($now);

            $isMissed = $minutesLate >= $settings->missed_after_minutes;

            if ($visit->late_alerted_at === null) {
                $visit->forceFill(['late_alerted_at' => $now])->save();
                if (! $isMissed) {
                    $this->alert($tenant, $visit, AlertEvent::HOMECARE_VISIT_LATE, 'Visit not started', 'has not been checked in to, '.$minutesLate.' minutes after the start time', 'late');
                    $raised++;
                }
            }
            if ($isMissed && $visit->missed_alerted_at === null) {
                $visit->forceFill(['missed_alerted_at' => $now, 'outcome' => HcVisit::OUTCOME_MISSED])->save();
                $this->execution->evaluate($visit, $now);
                $this->alert($tenant, $visit, AlertEvent::HOMECARE_VISIT_MISSED, 'Visit missed', 'still has no check-in, '.$minutesLate.' minutes after the start time', 'missed');
                $raised++;
            }
        }

        return $raised;
    }

    private function unclosed(Tenant $tenant, CarbonInterface $now): int
    {
        $settings = $this->settings->for($tenant->id);
        $raised = 0;
        $visits = $this->watchable($tenant, $now)->whereNotNull('checked_in_at')->whereNull('checked_out_at')->where('outcome', HcVisit::OUTCOME_IN_PROGRESS)
            ->where('ends_at', '<=', $now->copy()->subMinutes($settings->checkout_grace_minutes))->with('client.beneficiary')->get();

        foreach ($visits as $visit) {
            $this->execution->evaluate($visit, $now);
            if ($visit->unclosed_alerted_at === null) {
                $visit->forceFill(['unclosed_alerted_at' => $now])->save();
                $this->alert($tenant, $visit, AlertEvent::HOMECARE_VISIT_NOT_CLOSED, 'Visit not checked out', 'was checked in to but not checked out after the visit should have ended', 'unclosed');
                $raised++;
            }
        }

        return $raised;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<HcVisit> */
    private function watchable(Tenant $tenant, CarbonInterface $now)
    {
        return HcVisit::query()->where('tenant_id', $tenant->id)->where('status', HcVisit::ASSIGNED)->whereNotNull('employee_id')
            ->where('starts_at', '>=', $now->copy()->subHours(self::LOOKBACK_HOURS))
            ->where(fn ($query) => $query->whereNull('review_status')->orWhereIn('review_status', [HcVisit::REVIEW_NEEDS, HcVisit::REVIEW_AUTO]));
    }

    private function alert(Tenant $tenant, HcVisit $visit, string $event, string $title, string $what, string $key): void
    {
        $timezone = $this->settings->timezoneOrFail($tenant->id);
        $this->alerts->dispatchSafely(
            $tenant, $event, $title,
            $visit->client->beneficiary->full_name.' on '.$visit->starts_at->copy()->timezone($timezone)->format('D j M, H:i').' '.$what.'.',
            'hc-visit-'.$key.'-'.$visit->id, '/home-care/schedule/visits/'.$visit->uuid,
        );
    }
}
