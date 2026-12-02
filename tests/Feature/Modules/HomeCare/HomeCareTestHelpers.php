<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantFeature;
use App\Models\User;
use App\Modules\HomeCare\Models\HcAssessment;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Services\AssessmentService;
use App\Modules\HomeCare\Services\ClientService;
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
