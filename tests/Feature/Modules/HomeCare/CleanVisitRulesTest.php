<?php

declare(strict_types=1);

use App\Modules\HomeCare\Models\HcSetting;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitIncident;
use App\Modules\HomeCare\Models\HcVisitTask;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Support\CleanVisitTest;

require_once __DIR__.'/HomeCareTestHelpers.php';

function workedVisit(int $inMinutes, int $outMinutes, array $overrides = [], string $locationMode = 'off'): array
{
    [, $tenant] = createHomeCareContext();
    scheduleSetup($tenant);
    $settings = app(ScheduleSettings::class)->for($tenant->id);
    $settings->update(['location_mode' => $locationMode]);
    $client = activeHomeCareClient($tenant);
    $employee = readyCaregiver($tenant);
    $visit = liveVisit($tenant, $client, $employee, 240, 60);
    $visit->update([
        'checked_in_at' => $visit->starts_at->copy()->addMinutes($inMinutes), 'checked_out_at' => $visit->starts_at->copy()->addMinutes($outMinutes),
        'worked_minutes' => $outMinutes - $inMinutes, 'outcome' => HcVisit::OUTCOME_COMPLETED, ...$overrides,
    ]);

    return [$visit->refresh(), $settings->refresh(), $tenant];
}

it('passes a visit that started on time and ran as booked', function (): void {
    [$visit, $settings] = workedVisit(3, 62);

    expect(CleanVisitTest::evaluate($visit, $settings))->toBe([]);
});

it('flags a start more than fifteen minutes late but not exactly fifteen', function (): void {
    [$visit, $settings] = workedVisit(16, 75);
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe(['late_start']);

    [$visit, $settings] = workedVisit(15, 74);
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe([]);
});

it('allows a length within twenty percent of the booked time and flags beyond it', function (): void {
    [$visit, $settings] = workedVisit(0, 48);
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe([]);

    [$visit, $settings] = workedVisit(0, 47);
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe(['short_visit']);

    [$visit, $settings] = workedVisit(0, 72);
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe([]);

    [$visit, $settings] = workedVisit(0, 73);
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe(['long_visit']);
});

it('follows the organisation tolerance setting', function (): void {
    [$visit, $settings] = workedVisit(0, 47);
    $settings->update(['duration_tolerance_percent' => 25]);

    expect(CleanVisitTest::evaluate($visit, $settings->refresh()))->toBe([]);
});

it('flags a task that was not done, an incident and care not delivered', function (): void {
    [$visit, $settings, $tenant] = workedVisit(0, 60);
    HcVisitTask::query()->create(['tenant_id' => $tenant->id, 'visit_id' => $visit->id, 'title' => 'Lunch', 'done' => false]);
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe(['tasks_incomplete']);

    HcVisitIncident::query()->create(['tenant_id' => $tenant->id, 'visit_id' => $visit->id, 'kind' => 'other', 'note' => 'x', 'reported_at' => now(), 'reported_by_employee_id' => $visit->employee_id]);
    expect(CleanVisitTest::evaluate($visit, $settings))->toContain('incident', 'tasks_incomplete');

    $visit->update(['outcome' => HcVisit::OUTCOME_NOT_DELIVERED]);
    expect(CleanVisitTest::evaluate($visit->refresh(), $settings))->toContain('not_delivered');
});

it('asks for locations only when the organisation requires them', function (): void {
    [$visit, $settings] = workedVisit(0, 60);
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe([]);

    [$visit, $settings] = workedVisit(0, 60, [], 'required');
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe(['no_location']);

    $visit->update(['check_in_lat' => 5.6, 'check_in_lng' => -0.18, 'check_out_lat' => 5.6, 'check_out_lng' => -0.18]);
    expect(CleanVisitTest::evaluate($visit->refresh(), $settings))->toBe([]);

    [$visit, $settings] = workedVisit(0, 60, [], 'optional');
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe([]);
});

it('reports a visit still open long after it should have ended, and a visit nobody started', function (): void {
    [$visit, $settings] = workedVisit(0, 60, ['checked_out_at' => null, 'worked_minutes' => null, 'outcome' => HcVisit::OUTCOME_IN_PROGRESS]);
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe(['not_closed'])
        ->and(CleanVisitTest::evaluate($visit, $settings, [], $visit->ends_at->copy()->addMinutes(29)))->toBe([]);

    [$visit, $settings] = workedVisit(0, 60, ['checked_in_at' => null, 'checked_out_at' => null, 'worked_minutes' => null, 'outcome' => HcVisit::OUTCOME_MISSED]);
    expect(CleanVisitTest::evaluate($visit, $settings))->toBe(['not_started']);
});

it('carries the facts recorded when events arrived', function (): void {
    [$visit, $settings] = workedVisit(0, 60);

    expect(CleanVisitTest::evaluate($visit, $settings, ['outside_window', 'clock_adjusted']))->toBe(['outside_window', 'clock_adjusted'])->and($settings)->toBeInstanceOf(HcSetting::class);
});
