<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Models\Tenant;
use App\Models\TenantModule;
use App\Modules\HomeCare\Models\HcAssessment;
use App\Modules\HomeCare\Models\HcCarePlan;
use App\Services\Alerts\AlertDispatcher;
use App\Services\Alerts\AlertEvent;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantDatabaseManager;
use Carbon\CarbonInterface;
use Throwable;

/** Raises one alert per review date when a care plan or assessment is within 14 days of review, and one more when it is overdue. */
final class ReviewAlerts
{
    private const WINDOW_DAYS = 14;

    public function __construct(private readonly AlertDispatcher $alerts) {}

    /** Returns how many reviews were checked across all tenants with Home Care switched on. */
    public function run(?CarbonInterface $today = null): int
    {
        $today ??= today();
        $checked = 0;
        $tenantIds = TenantModule::query()->where('module_slug', 'home-care')->where('is_enabled', true)->pluck('tenant_id');

        foreach (Tenant::query()->whereIn('id', $tenantIds)->get() as $tenant) {
            try {
                app(TenantContext::class)->setTenant($tenant);
                setPermissionsTeamId($tenant->id);
                $tenant->requiresDedicatedDb() ? app(TenantDatabaseManager::class)->configure($tenant) : app(TenantDatabaseManager::class)->configureShared();
            } catch (Throwable $error) {
                report($error);

                continue;
            }

            $limit = $today->copy()->addDays(self::WINDOW_DAYS)->toDateString();
            $plans = HcCarePlan::query()->where('tenant_id', $tenant->id)->where('status', HcCarePlan::ACTIVE)->whereDate('review_on', '<=', $limit)->get();
            $latest = HcAssessment::query()->where('tenant_id', $tenant->id)->whereNotNull('finalised_at')->orderBy('version')->get()->groupBy('client_id')->map->last()
                ->filter(fn (HcAssessment $assessment): bool => $assessment->next_review_on !== null && $assessment->next_review_on->lte($today->copy()->addDays(self::WINDOW_DAYS)));

            foreach ($plans as $plan) {
                $checked++;
                $this->raise($tenant, $today, 'plan', $plan->id, $plan->client_id, $plan->review_on, 'Care plan');
            }
            foreach ($latest as $assessment) {
                $checked++;
                $this->raise($tenant, $today, 'assessment', $assessment->id, $assessment->client_id, $assessment->next_review_on, 'Assessment');
            }
        }

        return $checked;
    }

    private function raise(Tenant $tenant, CarbonInterface $today, string $kind, int $id, int $clientId, CarbonInterface $due, string $label): void
    {
        $overdue = $due->copy()->startOfDay()->lt($today->copy()->startOfDay());
        $client = \App\Modules\HomeCare\Models\HcClient::query()->with('beneficiary')->find($clientId);
        $name = $client?->beneficiary?->full_name ?? 'A client';

        $this->alerts->dispatchSafely(
            $tenant,
            AlertEvent::HOMECARE_REVIEW_DUE,
            $label.($overdue ? ' review overdue' : ' review due'),
            $name.': '.mb_strtolower($label).' review '.($overdue ? 'was due on ' : 'is due on ').$due->toDateString().'.',
            'homecare-'.$kind.'-'.$id.'-'.$due->toDateString().'-'.($overdue ? 'overdue' : 'due'),
            route('home-care.clients.show', $client?->uuid ?? '', false),
        );
    }
}
