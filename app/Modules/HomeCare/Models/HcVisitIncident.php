<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something a caregiver flagged during a visit. It stays inside Home Care and is acknowledged and closed by a coordinator.
 */
final class HcVisitIncident extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const OPEN = 'open';

    public const ACKNOWLEDGED = 'acknowledged';

    public const CLOSED = 'closed';

    public const KINDS = [
        'injury_or_fall' => 'Injury or fall', 'safety_concern' => 'Safety concern', 'safeguarding' => 'Safeguarding concern',
        'medication' => 'Medication issue', 'property' => 'Property damage', 'other' => 'Other',
    ];

    protected $table = 'hc_visit_incidents';

    protected $fillable = ['tenant_id', 'visit_id', 'kind', 'note', 'reported_at', 'reported_by_employee_id', 'status', 'acknowledged_by', 'acknowledged_at', 'resolution_note'];

    /** @return BelongsTo<HcVisit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(HcVisit::class, 'visit_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['reported_at' => 'datetime', 'acknowledged_at' => 'datetime'];
    }
}
