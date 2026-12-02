<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * Per organisation settings: the one timezone every visit is read in, the weekly overtime warning, how far ahead visits are generated, and the rules for judging a worked visit.
 */
final class HcSetting extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_settings';

    protected $fillable = [
        'tenant_id', 'timezone', 'weekly_overtime_minutes', 'window_weeks', 'location_mode', 'late_after_minutes', 'missed_after_minutes',
        'duration_tolerance_percent', 'early_checkin_minutes', 'checkout_grace_minutes', 'location_retention_days', 'billing_increment_minutes',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'weekly_overtime_minutes' => 'integer', 'window_weeks' => 'integer', 'late_after_minutes' => 'integer', 'missed_after_minutes' => 'integer',
            'duration_tolerance_percent' => 'integer', 'early_checkin_minutes' => 'integer', 'checkout_grace_minutes' => 'integer', 'location_retention_days' => 'integer', 'billing_increment_minutes' => 'integer',
        ];
    }
}
