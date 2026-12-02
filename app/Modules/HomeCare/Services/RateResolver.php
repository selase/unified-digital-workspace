<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\HomeCare\Models\HcServiceRate;
use App\Modules\HomeCare\Models\HcVisit;

/** Finds the rate that applies to a visit: the client's own rate if they have one, otherwise the standard rate, in force on the visit's local date. */
final class RateResolver
{
    public function for(HcVisit $visit, string $timezone): ?HcServiceRate
    {
        $date = $visit->starts_at->copy()->timezone($timezone)->toDateString();

        $rates = HcServiceRate::query()->where('tenant_id', $visit->tenant_id)->where('visit_type_id', $visit->visit_type_id)->where('is_active', true)
            ->whereDate('effective_from', '<=', $date)->where(fn ($query) => $query->whereNull('client_id')->orWhere('client_id', $visit->client_id))
            ->orderByRaw('client_id is null')->orderByDesc('effective_from')->orderByDesc('id')->get();

        return $rates->first();
    }
}
