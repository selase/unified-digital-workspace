<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * A weekly window (0 = Sunday) in which a caregiver can be scheduled, in the organisation timezone.
 */
final class HcAvailability extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_availability';

    protected $fillable = ['tenant_id', 'employee_id', 'weekday', 'starts_at', 'ends_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }
}
