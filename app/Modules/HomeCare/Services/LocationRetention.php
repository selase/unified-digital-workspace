<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Models\Tenant;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitEvent;
use Carbon\CarbonInterface;

/** Clears the coordinates recorded at check-in and check-out once the organisation's retention period has passed. Times and outcomes stay. */
final class LocationRetention
{
    public function __construct(private readonly ScheduleSettings $settings, private readonly HomeCareTenants $tenants) {}

    /** Returns how many visits and events had coordinates cleared. */
    public function purge(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $cleared = 0;
        $this->tenants->each(function (Tenant $tenant) use ($now, &$cleared): void {
            $cutoff = $now->copy()->subDays($this->settings->for($tenant->id)->location_retention_days);

            $cleared += HcVisit::query()->where('tenant_id', $tenant->id)->where('starts_at', '<', $cutoff)
                ->where(fn ($query) => $query->whereNotNull('check_in_lat')->orWhereNotNull('check_out_lat'))
                ->update(['check_in_lat' => null, 'check_in_lng' => null, 'check_in_accuracy_m' => null, 'check_out_lat' => null, 'check_out_lng' => null, 'check_out_accuracy_m' => null]);

            HcVisitEvent::query()->where('tenant_id', $tenant->id)->whereIn('kind', ['check_in', 'check_out'])->where('occurred_at', '<', $cutoff)
                ->chunkById(200, function ($events) use (&$cleared): void {
                    foreach ($events as $event) {
                        $payload = (array) $event->payload;
                        if (array_key_exists('lat', $payload) || array_key_exists('lng', $payload) || array_key_exists('accuracy', $payload)) {
                            unset($payload['lat'], $payload['lng'], $payload['accuracy']);
                            $event->forceFill(['payload' => $payload])->save();
                            $cleared++;
                        }
                    }
                });
        });

        return $cleared;
    }
}
