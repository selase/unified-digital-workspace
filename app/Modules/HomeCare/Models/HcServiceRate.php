<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * What the organisation charges for a kind of visit, by the hour or by the visit. A rate with a client applies to that client only.
 */
final class HcServiceRate extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const HOUR = 'hour';

    public const VISIT = 'visit';

    public const UNITS = ['hour' => 'Per hour', 'visit' => 'Per visit'];

    protected $table = 'hc_service_rates';

    protected $fillable = ['tenant_id', 'visit_type_id', 'client_id', 'unit', 'bill_rate', 'effective_from', 'is_active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['effective_from' => 'date', 'is_active' => 'boolean', 'bill_rate' => 'integer'];
    }
}
