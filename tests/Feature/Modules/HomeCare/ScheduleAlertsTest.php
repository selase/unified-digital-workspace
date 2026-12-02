<?php

declare(strict_types=1);

use App\Models\AlertRule;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Services\ScheduleAlerts;
use App\Modules\HomeCare\Services\SchedulingService;
use App\Modules\HrmsCore\Models\Credentials\CredentialType;
use App\Modules\HrmsCore\Models\Credentials\EmployeeCredential;
use App\Services\Alerts\AlertEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

require_once __DIR__.'/HomeCareTestHelpers.php';

function alertFixture(): array
{
    [$user, $tenant] = createHomeCareContext();
    if (! Schema::hasTable('alert_rules')) {
        test()->markTestSkipped('Alert tables are not available in this environment.');
    }
    scheduleSetup($tenant);
    foreach ([AlertEvent::HOMECARE_OPEN_VISIT, AlertEvent::HOMECARE_VISIT_ATTENTION] as $event) {
        AlertRule::query()->create(['tenant_id' => $tenant->id, 'name' => $event, 'event' => $event, 'is_active' => true, 'channels' => ['database'], 'recipients' => []]);
    }

    return [$user, $tenant, activeHomeCareClient($tenant)];
}

describe('Schedule alerts', function (): void {
    test('a visit starting within 48 hours with nobody assigned alerts once a day', function (): void {
        [$user, $tenant, $client] = alertFixture();
        $soon = visitOn($tenant, $client, CarbonImmutable::now('America/New_York')->addDay()->startOfDay(), '09:00');
        visitOn($tenant, $client, CarbonImmutable::now('America/New_York')->addDays(6)->startOfDay(), '09:00');
        $alerts = app(ScheduleAlerts::class);
        $dayBefore = $soon->starts_at->copy()->subHours(30);
        $morningOf = $soon->starts_at->copy()->subHours(5);

        expect($alerts->run($dayBefore))->toBe(1);
        $alerts->run($dayBefore);
        expect($user->notifications()->count())->toBe(1);

        $alerts->run($morningOf);
        expect($user->notifications()->count())->toBe(2);
    });

    test('an assigned caregiver who stops being eligible flags the visit and alerts once, then clears when fixed', function (): void {
        [$user, $tenant, $client] = alertFixture();
        $monday = schedulingMonday();
        $required = CredentialType::query()->create(['tenant_id' => $tenant->id, 'name' => 'Background check', 'category' => 'clearance', 'requires_expiry' => true, 'is_required' => true, 'is_active' => true]);
        $employee = readyCaregiver($tenant);
        $credential = EmployeeCredential::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'credential_type_id' => $required->id, 'expires_on' => $monday->addYear()->toDateString()]);
        $visit = app(SchedulingService::class)->assign(visitOn($tenant, $client, $monday), $employee, null);
        $alerts = app(ScheduleAlerts::class);

        expect($alerts->run())->toBe(0)->and($visit->refresh()->needs_attention)->toBeNull();

        $credential->update(['expires_on' => $monday->subDay()->toDateString()]);
        expect($alerts->run())->toBe(1)->and($visit->refresh()->needs_attention)->toContain('Required credential not valid on this date: Background check.')
            ->and($visit->status)->toBe(HcVisit::ASSIGNED)->and($visit->employee_id)->toBe($employee->id);
        $alerts->run();
        expect($user->notifications()->count())->toBe(1);

        $credential->update(['expires_on' => $monday->addYear()->toDateString()]);
        $alerts->run();
        expect($visit->refresh()->needs_attention)->toBeNull();
    });

    test('the nightly commands are registered and the grant command gives admins the schedule permissions', function (): void {
        expect(array_keys(Artisan::all()))->toContain('homecare:generate-visits', 'homecare:grant-schedule-permissions');

        [, $tenant] = createHomeCareContext();
        setPermissionsTeamId($tenant->id);
        $role = Role::query()->where('tenant_id', $tenant->id)->where('name', 'Org Admin')->firstOrFail();
        $role->revokePermissionTo(['homecare.schedule.view', 'homecare.schedule.manage']);
        expect($role->fresh()->hasPermissionTo('homecare.schedule.manage'))->toBeFalse();

        Artisan::call('homecare:grant-schedule-permissions', ['tenant' => $tenant->slug]);

        app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        expect($role->fresh()->hasPermissionTo('homecare.schedule.manage'))->toBeTrue()->and($role->fresh()->hasPermissionTo('homecare.schedule.view'))->toBeTrue();
        expect(Artisan::call('homecare:grant-schedule-permissions', ['tenant' => 'no-such-tenant']))->toBe(1);
    });

    test('switching a caregiver off alerts staff that their visits are open again', function (): void {
        [$user, $tenant, $client] = alertFixture();
        $employee = readyCaregiver($tenant);
        app(SchedulingService::class)->assign(visitOn($tenant, $client, schedulingMonday()), $employee, null);

        app(App\Modules\HomeCare\Services\ScheduleSetup::class)->setCaregiver($tenant->id, $employee->id, false);

        expect($user->notifications()->count())->toBe(1)->and(HcVisit::query()->where('status', HcVisit::OPEN)->count())->toBe(1);

        app(App\Modules\HomeCare\Services\ScheduleSetup::class)->setCaregiver($tenant->id, $employee->id, false);
        expect($user->notifications()->count())->toBe(1);
    });
});
