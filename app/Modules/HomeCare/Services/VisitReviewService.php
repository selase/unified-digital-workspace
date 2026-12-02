<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Models\User;
use App\Modules\Beneficiaries\Services\BeneficiaryService;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitIncident;
use App\Modules\HomeCare\Support\CleanVisitTest;
use Carbon\CarbonInterface;
use DomainException;

/**
 * What a coordinator may decide about a worked visit. A person cannot review a visit they delivered, and every decision
 * is written to the client's access log.
 */
final class VisitReviewService
{
    public function __construct(private readonly BeneficiaryService $beneficiaries, private readonly ScheduleSettings $settings) {}

    public function approve(HcVisit $visit, User $actor, ?string $note = null): HcVisit
    {
        $this->guard($visit, $actor, [HcVisit::REVIEW_NEEDS]);
        if ($visit->worked_minutes === null) {
            throw new DomainException('Nothing was worked on this visit. Adjust the minutes or reject it.');
        }

        return $this->decide($visit, $actor, HcVisit::REVIEW_APPROVED, (int) $visit->worked_minutes, $note, 'approved');
    }

    public function adjust(HcVisit $visit, User $actor, int $minutes, string $note): HcVisit
    {
        $this->guard($visit, $actor, [HcVisit::REVIEW_NEEDS]);
        $this->requireNote($note);
        if ($minutes < 0 || $minutes > 1440) {
            throw new DomainException('Enter the minutes to pay and bill, between 0 and 1440.');
        }

        return $this->decide($visit, $actor, HcVisit::REVIEW_ADJUSTED, $minutes, $note, 'adjusted to '.$minutes.' minutes');
    }

    public function reject(HcVisit $visit, User $actor, string $note): HcVisit
    {
        $this->guard($visit, $actor, [HcVisit::REVIEW_NEEDS]);
        $this->requireNote($note);

        return $this->decide($visit, $actor, HcVisit::REVIEW_REJECTED, 0, $note, 'rejected');
    }

    /** Puts a decided or automatically approved visit back in front of a reviewer. */
    public function reopen(HcVisit $visit, User $actor): HcVisit
    {
        $this->guard($visit, $actor, [HcVisit::REVIEW_AUTO, HcVisit::REVIEW_APPROVED, HcVisit::REVIEW_ADJUSTED, HcVisit::REVIEW_REJECTED]);
        if (app(VisitBilling::class)->isBilled($visit)) {
            throw new DomainException('This visit is on an invoice. Void the invoice in Finance before reopening it.');
        }

        $reasons = [...CleanVisitTest::evaluate($visit, $this->settings->for($visit->tenant_id)), 'reopened'];
        $visit->forceFill(['review_status' => HcVisit::REVIEW_NEEDS, 'review_reasons' => array_values(array_unique($reasons)), 'approved_minutes' => null, 'reviewed_by' => null, 'reviewed_at' => null])->save();
        $this->log($visit, $actor, 'reopened');

        return $visit;
    }

    /** Records a visit the caregiver could not, for example when they phoned the office. Approved on entry, with the reason kept. */
    public function recordByHand(HcVisit $visit, User $actor, CarbonInterface $checkIn, CarbonInterface $checkOut, string $reason): HcVisit
    {
        $this->guard($visit, $actor, [null, HcVisit::REVIEW_NEEDS]);
        $this->requireNote($reason);
        if ($visit->isCancelled() || $visit->employee_id === null) {
            throw new DomainException('Only an assigned visit can be recorded.');
        }
        if ($checkOut->lte($checkIn)) {
            throw new DomainException('The check-out time must be after the check-in time.');
        }
        if ($checkOut->diffInMinutes($checkIn, true) > 1440) {
            throw new DomainException('A visit cannot last more than 24 hours.');
        }

        $worked = (int) $checkIn->diffInMinutes($checkOut);
        $visit->forceFill([
            'checked_in_at' => $checkIn, 'checked_out_at' => $checkOut, 'worked_minutes' => $worked, 'outcome' => HcVisit::OUTCOME_COMPLETED, 'manual_entry' => true,
            'review_reasons' => ['manual_entry'],
        ])->save();

        return $this->decide($visit, $actor, HcVisit::REVIEW_APPROVED, $worked, $reason, 'recorded by hand');
    }

    public function acknowledgeIncident(HcVisitIncident $incident, User $actor): HcVisitIncident
    {
        $this->assertNotOwnVisit($incident->visit, $actor);
        if ($incident->status !== HcVisitIncident::OPEN) {
            throw new DomainException('This incident has already been acknowledged.');
        }

        $incident->forceFill(['status' => HcVisitIncident::ACKNOWLEDGED, 'acknowledged_by' => (string) $actor->uuid, 'acknowledged_at' => now()])->save();
        $this->log($incident->visit, $actor, 'incident acknowledged');

        return $incident;
    }

    public function closeIncident(HcVisitIncident $incident, User $actor, string $note): HcVisitIncident
    {
        $this->assertNotOwnVisit($incident->visit, $actor);
        $this->requireNote($note);
        if ($incident->status === HcVisitIncident::CLOSED) {
            throw new DomainException('This incident is already closed.');
        }

        $incident->forceFill([
            'status' => HcVisitIncident::CLOSED, 'resolution_note' => $note, 'acknowledged_by' => $incident->acknowledged_by ?? (string) $actor->uuid, 'acknowledged_at' => $incident->acknowledged_at ?? now(),
        ])->save();
        $this->log($incident->visit, $actor, 'incident closed');

        return $incident;
    }

    /** True when this user delivered the visit, so a different reviewer must decide it. */
    public function isOwnVisit(HcVisit $visit, User $actor): bool
    {
        return $visit->employee_id !== null && $visit->employee()->where('user_id', $actor->id)->exists();
    }

    /** @param  list<string|null>  $allowed */
    private function guard(HcVisit $visit, User $actor, array $allowed): void
    {
        $this->assertNotOwnVisit($visit, $actor);
        if (! in_array($visit->review_status, $allowed, true)) {
            throw new DomainException('This visit is not waiting for that decision.');
        }
    }

    private function assertNotOwnVisit(HcVisit $visit, User $actor): void
    {
        if ($this->isOwnVisit($visit, $actor)) {
            throw new DomainException('You delivered this visit, so another reviewer must decide it.');
        }
    }

    private function requireNote(string $note): void
    {
        if (mb_trim($note) === '') {
            throw new DomainException('Write a short note saying why.');
        }
    }

    private function decide(HcVisit $visit, User $actor, string $status, int $minutes, ?string $note, string $logAs): HcVisit
    {
        $visit->forceFill([
            'review_status' => $status, 'approved_minutes' => $minutes, 'reviewed_by' => (string) $actor->uuid, 'reviewed_at' => now(), 'review_note' => $note !== null ? mb_substr(mb_trim($note), 0, 1000) : null,
        ])->save();
        $this->log($visit, $actor, $logAs);

        return $visit;
    }

    private function log(HcVisit $visit, User $actor, string $what): void
    {
        $visit->loadMissing('client.beneficiary');
        $this->beneficiaries->log($visit->tenant_id, (string) $actor->uuid, 'reviewed', $visit->client->beneficiary, 'visit '.$what);
    }
}
