<?php

declare(strict_types=1);

namespace App\Modules\HrmsCore\Services;

use App\Models\Tenant;
use App\Models\TenantModule;
use App\Modules\HrmsCore\Models\Credentials\EmployeeCredential;
use App\Services\Alerts\AlertDispatcher;
use App\Services\Alerts\AlertEvent;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantDatabaseManager;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Raises one alert each time a credential crosses 60, 30 or 7 days from expiry, and once more when it lapses.
 * The bucket is part of the dedup key, so a missed run still alerts once and never twice.
 */
final class CredentialExpiryAlerts
{
    private const BUCKETS = [60, 30, 7, 0];

    public function __construct(private readonly AlertDispatcher $alerts, private readonly CredentialService $credentials) {}

    /** Returns how many credentials were checked across all tenants with HR switched on. */
    public function run(?CarbonInterface $today = null): int
    {
        $today ??= today();
        $checked = 0;
        $tenantIds = TenantModule::query()->where('module_slug', 'hrms-core')->where('is_enabled', true)->pluck('tenant_id');

        foreach (Tenant::query()->whereIn('id', $tenantIds)->get() as $tenant) {
            try {
                $this->activate($tenant);
            } catch (Throwable $error) {
                report($error);

                continue;
            }

            foreach ($this->credentials->expiringSoon($tenant->id, EmployeeCredential::EXPIRING_WITHIN_DAYS, $today) as $credential) {
                $checked++;
                $bucket = $this->bucket($credential, $today);
                $name = mb_trim($credential->employee->first_name.' '.$credential->employee->last_name);
                $this->alerts->dispatchSafely(
                    $tenant,
                    AlertEvent::CREDENTIAL_EXPIRING,
                    $bucket === 'expired' ? 'Credential expired' : 'Credential expiring',
                    $name.': '.$credential->type->name.($bucket === 'expired' ? ' expired on ' : ' expires on ').$credential->expires_on->toDateString().'.',
                    'credential-'.$credential->id.'-'.$credential->expires_on->toDateString().'-'.$bucket,
                    route('hrms-core.credentials.index', [], false),
                );
            }
        }

        return $checked;
    }

    private function bucket(EmployeeCredential $credential, CarbonInterface $today): string
    {
        $daysLeft = (int) $today->copy()->startOfDay()->diffInDays($credential->expires_on->copy()->startOfDay(), false);
        if ($daysLeft < 0) {
            return 'expired';
        }

        $bucket = self::BUCKETS[0];
        foreach (self::BUCKETS as $candidate) {
            if ($daysLeft <= $candidate) {
                $bucket = $candidate;
            }
        }

        return (string) $bucket;
    }

    private function activate(Tenant $tenant): void
    {
        app(TenantContext::class)->setTenant($tenant);
        setPermissionsTeamId($tenant->id);
        $database = app(TenantDatabaseManager::class);
        $tenant->requiresDedicatedDb() ? $database->configure($tenant) : $database->configureShared();
    }
}
