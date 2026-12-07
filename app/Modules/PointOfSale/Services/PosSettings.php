<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Modules\PointOfSale\Models\PosSetting;
use App\Modules\PointOfSale\Support\Presets;
use InvalidArgumentException;

/** Reads and changes a tenant's Point of Sale settings and feature switches. */
final class PosSettings
{
    public function exists(string $tenantId): bool
    {
        return PosSetting::query()->where('tenant_id', $tenantId)->exists();
    }

    /** The tenant's settings, created with the Shop preset on first use. */
    public function for(string $tenantId): PosSetting
    {
        $settings = PosSetting::query()->firstOrCreate(
            ['tenant_id' => $tenantId],
            ['preset' => 'shop', 'features' => Presets::defaults('shop')],
        );

        return $settings->wasRecentlyCreated ? $settings->refresh() : $settings;
    }

    /** Choose a business type: every feature switch is reset to that type's defaults. */
    public function applyPreset(string $tenantId, string $type): PosSetting
    {
        $settings = $this->for($tenantId);
        $settings->update(['preset' => $type, 'features' => Presets::defaults($type)]);

        return $settings;
    }

    public function enabled(string $tenantId, string $feature): bool
    {
        return (bool) ($this->for($tenantId)->features[$feature] ?? false);
    }

    /** Switching a feature off hides it; data recorded while it was on is kept. */
    public function setFeature(string $tenantId, string $feature, bool $on): PosSetting
    {
        throw_unless(in_array($feature, Presets::FEATURES, true), InvalidArgumentException::class, "Unknown feature [{$feature}].");

        $settings = $this->for($tenantId);
        $settings->update(['features' => [...Presets::defaults($settings->preset), ...($settings->features ?? []), $feature => $on]]);

        return $settings;
    }
}
