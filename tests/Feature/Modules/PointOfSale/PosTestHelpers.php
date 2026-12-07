<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantFeature;
use App\Models\User;
use App\Modules\Finance\Models\FinItem;
use App\Modules\Finance\Services\ChartOfAccounts;
use App\Modules\Finance\Services\StockService;
use App\Modules\PointOfSale\Models\PosItem;
use App\Services\ModuleManager;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantDatabaseManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/** @return array{0: User, 1: Tenant} */
function createPosContext(): array
{
    $user = User::factory()->create();
    $tenant = setActiveTenantForTest($user);
    Session::put('active_tenant_id', $tenant->id);
    setPermissionsTeamId($tenant->id);
    app(TenantContext::class)->setTenant($tenant);
    app(TenantDatabaseManager::class)->configure($tenant);
    Artisan::call('migrate', ['--database' => 'tenant', '--path' => app_path('Modules/Finance/Database/Migrations'), '--realpath' => true, '--force' => true]);

    foreach (['finance', 'point-of-sale'] as $slug) {
        TenantFeature::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'module-'.$slug, 'enabled' => true, 'meta' => ['source' => 'complimentary']]);
        app(ModuleManager::class)->enableForTenant($slug, $tenant);
    }
    app(ChartOfAccounts::class)->ensureSeeded($tenant->id);

    return [$user, $tenant];
}

/**
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Tenant}
 */
function posUser(array $permissions): array
{
    [$user, $tenant] = createPosContext();
    foreach (config('modules.point-of-sale.permissions') as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web'], ['category' => 'point-of-sale', 'uuid' => (string) Str::uuid()]);
    }
    if ($permissions !== []) {
        $user->givePermissionTo($permissions);
    }

    return [$user, $tenant];
}

function posItem(Tenant $tenant, string $name, int $shelfPrice, bool $track = true, float $opening = 10, ?int $taxId = null): PosItem
{
    $item = FinItem::query()->create(['tenant_id' => $tenant->id, 'name' => $name, 'unit_price' => $shelfPrice, 'tax_id' => $taxId, 'track_stock' => $track, 'is_active' => true]);
    if ($track && $opening > 0) {
        app(StockService::class)->record($item, 'opening', $opening, CarbonImmutable::today());
    }

    return PosItem::query()->create(['tenant_id' => $tenant->id, 'fin_item_id' => $item->id, 'shelf_price' => $shelfPrice, 'is_visible' => true]);
}
