<?php

declare(strict_types=1);

use App\Modules\HomeCare\Models\HcVisitEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/HomeCareTestHelpers.php';

it('adds the visit execution tables, columns and permissions', function (): void {
    foreach (['hc_visit_tasks', 'hc_visit_incidents', 'hc_visit_events'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
    }
    foreach (['outcome', 'checked_in_at', 'checked_out_at', 'worked_minutes', 'approved_minutes', 'review_status', 'review_reasons', 'manual_entry'] as $column) {
        expect(Schema::hasColumn('hc_visits', $column))->toBeTrue($column);
    }
    foreach (['location_mode', 'late_after_minutes', 'missed_after_minutes', 'duration_tolerance_percent', 'early_checkin_minutes', 'checkout_grace_minutes', 'location_retention_days'] as $column) {
        expect(Schema::hasColumn('hc_settings', $column))->toBeTrue($column);
    }
    expect(config('modules.home-care.permissions'))->toContain('homecare.visits.own', 'homecare.visits.review');
});

it('refuses the same phone event twice for one organisation', function (): void {
    [, $tenant] = createHomeCareContext();
    $employee = readyCaregiver($tenant);
    $row = ['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'client_event_id' => 'evt-1', 'kind' => 'check_in', 'occurred_at' => now(), 'received_at' => now()];

    HcVisitEvent::query()->create($row);

    expect(fn () => HcVisitEvent::query()->create($row))->toThrow(QueryException::class);
});

it('gives a new settings row the documented defaults', function (): void {
    [, $tenant] = createHomeCareContext();
    scheduleSetup($tenant);

    $setting = app(App\Modules\HomeCare\Services\ScheduleSettings::class)->for($tenant->id)->refresh();

    expect($setting->location_mode)->toBe('off')->and($setting->late_after_minutes)->toBe(15)->and($setting->missed_after_minutes)->toBe(60)
        ->and($setting->duration_tolerance_percent)->toBe(20)->and($setting->early_checkin_minutes)->toBe(30)->and($setting->checkout_grace_minutes)->toBe(30)->and($setting->location_retention_days)->toBe(365);
});
