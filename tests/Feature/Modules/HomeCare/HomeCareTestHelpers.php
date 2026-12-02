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
    return App\Modules\HomeCare\Models\HcVisitType::query()->create(['tenant_id' => $tenant->id, 'name' => $name, 'default_minutes' => 60, ...$overrides])->refresh();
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
