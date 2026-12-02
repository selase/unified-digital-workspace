<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantFeature;
use App\Models\User;
use App\Modules\HomeCare\Models\HcAssessment;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Services\AssessmentService;
use App\Modules\HomeCare\Services\ClientService;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Services\ModuleManager;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantDatabaseManager;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/**
 * @param  list<string>|null  $only
 * @return array{0: User, 1: Tenant}
 */
function createHomeCareContext(?array $only = null): array
{
    $user = User::factory()->create();
    $tenant = setActiveTenantForTest($user);
    Session::put('active_tenant_id', $tenant->id);
    setPermissionsTeamId($tenant->id);
    app(TenantContext::class)->setTenant($tenant);

    $permissions = config('modules.home-care.permissions');
    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web'], ['category' => 'home-care', 'uuid' => (string) Str::uuid()]);
    }
    $user->givePermissionTo($only ?? $permissions);

    app(TenantDatabaseManager::class)->configure($tenant);
    foreach (['beneficiaries', 'hrms-core', 'home-care'] as $slug) {
        TenantFeature::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'module-'.$slug, 'enabled' => true, 'meta' => ['source' => 'complimentary']]);
        app(ModuleManager::class)->enableForTenant($slug, $tenant);
    }
    Artisan::call('migrate', ['--database' => 'tenant', '--path' => app_path('Modules/Beneficiaries/Database/Migrations'), '--realpath' => true, '--force' => true]);

    return [$user, $tenant];
}

function homeCareClient(Tenant $tenant, string $name = 'Esi Boateng'): HcClient
{
    return app(ClientService::class)->create($tenant->id, $name, ['phone' => '0244000000'], ['address_line1' => '12 Palm Road', 'area' => 'Osu', 'city' => 'Accra', 'care_needs' => 'Help with washing'], null);
}

function finalAssessment(HcClient $client, string $reviewOn = '2027-05-01'): HcAssessment
{
    $service = app(AssessmentService::class);
    $assessment = $service->start($client, 'initial', Carbon::parse('2026-11-22'), null, null);
    $service->save($assessment, ['personal_care' => ['level' => 'some_help', 'notes' => 'Needs help in the shower']], 'Needs morning support.', Carbon::parse($reviewOn));

    return $service->finalise($assessment->refresh(), null);
}

function scheduleSetup(Tenant $tenant, string $timezone = 'America/New_York'): void
{
    app(App\Modules\HomeCare\Services\ScheduleSettings::class)->for($tenant->id)->update(['timezone' => $timezone]);
}

function visitTypeFor(Tenant $tenant, string $name = 'Personal care', array $overrides = []): App\Modules\HomeCare\Models\HcVisitType
{
    return App\Modules\HomeCare\Models\HcVisitType::query()->firstOrCreate(['tenant_id' => $tenant->id, 'name' => $name], ['default_minutes' => 60, ...$overrides])->refresh();
}

function activeHomeCareClient(Tenant $tenant, string $name = 'Esi Boateng'): HcClient
{
    $client = homeCareClient($tenant, $name);
    $client->update(['status' => 'active']);

    return $client;
}

function templateFor(Tenant $tenant, HcClient $client, array $overrides = []): App\Modules\HomeCare\Models\HcVisitTemplate
{
    return App\Modules\HomeCare\Models\HcVisitTemplate::query()->create([
        'tenant_id' => $tenant->id, 'client_id' => $client->id, 'visit_type_id' => visitTypeFor($tenant)->id, 'weekdays' => [1, 3, 5],
        'starts_at' => '09:00:00', 'duration_minutes' => 90, 'starts_on' => '2026-12-01', 'interval_weeks' => 1, 'is_active' => true, ...$overrides,
    ])->refresh();
}

function caregiverFor(Tenant $tenant, array $overrides = []): Employee
{
    $employee = Employee::factory()->forTenant($tenant->id)->create(['is_active' => true, ...$overrides]);
    App\Modules\HomeCare\Models\HcCaregiver::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'is_active' => true]);

    return $employee;
}

function schedulingMonday(): CarbonImmutable
{
    return CarbonImmutable::now('America/New_York')->next(CarbonInterface::MONDAY)->addWeek()->startOfDay();
}

function visitOn(Tenant $tenant, HcClient $client, CarbonImmutable $day, string $time = '09:00', int $minutes = 60, array $overrides = []): App\Modules\HomeCare\Models\HcVisit
{
    $type = $overrides['type'] ?? App\Modules\HomeCare\Models\HcVisitType::query()->firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'Personal care'], ['default_minutes' => 60])->refresh();
    unset($overrides['type']);
    $start = CarbonImmutable::parse($day->toDateString().' '.$time, 'America/New_York')->utc();

    return App\Modules\HomeCare\Models\HcVisit::query()->create([
        'tenant_id' => $tenant->id, 'client_id' => $client->id, 'visit_type_id' => $type->id, 'starts_at' => $start, 'ends_at' => $start->addMinutes($minutes),
        'status' => App\Modules\HomeCare\Models\HcVisit::OPEN, ...$overrides,
    ])->refresh();
}

function readyCaregiver(Tenant $tenant, array $overrides = [], bool $available = true): Employee
{
    $employee = caregiverFor($tenant, $overrides);
    if ($available) {
        foreach ([0, 1, 2, 3, 4, 5, 6] as $weekday) {
            App\Modules\HomeCare\Models\HcAvailability::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'weekday' => $weekday, 'starts_at' => '06:00', 'ends_at' => '22:00']);
        }
    }

    return $employee;
}

function liveVisit(Tenant $tenant, HcClient $client, ?Employee $employee, int $startedMinutesAgo = 180, int $minutes = 60, array $overrides = []): App\Modules\HomeCare\Models\HcVisit
{
    $type = App\Modules\HomeCare\Models\HcVisitType::query()->firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'Personal care'], ['default_minutes' => 60])->refresh();
    $start = CarbonImmutable::now()->subMinutes($startedMinutesAgo)->startOfMinute();

    return App\Modules\HomeCare\Models\HcVisit::query()->create([
        'tenant_id' => $tenant->id, 'client_id' => $client->id, 'visit_type_id' => $type->id, 'starts_at' => $start, 'ends_at' => $start->addMinutes($minutes),
        'status' => $employee ? App\Modules\HomeCare\Models\HcVisit::ASSIGNED : App\Modules\HomeCare\Models\HcVisit::OPEN, 'employee_id' => $employee?->id, ...$overrides,
    ])->refresh();
}

function visitEvent(App\Modules\HomeCare\Models\HcVisit $visit, Employee $employee, string $kind, int $minutesAfterStart, array $payload = [], ?string $id = null, string $source = 'online'): App\Modules\HomeCare\Models\HcVisitEvent
{
    return app(App\Modules\HomeCare\Services\VisitExecutionService::class)->apply($visit->refresh(), $employee, $id ?? 'evt-'.Str::uuid(), $kind, $visit->starts_at->copy()->addMinutes($minutesAfterStart), $payload, $source);
}

function activePlanWithTasks(HcClient $client, array $titles = ['Wash and dress', 'Prepare lunch']): App\Modules\HomeCare\Models\HcCarePlan
{
    $plans = app(App\Modules\HomeCare\Services\CarePlanService::class);
    $plan = $plans->draft($client->refresh(), null);
    foreach ($titles as $title) {
        $plans->addTask($plan, 'meals', $title, null, '');
    }
    $plans->update($plan, 'Goal', Carbon::parse('2026-11-23'), Carbon::parse('2027-12-20'));

    return $plans->approve($plan, null);
}

function createBillingContext(): array
{
    [$user, $tenant] = createHomeCareContext();
    scheduleSetup($tenant);
    TenantFeature::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'module-finance', 'enabled' => true, 'meta' => ['source' => 'complimentary']]);
    app(ModuleManager::class)->enableForTenant('finance', $tenant);
    Artisan::call('migrate', ['--database' => 'tenant', '--path' => app_path('Modules/Finance/Database/Migrations'), '--realpath' => true, '--force' => true]);
    foreach (config('modules.finance.permissions') as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web'], ['category' => 'finance', 'uuid' => (string) Str::uuid()]);
    }
    $user->givePermissionTo(config('modules.finance.permissions'));

    return [$user, $tenant, activeHomeCareClient($tenant)];
}

function payerContact(Tenant $tenant, string $name = 'Boateng Family'): App\Modules\Finance\Models\FinContact
{
    return App\Modules\Finance\Models\FinContact::query()->create(['tenant_id' => $tenant->id, 'name' => $name, 'email' => 'family@example.test', 'is_customer' => true, 'is_active' => true]);
}

function serviceRate(Tenant $tenant, App\Modules\HomeCare\Models\HcVisitType $type, int $rate, string $unit = 'hour', array $overrides = []): App\Modules\HomeCare\Models\HcServiceRate
{
    return App\Modules\HomeCare\Models\HcServiceRate::query()->create(['tenant_id' => $tenant->id, 'visit_type_id' => $type->id, 'unit' => $unit, 'bill_rate' => $rate, 'effective_from' => '2026-01-01', 'is_active' => true, ...$overrides])->refresh();
}

function billableVisit(Tenant $tenant, HcClient $client, Employee $employee, string $date, string $time, int $minutes, array $overrides = []): App\Modules\HomeCare\Models\HcVisit
{
    return visitOn($tenant, $client, CarbonImmutable::parse($date), $time, $minutes, [
        'status' => App\Modules\HomeCare\Models\HcVisit::ASSIGNED, 'employee_id' => $employee->id, 'review_status' => App\Modules\HomeCare\Models\HcVisit::REVIEW_AUTO,
        'approved_minutes' => $minutes, 'outcome' => App\Modules\HomeCare\Models\HcVisit::OUTCOME_COMPLETED, ...$overrides,
    ]);
}
