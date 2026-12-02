<?php

declare(strict_types=1);

use App\Models\AlertRule;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitEvent;
use App\Modules\HomeCare\Services\LocationRetention;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Services\VisitWatcher;
use App\Services\Alerts\AlertEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/HomeCareTestHelpers.php';

function watcherFixture(): array
{
    [$user, $tenant] = createHomeCareContext();
    if (! Schema::hasTable('alert_rules')) {
        test()->markTestSkipped('Alert tables are not available in this environment.');
    }
    scheduleSetup($tenant);
    foreach ([AlertEvent::HOMECARE_VISIT_LATE, AlertEvent::HOMECARE_VISIT_MISSED, AlertEvent::HOMECARE_VISIT_NOT_CLOSED, AlertEvent::HOMECARE_VISIT_INCIDENT, AlertEvent::HOMECARE_VISIT_REVIEW] as $event) {
        AlertRule::query()->create(['tenant_id' => $tenant->id, 'name' => $event, 'event' => $event, 'is_active' => true, 'channels' => ['database'], 'recipients' => []]);
    }

    return [$user, $tenant, activeHomeCareClient($tenant), readyCaregiver($tenant)];
}

describe('Watching visits', function (): void {
    test('an unstarted visit alerts once when late and once more when missed, and a late check-in recovers it', function (): void {
        [$user, $tenant, $client, $employee] = watcherFixture();
        $visit = liveVisit($tenant, $client, $employee, 10);
        $watcher = app(VisitWatcher::class);

        expect($watcher->run())->toBe(0);

        $this->travel(7)->minutes();
        expect($watcher->run())->toBe(1);
        $watcher->run();
        expect($user->notifications()->count())->toBe(1);

        $this->travel(50)->minutes();
        expect($watcher->run())->toBe(1);
        $watcher->run();
        $visit->refresh();
        expect($user->notifications()->count())->toBe(2)->and($visit->outcome)->toBe(HcVisit::OUTCOME_MISSED)->and($visit->review_status)->toBe(HcVisit::REVIEW_NEEDS)->and($visit->review_reasons)->toBe(['not_started']);

        visitEvent($visit, $employee, 'check_in', 65);
        expect($visit->refresh()->outcome)->toBe(HcVisit::OUTCOME_IN_PROGRESS)->and($visit->review_reasons ?? [])->not->toContain('not_started');
    });

    test('a visit first noticed after the missed mark raises only the missed alert', function (): void {
        [$user, $tenant, $client, $employee] = watcherFixture();
        liveVisit($tenant, $client, $employee, 90);

        expect(app(VisitWatcher::class)->run())->toBe(1)->and($user->notifications()->count())->toBe(1);
    });

    test('a visit that was never checked out alerts once and a late check-out clears it', function (): void {
        [$user, $tenant, $client, $employee] = watcherFixture();
        $visit = liveVisit($tenant, $client, $employee, 120, 60);
        visitEvent($visit, $employee, 'check_in', 2);
        $watcher = app(VisitWatcher::class);

        expect($watcher->run())->toBe(1);
        $watcher->run();
        expect($user->notifications()->count())->toBe(1)->and($visit->refresh()->review_reasons)->toBe(['not_closed']);

        visitEvent($visit, $employee, 'check_out', 61);
        expect($visit->refresh()->review_status)->toBe(HcVisit::REVIEW_AUTO)->and($visit->review_reasons)->toBeNull();
    });

    test('decided, cancelled and unassigned visits are left alone', function (): void {
        [$user, $tenant, $client, $employee] = watcherFixture();
        liveVisit($tenant, $client, $employee, 90, 60, ['review_status' => HcVisit::REVIEW_REJECTED]);
        liveVisit($tenant, $client, $employee, 100, 60, ['status' => HcVisit::CANCELLED]);
        liveVisit($tenant, $client, null, 110);

        expect(app(VisitWatcher::class)->run())->toBe(0)->and($user->notifications()->count())->toBe(0);
    });

    test('an incident and a refused phone event each alert the office once', function (): void {
        [$user, $tenant, $client, $employee] = watcherFixture();
        $visit = liveVisit($tenant, $client, $employee, 30);
        visitEvent($visit, $employee, 'incident', 5, ['kind' => 'injury_or_fall', 'note' => 'Slipped on the stairs']);
        $other = liveVisit($tenant, $client, readyCaregiver($tenant), 30);
        visitEvent($other, $employee, 'check_in', 2);

        expect($user->notifications()->count())->toBe(2);
    });

    test('the commands are registered and scheduled', function (): void {
        expect(array_keys(Artisan::all()))->toContain('homecare:watch-visits', 'homecare:purge-locations');
        $events = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($event): string => (string) $event->command);

        expect($events->contains(fn (string $command): bool => str_contains($command, 'homecare:watch-visits')))->toBeTrue()
            ->and($events->contains(fn (string $command): bool => str_contains($command, 'homecare:purge-locations')))->toBeTrue();
    });
});

describe('Location retention', function (): void {
    test('coordinates older than the retention period are cleared everywhere and everything else stays', function (): void {
        [, $tenant, $client, $employee] = watcherFixture();
        app(ScheduleSettings::class)->for($tenant->id)->update(['location_mode' => 'optional', 'location_retention_days' => 30]);
        $old = liveVisit($tenant, $client, $employee, 60 * 24 * 40);
        $recent = liveVisit($tenant, $client, $employee, 60 * 24 * 5);
        $old->update(['checked_in_at' => $old->starts_at, 'check_in_lat' => 5.6, 'check_in_lng' => -0.18, 'check_in_accuracy_m' => 10]);
        HcVisitEvent::query()->create([
            'tenant_id' => $tenant->id, 'visit_id' => $old->id, 'employee_id' => $employee->id, 'client_event_id' => 'old-evt', 'kind' => 'check_in', 'occurred_at' => $old->starts_at,
            'received_at' => $old->starts_at, 'payload' => ['lat' => 5.6, 'lng' => -0.18, 'accuracy' => 10, 'flags' => []],
        ]);
        visitEvent($recent, $employee, 'check_in', 2, ['lat' => 5.6, 'lng' => -0.18, 'accuracy' => 10]);

        expect(app(LocationRetention::class)->purge())->toBe(2);

        expect($old->refresh()->check_in_lat)->toBeNull()->and($old->checked_in_at)->not->toBeNull()->and($recent->refresh()->check_in_lat)->not->toBeNull();
        $oldEvent = HcVisitEvent::query()->where('visit_id', $old->id)->firstOrFail();
        expect($oldEvent->payload)->not->toHaveKey('lat')->and($oldEvent->payload)->toHaveKey('flags')->and($oldEvent->kind)->toBe('check_in')
            ->and(HcVisitEvent::query()->where('visit_id', $recent->id)->firstOrFail()->payload)->toHaveKey('lat');
    });
});
