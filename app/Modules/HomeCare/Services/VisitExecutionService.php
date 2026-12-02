<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\HomeCare\Models\HcCarePlan;
use App\Modules\HomeCare\Models\HcCarePlanTask;
use App\Modules\HomeCare\Models\HcSetting;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitEvent;
use App\Modules\HomeCare\Models\HcVisitIncident;
use App\Modules\HomeCare\Models\HcVisitTask;
use App\Modules\HomeCare\Support\CleanVisitTest;
use App\Modules\HrmsCore\Models\Employees\Employee;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Applies what a caregiver does on a visit. Every action, accepted or refused, is stored as an event, so work recorded
 * offline is never silently lost; a refused event stays visible to coordinators. Applying the same phone event twice is harmless.
 */
final class VisitExecutionService
{
    public const MAX_EVENT_AGE_DAYS = 7;

    private const COORDINATOR_DECISIONS = [HcVisit::REVIEW_APPROVED, HcVisit::REVIEW_ADJUSTED, HcVisit::REVIEW_REJECTED];

    public function __construct(private readonly ScheduleSettings $settings, private readonly ScheduleAlerts $alerts) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  'online'|'offline'  $source
     */
    public function apply(HcVisit $visit, Employee $employee, string $clientEventId, string $kind, CarbonInterface $occurredAt, array $payload, string $source): HcVisitEvent
    {
        $existing = HcVisitEvent::query()->where('tenant_id', $visit->tenant_id)->where('client_event_id', $clientEventId)->first();
        if ($existing instanceof HcVisitEvent) {
            return $existing;
        }

        try {
            return DB::transaction(fn (): HcVisitEvent => $this->record($visit, $employee, $clientEventId, $kind, $occurredAt, $payload, $source));
        } catch (UniqueConstraintViolationException) {
            return HcVisitEvent::query()->where('tenant_id', $visit->tenant_id)->where('client_event_id', $clientEventId)->firstOrFail();
        }
    }

    /** Recomputes the system's view of a worked visit. A coordinator's decision is never touched. */
    public function evaluate(HcVisit $visit, ?CarbonInterface $now = null): HcVisit
    {
        $visit->refresh();
        if (in_array($visit->review_status, self::COORDINATOR_DECISIONS, true)) {
            return $visit;
        }

        $settings = $this->settings->for($visit->tenant_id);
        $flags = $this->flags($visit);
        $reasons = CleanVisitTest::evaluate($visit, $settings, $flags, $now);
        if ($visit->manual_entry) {
            $reasons[] = 'manual_entry';
        }

        $finished = in_array($visit->outcome, [HcVisit::OUTCOME_COMPLETED, HcVisit::OUTCOME_NOT_DELIVERED], true);
        if ($reasons === [] && $finished) {
            $visit->forceFill(['review_status' => HcVisit::REVIEW_AUTO, 'review_reasons' => null, 'approved_minutes' => $visit->worked_minutes])->save();
        } elseif ($reasons !== []) {
            $visit->forceFill([
                'review_status' => HcVisit::REVIEW_NEEDS, 'review_reasons' => $reasons,
                'approved_minutes' => $visit->outcome === HcVisit::OUTCOME_NOT_DELIVERED ? 0 : null,
            ])->save();
        } else {
            $visit->forceFill(['review_status' => null, 'review_reasons' => null])->save();
        }

        return $visit;
    }

    /** @param  array<string, mixed>  $payload */
    private function record(HcVisit $visit, Employee $employee, string $clientEventId, string $kind, CarbonInterface $occurredAt, array $payload, string $source): HcVisitEvent
    {
        $locked = HcVisit::query()->whereKey($visit->id)->lockForUpdate()->firstOrFail();
        $received = CarbonImmutable::now();
        $occurred = CarbonImmutable::instance($occurredAt);
        $flags = [];
        if ($occurred->gt($received->addMinutes(5))) {
            $occurred = $received;
            $flags[] = 'clock_adjusted';
        }

        $event = HcVisitEvent::query()->create([
            'tenant_id' => $locked->tenant_id, 'visit_id' => $locked->id, 'employee_id' => $employee->id, 'client_event_id' => $clientEventId, 'kind' => $kind,
            'occurred_at' => $occurred, 'received_at' => $received, 'source' => $source, 'payload' => $payload, 'accepted' => true,
        ]);

        try {
            $this->guard($locked, $employee, $occurred, $received);
        } catch (DomainException $error) {
            $event->forceFill(['accepted' => false, 'message' => $error->getMessage()])->save();
            $this->alerts->unmatchedEvent($event);

            return $event;
        }

        try {
            $message = $this->handle($locked, $employee, $kind, $occurred, $payload, $source, $flags, $event);
        } catch (DomainException $error) {
            $event->forceFill(['accepted' => false, 'message' => $error->getMessage()])->save();

            return $event;
        }

        if ($message !== null) {
            $event->forceFill(['message' => $message])->save();
        }

        return $event;
    }

    /** @throws DomainException when the event cannot belong to this caregiver and visit any more. */
    private function guard(HcVisit $visit, Employee $employee, CarbonImmutable $occurred, CarbonImmutable $received): void
    {
        if ($visit->isCancelled()) {
            throw new DomainException('This visit was cancelled.');
        }
        if ($visit->employee_id !== $employee->id) {
            throw new DomainException('This visit was reassigned to someone else.');
        }
        if ($occurred->lt($received->subDays(self::MAX_EVENT_AGE_DAYS))) {
            throw new DomainException('This was recorded more than '.self::MAX_EVENT_AGE_DAYS.' days ago. Ask the office to enter it.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $flags
     */
    private function handle(HcVisit $visit, Employee $employee, string $kind, CarbonImmutable $occurred, array $payload, string $source, array $flags, HcVisitEvent $event): ?string
    {
        $settings = $this->settings->for($visit->tenant_id);

        return match ($kind) {
            'check_in' => $this->checkIn($visit, $settings, $occurred, $payload, $source, $flags, $event),
            'task' => $this->task($visit, $occurred, $payload),
            'check_out' => $this->checkOut($visit, $settings, $occurred, $payload, $source, $flags, $event),
            'note' => $this->note($visit, $payload),
            'incident' => $this->incident($visit, $employee, $occurred, $payload),
            'not_delivered' => $this->notDelivered($visit, $payload),
            default => throw new DomainException('Unknown action.'),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $flags
     */
    private function checkIn(HcVisit $visit, HcSetting $settings, CarbonImmutable $occurred, array $payload, string $source, array $flags, HcVisitEvent $event): ?string
    {
        if ($visit->checked_in_at !== null) {
            return 'Already checked in.';
        }

        $opens = $visit->starts_at->copy()->subMinutes($settings->early_checkin_minutes);
        $closes = $visit->ends_at->copy()->addMinutes($settings->checkout_grace_minutes);
        if ($occurred->lt($opens) || $occurred->gt($closes)) {
            $flags[] = 'outside_window';
        }

        $visit->forceFill([
            'checked_in_at' => $occurred, 'outcome' => HcVisit::OUTCOME_IN_PROGRESS, 'recorded_offline' => $visit->recorded_offline || $source === 'offline',
            ...$this->location($settings, $payload, 'check_in'),
        ])->save();
        $this->snapshotTasks($visit);
        $this->rememberFlags($event, $flags);
        $this->evaluate($visit);

        return null;
    }

    /** @param  array<string, mixed>  $payload */
    private function task(HcVisit $visit, CarbonImmutable $occurred, array $payload): ?string
    {
        if ($visit->checked_in_at === null) {
            throw new DomainException('Check in before ticking tasks.');
        }

        $planTask = HcCarePlanTask::query()->where('tenant_id', $visit->tenant_id)->where('uuid', (string) ($payload['task'] ?? ''))->first();
        $task = $planTask instanceof HcCarePlanTask ? HcVisitTask::query()->where('visit_id', $visit->id)->where('plan_task_id', $planTask->id)->first() : null;
        if (! $task instanceof HcVisitTask) {
            throw new DomainException('That task is not part of this visit.');
        }

        $done = (bool) ($payload['done'] ?? true);
        $task->forceFill(['done' => $done, 'note' => isset($payload['note']) ? mb_substr((string) $payload['note'], 0, 500) : $task->note, 'done_at' => $done ? $occurred : null])->save();
        $this->evaluate($visit);

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $flags
     */
    private function checkOut(HcVisit $visit, HcSetting $settings, CarbonImmutable $occurred, array $payload, string $source, array $flags, HcVisitEvent $event): ?string
    {
        if ($visit->checked_in_at === null) {
            throw new DomainException('Check in before checking out.');
        }
        if ($visit->checked_out_at !== null) {
            return 'Already checked out.';
        }
        if ($occurred->lte($visit->checked_in_at)) {
            throw new DomainException('The check-out time is not after the check-in time.');
        }

        $visit->forceFill([
            'checked_out_at' => $occurred, 'worked_minutes' => (int) $visit->checked_in_at->diffInMinutes($occurred), 'outcome' => HcVisit::OUTCOME_COMPLETED,
            'recorded_offline' => $visit->recorded_offline || $source === 'offline', ...$this->location($settings, $payload, 'check_out'),
        ])->save();
        $this->rememberFlags($event, $flags);
        $this->evaluate($visit);

        return null;
    }

    /** @param  array<string, mixed>  $payload */
    private function note(HcVisit $visit, array $payload): ?string
    {
        $visit->forceFill(['care_note' => mb_substr(mb_trim((string) ($payload['note'] ?? '')), 0, 2000) ?: null])->save();

        return null;
    }

    /** @param  array<string, mixed>  $payload */
    private function incident(HcVisit $visit, Employee $employee, CarbonImmutable $occurred, array $payload): ?string
    {
        $kind = (string) ($payload['kind'] ?? 'other');
        $note = mb_trim((string) ($payload['note'] ?? ''));
        if (! array_key_exists($kind, HcVisitIncident::KINDS) || $note === '') {
            throw new DomainException('Choose what happened and describe it.');
        }

        $incident = HcVisitIncident::query()->create([
            'tenant_id' => $visit->tenant_id, 'visit_id' => $visit->id, 'kind' => $kind, 'note' => mb_substr($note, 0, 2000), 'reported_at' => $occurred,
            'reported_by_employee_id' => $employee->id, 'status' => HcVisitIncident::OPEN,
        ]);
        $this->evaluate($visit);
        $this->alerts->incidentReported($incident);

        return null;
    }

    /** @param  array<string, mixed>  $payload */
    private function notDelivered(HcVisit $visit, array $payload): ?string
    {
        $reason = (string) ($payload['reason'] ?? '');
        if (! array_key_exists($reason, HcVisit::NOT_DELIVERED_REASONS)) {
            throw new DomainException('Choose why the care could not be delivered.');
        }
        if ($visit->checked_out_at !== null) {
            throw new DomainException('This visit is already complete.');
        }

        $visit->forceFill(['outcome' => HcVisit::OUTCOME_NOT_DELIVERED, 'not_delivered_reason' => $reason, 'worked_minutes' => null])->save();
        $this->evaluate($visit);

        return null;
    }

    private function snapshotTasks(HcVisit $visit): void
    {
        $planId = $visit->care_plan_id ?? HcCarePlan::query()->where('client_id', $visit->client_id)->where('status', HcCarePlan::ACTIVE)->value('id');
        if ($planId === null) {
            return;
        }
        if ($visit->care_plan_id === null) {
            $visit->forceFill(['care_plan_id' => $planId])->save();
        }

        foreach (HcCarePlanTask::query()->where('plan_id', $planId)->orderBy('sort')->orderBy('id')->get() as $task) {
            HcVisitTask::query()->firstOrCreate(['visit_id' => $visit->id, 'plan_task_id' => $task->id], [
                'tenant_id' => $visit->tenant_id, 'category' => $task->category, 'title' => $task->title, 'instructions' => $task->instructions,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function location(HcSetting $settings, array $payload, string $prefix): array
    {
        $lat = $payload['lat'] ?? null;
        $lng = $payload['lng'] ?? null;
        if ($settings->location_mode === 'off' || ! is_numeric($lat) || ! is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return [];
        }

        return [$prefix.'_lat' => (float) $lat, $prefix.'_lng' => (float) $lng, $prefix.'_accuracy_m' => isset($payload['accuracy']) && is_numeric($payload['accuracy']) ? (int) $payload['accuracy'] : null];
    }

    /** @param  list<string>  $flags */
    private function rememberFlags(HcVisitEvent $event, array $flags): void
    {
        if ($flags !== []) {
            $event->forceFill(['payload' => [...($event->payload ?? []), 'flags' => $flags]])->save();
        }
    }

    /** @return list<string> */
    private function flags(HcVisit $visit): array
    {
        return $visit->events()->where('accepted', true)->get()->flatMap(fn (HcVisitEvent $event): array => (array) ($event->payload['flags'] ?? []))->unique()->values()->all();
    }
}
