<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Models\Tenant;
use App\Models\TenantModule;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantDatabaseManager;
use DomainException;
use Throwable;

/** Runs a nightly job once for every organisation that uses Home Care and has chosen a timezone. */
final class HomeCareTenants
{
    public function __construct(private readonly ScheduleSettings $settings) {}

    /** @param callable(Tenant): void $callback */
    public function each(callable $callback): void
    {
        $tenantIds = TenantModule::query()->where('module_slug', 'home-care')->where('is_enabled', true)->pluck('tenant_id');

        foreach (Tenant::query()->whereIn('id', $tenantIds)->get() as $tenant) {
            try {
                app(TenantContext::class)->setTenant($tenant);
                setPermissionsTeamId($tenant->id);
                $tenant->requiresDedicatedDb() ? app(TenantDatabaseManager::class)->configure($tenant) : app(TenantDatabaseManager::class)->configureShared();
                $this->settings->timezoneOrFail($tenant->id);
                $callback($tenant);
            } catch (DomainException) {
                continue;
            } catch (Throwable $error) {
                report($error);
            }
        }
    }
}
