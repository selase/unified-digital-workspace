<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Models\Tenant;
use App\Modules\HomeCare\Models\HcSetting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DomainException;

/** The organisation-wide scheduling settings: one timezone for every visit, and the weekly overtime warning. */
final class ScheduleSettings
{
    private const SINGLE_ZONE_COUNTRIES = ['GH' => 'Africa/Accra', 'GHA' => 'Africa/Accra', 'GHANA' => 'Africa/Accra'];

    public function for(string $tenantId): HcSetting
    {
        $setting = HcSetting::query()->where('tenant_id', $tenantId)->first();
        if ($setting instanceof HcSetting) {
            return $setting;
        }

        $country = mb_strtoupper(mb_trim((string) Tenant::query()->whereKey($tenantId)->value('country')));

        return HcSetting::query()->create(['tenant_id' => $tenantId, 'timezone' => self::SINGLE_ZONE_COUNTRIES[$country] ?? null])->refresh();
    }

    /** @throws DomainException when the organisation has not chosen a timezone yet. */
    public function timezoneOrFail(string $tenantId): string
    {
        $timezone = $this->for($tenantId)->timezone;
        if ($timezone === null || $timezone === '') {
            throw new DomainException('Choose the organisation timezone in Schedule setup before scheduling.');
        }

        return $timezone;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} The local Monday-to-Monday week containing the instant, as UTC instants. */
    public function localWeekBounds(string $tenantId, CarbonInterface $at): array
    {
        $timezone = $this->timezoneOrFail($tenantId);
        $start = CarbonImmutable::instance($at)->setTimezone($timezone)->startOfWeek(CarbonInterface::MONDAY)->startOfDay();

        return [$start->utc(), $start->addWeek()->utc()];
    }
}
