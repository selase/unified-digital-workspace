<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Models\Tenant;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitEvent;
use App\Modules\HomeCare\Models\HcVisitIncident;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Services\Alerts\AlertDispatcher;
use App\Services\Alerts\AlertEvent;
use Carbon\CarbonInterface;

/**
 * Nightly watch over the schedule: visits starting soon with nobody assigned, and assigned caregivers who are no longer
 * eligible (a credential lapsed, leave was approved). Nothing is reassigned silently; the visit is flagged and staff told once.
 */
final class ScheduleAlerts
{
    public const FLAG_PREFIX = 'Cannot go: ';

    public function __construct(
        private readonly AlertDispatcher $alerts,
        private readonly SchedulingService $scheduling,
        private readonly ScheduleSettings $settings,
        private readonly HomeCareTenants $tenants,
    ) {}

    /** Returns how many visits were found open soon or flagged. */
    public function run(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $count = 0;
        $this->tenants->each(function (Tenant $tenant) use ($now, &$count): void {
            $count += $this->openSoon($tenant, $now) + $this->recheckAssigned($tenant, $now);
        });

        return $count;
    }

    /** Tells staff that a caregiver's upcoming visits were put back in the open list. */
    public function caregiverUnavailable(Employee $employee, int $reopened): void
    {
        $tenant = Tenant::query()->find($employee->tenant_id);
        if (! $tenant instanceof Tenant || $reopened === 0) {
            return;
        }

        $this->alerts->dispatchSafely(
            $tenant, AlertEvent::HOMECARE_VISIT_ATTENTION, 'Caregiver no longer scheduled',
            mb_trim($employee->first_name.' '.$employee->last_name).' can no longer be scheduled. '.$reopened.' upcoming visit(s) are open again and need a new caregiver.',
            'hc-caregiver-stopped-'.$employee->id.'-'.now()->format('YmdHi'), route('home-care.schedule.open', [], false),
        );
    }

    public function incidentReported(HcVisitIncident $incident): void
    {
        $tenant = Tenant::query()->find($incident->tenant_id);
        $visit = $incident->visit()->with('client.beneficiary')->first();
        if (! $tenant instanceof Tenant || ! $visit instanceof HcVisit) {
            return;
        }

        $this->alerts->dispatchSafely(
            $tenant, AlertEvent::HOMECARE_VISIT_INCIDENT, 'Incident reported on a visit',
            $visit->client->beneficiary->full_name.': '.(HcVisitIncident::KINDS[$incident->kind] ?? 'Incident').'. '.$incident->note,
            'hc-incident-'.$incident->id, '/home-care/visits/review/'.$visit->uuid,
        );
    }

    public function unmatchedEvent(HcVisitEvent $event): void
    {
        $tenant = Tenant::query()->find($event->tenant_id);
        if (! $tenant instanceof Tenant) {
            return;
        }

        $this->alerts->dispatchSafely(
            $tenant, AlertEvent::HOMECARE_VISIT_REVIEW, 'Visit work needs a look',
            'A caregiver recorded '.str_replace('_', ' ', $event->kind).' that could not be applied: '.$event->message,
            'hc-unmatched-'.$event->id, '/home-care/visits/review',
        );
    }

    private function openSoon(Tenant $tenant, CarbonInterface $now): int
    {
        $timezone = $this->settings->timezoneOrFail($tenant->id);
        $visits = HcVisit::query()->where('tenant_id', $tenant->id)->where('status', HcVisit::OPEN)
            ->where('starts_at', '>=', $now)->where('starts_at', '<', $now->copy()->addHours(48))->with('client.beneficiary')->orderBy('starts_at')->get();

        foreach ($visits as $visit) {
            $this->alerts->dispatchSafely(
                $tenant, AlertEvent::HOMECARE_OPEN_VISIT, 'Visit still unassigned',
                $visit->client->beneficiary->full_name.' on '.$visit->starts_at->copy()->timezone($timezone)->format('D j M, H:i').' has no caregiver.',
                'hc-open-visit-'.$visit->id.'-'.$now->format('Ymd'), route('home-care.schedule.visit', $visit->uuid, false),
            );
        }

        return $visits->count();
    }

    private function recheckAssigned(Tenant $tenant, CarbonInterface $now): int
    {
        $flagged = 0;
        $visits = HcVisit::query()->where('tenant_id', $tenant->id)->where('status', HcVisit::ASSIGNED)->where('starts_at', '>=', $now)
            ->with('client.beneficiary')->get();

        foreach ($visits as $visit) {
            $employee = Employee::query()->find($visit->employee_id);
            $blocks = $employee instanceof Employee ? $this->scheduling->check($visit, $employee)->blocks : ['Caregiver record not found.'];
            $text = $blocks === [] ? null : self::FLAG_PREFIX.implode(' ', $blocks);

            if ($text === null) {
                if (str_starts_with((string) $visit->needs_attention, self::FLAG_PREFIX)) {
                    $visit->forceFill(['needs_attention' => null])->save();
                }

                continue;
            }

            $flagged++;
            if ($visit->needs_attention === $text) {
                continue;
            }
            $visit->forceFill(['needs_attention' => $text])->save();
            $this->alerts->dispatchSafely(
                $tenant, AlertEvent::HOMECARE_VISIT_ATTENTION, 'Assigned visit needs attention',
                $visit->client->beneficiary->full_name.': '.$text, 'hc-attention-'.$visit->id.'-'.md5($text), route('home-care.schedule.visit', $visit->uuid, false),
            );
        }

        return $flagged;
    }
}
