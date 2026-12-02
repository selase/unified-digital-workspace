<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * Overrides the weekly pattern on one date: unavailable all day, or available in a given window.
 */
final class HcAvailabilityException extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_availability_exceptions';

    protected $fillable = ['tenant_id', 'employee_id', 'on_date', 'is_available', 'starts_at', 'ends_at', 'reason'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['on_date' => 'date', 'is_available' => 'boolean'];
    }
}
