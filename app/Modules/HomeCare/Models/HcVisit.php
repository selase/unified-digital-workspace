<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One scheduled visit to a client. Times are stored in UTC and read in the organisation timezone.
 *
 * @property int $id
 * @property string $uuid
 * @property string $tenant_id
 * @property int $client_id
 * @property int $visit_type_id
 * @property int|null $template_id
 * @property CarbonInterface|null $original_local_date The template date this visit was generated for, kept even when it is moved.
 * @property CarbonInterface $starts_at
 * @property CarbonInterface $ends_at
 * @property string $status
 * @property int|null $employee_id
 * @property bool $edited_by_hand
 * @property bool $differs_from_template
 * @property string|null $needs_attention
 * @property string|null $cancel_reason
 * @property list<string>|null $override_warnings
 * @property string|null $override_reason
 * @property bool $entered_late
 */
final class HcVisit extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const OPEN = 'open';

    public const ASSIGNED = 'assigned';

    public const CANCELLED = 'cancelled';

    public const CANCEL_REASONS = [
        'client_declined' => 'Client declined',
        'hospital_stay' => 'Hospital stay',
        'caregiver_unavailable' => 'Caregiver unavailable',
        'client_paused' => 'Client paused',
        'other' => 'Other',
    ];

    protected $table = 'hc_visits';

    protected $fillable = [
        'tenant_id', 'client_id', 'visit_type_id', 'template_id', 'original_local_date', 'starts_at', 'ends_at', 'status', 'employee_id',
        'edited_by_hand', 'differs_from_template', 'needs_attention', 'cancel_reason', 'cancelled_by', 'notes', 'care_plan_id',
        'override_warnings', 'override_reason', 'overridden_by', 'overridden_at', 'entered_late',
    ];

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    /** @return BelongsTo<HcClient, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(HcClient::class, 'client_id');
    }

    /** @return BelongsTo<HcVisitType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(HcVisitType::class, 'visit_type_id');
    }

    /** @return BelongsTo<HcVisitTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(HcVisitTemplate::class, 'template_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime', 'ends_at' => 'datetime', 'original_local_date' => 'date', 'overridden_at' => 'datetime',
            'edited_by_hand' => 'boolean', 'differs_from_template' => 'boolean', 'entered_late' => 'boolean', 'override_warnings' => 'array',
        ];
    }
}
