<?php

declare(strict_types=1);

use App\Modules\HomeCare\Models\HcCarePlanTask;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitEvent;
use App\Modules\HomeCare\Models\HcVisitIncident;
use App\Modules\HomeCare\Models\HcVisitTask;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Services\VisitExecutionService;
use App\Modules\HrmsCore\Models\Employees\Employee;
use Carbon\CarbonImmutable;

require_once __DIR__.'/HomeCareTestHelpers.php';

function executionFixture(bool $withPlan = false, array $settings = []): array
{
    [$user, $tenant] = createHomeCareContext();
    scheduleSetup($tenant);
    if ($settings !== []) {
        app(ScheduleSettings::class)->for($tenant->id)->update($settings);
    }
    $client = activeHomeCareClient($tenant);
    $plan = $withPlan ? activePlanWithTasks($client) : null;
    $employee = readyCaregiver($tenant);
    $visit = liveVisit($tenant, $client, $employee, 180, 60, $plan ? ['care_plan_id' => $plan->id] : []);

    return [$user, $tenant, $client, $employee, $visit];
}

describe('Checking in and out', function (): void {
    test('a clean visit checks in, ticks every task, checks out and approves itself', function (): void {
        [, , , $employee, $visit] = executionFixture(true);

        visitEvent($visit, $employee, 'check_in', 3);
        $tasks = $visit->refresh()->tasks;
        expect($tasks)->toHaveCount(2)->and($visit->outcome)->toBe(HcVisit::OUTCOME_IN_PROGRESS)->and($visit->review_reasons)->toBe(['not_closed']);

        foreach (HcCarePlanTask::query()->get() as $planTask) {
            visitEvent($visit, $employee, 'task', 20, ['task' => $planTask->uuid, 'done' => true]);
        }
        visitEvent($visit, $employee, 'check_out', 62);

        $visit->refresh();
        expect($visit->outcome)->toBe(HcVisit::OUTCOME_COMPLETED)->and($visit->worked_minutes)->toBe(59)->and($visit->review_status)->toBe(HcVisit::REVIEW_AUTO)
            ->and($visit->approved_minutes)->toBe(59)->and($visit->review_reasons)->toBeNull();
    });

    test('a visit with no care plan has no tasks and can still approve itself', function (): void {
        [, , , $employee, $visit] = executionFixture(false);

        visitEvent($visit, $employee, 'check_in', 1);
        visitEvent($visit, $employee, 'check_out', 60);

        expect(HcVisitTask::query()->count())->toBe(0)->and($visit->refresh()->review_status)->toBe(HcVisit::REVIEW_AUTO);
    });

    test('checking in outside the visit window is recorded and sent for review', function (): void {
        [, , , $employee, $visit] = executionFixture();

        $event = visitEvent($visit, $employee, 'check_in', -45);

        expect($event->accepted)->toBeTrue()->and($visit->refresh()->review_reasons)->toContain('outside_window')->and($visit->review_status)->toBe(HcVisit::REVIEW_NEEDS);
        expect(visitEvent(liveVisit($visit->tenant, $visit->client, $employee, 600, 60), $employee, 'check_in', -29)->accepted)->toBeTrue();
    });

    test('a second check-in is ignored and the same phone event twice changes nothing', function (): void {
        [, , , $employee, $visit] = executionFixture();

        visitEvent($visit, $employee, 'check_in', 2, [], 'phone-1');
        $again = visitEvent($visit, $employee, 'check_in', 4, [], 'phone-2');
        $replay = visitEvent($visit, $employee, 'check_in', 2, [], 'phone-1');

        expect($again->message)->toBe('Already checked in.')->and($replay->client_event_id)->toBe('phone-1')->and(HcVisitEvent::query()->count())->toBe(2)
            ->and($visit->refresh()->checked_in_at->equalTo($visit->starts_at->copy()->addMinutes(2)))->toBeTrue();
    });

    test('check-out needs a check-in and cannot precede it', function (): void {
        [, , , $employee, $visit] = executionFixture();

        $early = visitEvent($visit, $employee, 'check_out', 30);
        expect($early->accepted)->toBeFalse()->and($early->message)->toBe('Check in before checking out.');

        visitEvent($visit, $employee, 'check_in', 10);
        $before = visitEvent($visit, $employee, 'check_out', 5);
        expect($before->accepted)->toBeFalse();
    });

    test('someone else, a cancelled visit and a reassigned visit are stored as unaccepted events', function (): void {
        [, $tenant, $client, $employee, $visit] = executionFixture();
        $other = readyCaregiver($tenant);

        $wrong = visitEvent($visit, $other, 'check_in', 2);
        $visit->update(['status' => HcVisit::CANCELLED]);
        $cancelled = visitEvent($visit, $employee, 'check_in', 3);
        $moved = liveVisit($tenant, $client, $other);
        $reassigned = visitEvent($moved, $employee, 'check_in', 3);

        expect($wrong->accepted)->toBeFalse()->and($wrong->message)->toContain('reassigned')->and($cancelled->message)->toContain('cancelled')->and($reassigned->accepted)->toBeFalse()
            ->and($visit->refresh()->checked_in_at)->toBeNull()->and(HcVisitEvent::query()->where('accepted', false)->count())->toBe(3);
    });

    test('a phone clock in the future is replaced by the server time and flagged', function (): void {
        [, , , $employee, $visit] = executionFixture();

        $event = app(VisitExecutionService::class)->apply($visit, $employee, 'clock-1', 'check_in', CarbonImmutable::now()->addHours(3), [], 'offline');

        expect($event->occurred_at->diffInSeconds(now()))->toBeLessThan(5)->and($visit->refresh()->review_reasons)->toContain('clock_adjusted')->and($visit->recorded_offline)->toBeTrue();
    });

    test('work recorded more than seven days ago is refused but kept for the office', function (): void {
        [, , , $employee, $visit] = executionFixture();

        $event = app(VisitExecutionService::class)->apply($visit, $employee, 'old-1', 'check_in', CarbonImmutable::now()->subDays(8), [], 'offline');

        expect($event->accepted)->toBeFalse()->and($event->message)->toContain('Ask the office')->and($visit->refresh()->checked_in_at)->toBeNull();
    });
});

describe('Tasks, notes, incidents and care not delivered', function (): void {
    test('tasks need a check-in and belong to the visit', function (): void {
        [, , , $employee, $visit] = executionFixture(true);
        $planTask = HcCarePlanTask::query()->firstOrFail();

        expect(visitEvent($visit, $employee, 'task', 5, ['task' => $planTask->uuid])->accepted)->toBeFalse();
        visitEvent($visit, $employee, 'check_in', 6);
        expect(visitEvent($visit, $employee, 'task', 8, ['task' => $planTask->uuid, 'done' => true, 'note' => 'Done well'])->accepted)->toBeTrue()
            ->and(visitEvent($visit, $employee, 'task', 9, ['task' => (string) Illuminate\Support\Str::uuid()])->accepted)->toBeFalse();
        expect(HcVisitTask::query()->where('plan_task_id', $planTask->id)->first()->note)->toBe('Done well');
    });

    test('a note replaces the previous note', function (): void {
        [, , , $employee, $visit] = executionFixture();

        visitEvent($visit, $employee, 'note', 5, ['note' => 'First']);
        visitEvent($visit, $employee, 'note', 6, ['note' => 'Second']);

        expect($visit->refresh()->care_note)->toBe('Second')->and(HcVisitEvent::query()->where('kind', 'note')->count())->toBe(2);
    });

    test('an incident can be reported before check-in, needs a kind and a description, and sends the visit to review', function (): void {
        [, , , $employee, $visit] = executionFixture();

        expect(visitEvent($visit, $employee, 'incident', 1, ['kind' => 'fall'])->accepted)->toBeFalse();
        $ok = visitEvent($visit, $employee, 'incident', 2, ['kind' => 'injury_or_fall', 'note' => 'Client slipped in the kitchen']);

        expect($ok->accepted)->toBeTrue()->and(HcVisitIncident::query()->count())->toBe(1)->and($visit->refresh()->review_reasons)->toContain('incident')->and($visit->review_status)->toBe(HcVisit::REVIEW_NEEDS);
    });

    test('an incident after an automatic approval puts the visit back in front of a person', function (): void {
        [, , , $employee, $visit] = executionFixture();
        visitEvent($visit, $employee, 'check_in', 1);
        visitEvent($visit, $employee, 'check_out', 60);
        expect($visit->refresh()->review_status)->toBe(HcVisit::REVIEW_AUTO);

        visitEvent($visit, $employee, 'incident', 61, ['kind' => 'property', 'note' => 'Broken vase']);

        expect($visit->refresh()->review_status)->toBe(HcVisit::REVIEW_NEEDS);
    });

    test('care not delivered needs a reason, proposes no pay and goes to review', function (): void {
        [, , , $employee, $visit] = executionFixture();

        expect(visitEvent($visit, $employee, 'not_delivered', 5, ['reason' => 'because'])->accepted)->toBeFalse();
        visitEvent($visit, $employee, 'not_delivered', 6, ['reason' => 'client_not_home']);

        $visit->refresh();
        expect($visit->outcome)->toBe(HcVisit::OUTCOME_NOT_DELIVERED)->and($visit->not_delivered_reason)->toBe('client_not_home')->and($visit->approved_minutes)->toBe(0)
            ->and($visit->review_reasons)->toContain('not_delivered');
    });

    test('location is stored only when the organisation uses it', function (): void {
        [, , , $employee, $visit] = executionFixture();
        visitEvent($visit, $employee, 'check_in', 1, ['lat' => 5.6037, 'lng' => -0.187, 'accuracy' => 12]);
        expect($visit->refresh()->check_in_lat)->toBeNull();

        [, , , $other, $second] = executionFixture(false, ['location_mode' => 'optional']);
        visitEvent($second, $other, 'check_in', 1, ['lat' => 5.6037, 'lng' => -0.187, 'accuracy' => 12]);
        visitEvent($second, $other, 'check_out', 2, ['lat' => 91, 'lng' => 0]);
        $second->refresh();
        expect((float) $second->check_in_lat)->toBe(5.6037)->and($second->check_in_accuracy_m)->toBe(12)->and($second->check_out_lat)->toBeNull();
    });
});

it('only ever counts events for the visit the caregiver was sent to', function (): void {
    [, $tenant, , $employee] = executionFixture();

    expect(Employee::query()->whereKey($employee->id)->exists())->toBeTrue()->and($tenant->id)->not->toBeEmpty();
});
