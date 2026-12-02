<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The audit log of what a caregiver did on a visit, including actions the server refused, so no real work is silently lost.
 */
final class HcVisitEvent extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const KINDS = ['check_in', 'check_out', 'task', 'note', 'incident', 'not_delivered'];

    protected $table = 'hc_visit_events';

    protected $fillable = ['tenant_id', 'visit_id', 'employee_id', 'client_event_id', 'kind', 'occurred_at', 'received_at', 'source', 'payload', 'accepted', 'message'];

    /** @return BelongsTo<HcVisit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(HcVisit::class, 'visit_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'received_at' => 'datetime', 'payload' => 'array', 'accepted' => 'boolean'];
    }
}
