<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitType;
use App\Modules\HrmsCore\Models\Employees\Employee;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Changes to individual visits: one-offs, moves, cancellations, and what happens to visits when people or clients change. */
final class VisitService
{
    public function __construct(private readonly SchedulingService $scheduling, private readonly ScheduleSettings $settings, private readonly ScheduleAlerts $alerts) {}

    /** Builds a local wall-clock date and time in the organisation timezone. */
    public function localTime(string $tenantId, string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' '.$time, $this->settings->timezoneOrFail($tenantId));
    }

    public function createOneOff(HcClient $client, HcVisitType $type, CarbonInterface $startsAtLocal, int $minutes, ?string $notes): HcVisit
    {
        if (in_array($client->status, ['paused', 'ended'], true)) {
            throw new DomainException('Visits cannot be scheduled for a paused or ended client.');
        }

        $start = CarbonImmutable::instance($startsAtLocal)->utc();

        return HcVisit::query()->create([
            'tenant_id' => $client->tenant_id, 'client_id' => $client->id, 'visit_type_id' => $type->id,
            'starts_at' => $start, 'ends_at' => $start->addMinutes($minutes), 'status' => HcVisit::OPEN, 'notes' => $notes,
            'entered_late' => $start->isPast(), 'edited_by_hand' => true,
        ]);
    }

    /**
     * An assigned visit is checked again for the new time, exactly like a fresh assignment, and nothing changes if it fails.
     *
     * @throws DomainException
     */
    public function reschedule(HcVisit $visit, CarbonInterface $startsAtLocal, int $minutes, ?string $actorId, bool $override = false, ?string $reason = null): HcVisit
    {
        $this->assertEditable($visit);
        $start = CarbonImmutable::instance($startsAtLocal)->utc();

        return DB::transaction(function () use ($visit, $start, $minutes, $actorId, $override, $reason): HcVisit {
            $employee = $visit->employee_id === null ? null : Employee::query()->find($visit->employee_id);
            $visit->forceFill(['starts_at' => $start, 'ends_at' => $start->addMinutes($minutes), 'edited_by_hand' => true, 'needs_attention' => null])->save();

            return $employee instanceof Employee ? $this->scheduling->assign($visit, $employee, $actorId, $override, $reason) : $visit;
        });
    }

    public function cancel(HcVisit $visit, string $reason, ?string $actorId): HcVisit
    {
        if (! array_key_exists($reason, HcVisit::CANCEL_REASONS)) {
            throw new DomainException('Choose a reason from the list.');
        }
        $this->assertEditable($visit);

        $visit->forceFill(['status' => HcVisit::CANCELLED, 'cancel_reason' => $reason, 'cancelled_by' => $actorId, 'needs_attention' => null])->save();

        return $visit;
    }

    public function reopen(HcVisit $visit): HcVisit
    {
        if (! $visit->isCancelled()) {
            throw new DomainException('Only a cancelled visit can be reopened.');
        }
        if ($visit->starts_at->isPast()) {
            throw new DomainException('A visit that has already started cannot be reopened.');
        }

        $visit->forceFill(['status' => HcVisit::OPEN, 'employee_id' => null, 'cancel_reason' => null, 'cancelled_by' => null])->save();

        return $visit;
    }

    /** Puts a caregiver's future assigned visits back in the open list, for example when they leave or stop being schedulable. */
    public function reopenFutureFor(Employee $employee): int
    {
        $reopened = HcVisit::query()->where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)
            ->where('status', HcVisit::ASSIGNED)->where('starts_at', '>', now())
            ->update(['status' => HcVisit::OPEN, 'employee_id' => null, 'needs_attention' => null]);
        $this->alerts->caregiverUnavailable($employee, $reopened);

        return $reopened;
    }

    /** Cancels a paused client's untouched future visits and flags the ones a person has already worked on. */
    public function pauseClient(HcClient $client): int
    {
        $future = HcVisit::query()->where('client_id', $client->id)->where('starts_at', '>', now());
        (clone $future)->where('status', HcVisit::ASSIGNED)->update(['needs_attention' => 'The client is paused.']);

        return (clone $future)->where('status', HcVisit::OPEN)->where('edited_by_hand', false)
            ->update(['status' => HcVisit::CANCELLED, 'cancel_reason' => 'client_paused']);
    }

    private function assertEditable(HcVisit $visit): void
    {
        if ($visit->isCancelled()) {
            throw new DomainException('A cancelled visit cannot be changed. Reopen it first.');
        }
        if ($visit->starts_at->isPast()) {
            throw new DomainException('A visit that has already started cannot be changed here.');
        }
    }
}
