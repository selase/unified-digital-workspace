<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public const OUTCOME_IN_PROGRESS = 'in_progress';

    public const OUTCOME_COMPLETED = 'completed';

    public const OUTCOME_NOT_DELIVERED = 'not_delivered';

    public const OUTCOME_MISSED = 'missed';

    public const REVIEW_AUTO = 'auto_approved';

    public const REVIEW_NEEDS = 'needs_review';

    public const REVIEW_APPROVED = 'approved';

    public const REVIEW_ADJUSTED = 'adjusted';

    public const REVIEW_REJECTED = 'rejected';

    public const NOT_DELIVERED_REASONS = ['client_not_home' => 'Client not home', 'client_refused' => 'Client refused care', 'unsafe' => 'Unsafe to enter', 'other' => 'Other'];

    public const REASONS = [
        'late_start' => 'Started late', 'short_visit' => 'Shorter than booked', 'long_visit' => 'Longer than booked', 'tasks_incomplete' => 'Tasks not all done',
        'no_location' => 'No location recorded', 'incident' => 'Incident reported', 'not_delivered' => 'Care not delivered', 'outside_window' => 'Checked in outside the visit window',
        'clock_adjusted' => 'Phone clock adjusted', 'not_closed' => 'Not checked out', 'not_started' => 'No check-in', 'manual_entry' => 'Entered by hand', 'reopened' => 'Reopened for review',
    ];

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
        'outcome', 'checked_in_at', 'checked_out_at', 'check_in_lat', 'check_in_lng', 'check_in_accuracy_m', 'check_out_lat', 'check_out_lng',
        'check_out_accuracy_m', 'recorded_offline', 'not_delivered_reason', 'care_note', 'worked_minutes', 'approved_minutes', 'review_status',
        'review_reasons', 'reviewed_by', 'reviewed_at', 'review_note', 'late_alerted_at', 'missed_alerted_at', 'unclosed_alerted_at', 'manual_entry',
    ];

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    /** @return HasMany<HcVisitTask, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(HcVisitTask::class, 'visit_id')->orderBy('id');
    }

    /** @return HasMany<HcVisitIncident, $this> */
    public function incidents(): HasMany
    {
        return $this->hasMany(HcVisitIncident::class, 'visit_id');
    }

    /** @return HasMany<HcVisitEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(HcVisitEvent::class, 'visit_id')->orderBy('occurred_at');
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
            'checked_in_at' => 'datetime', 'checked_out_at' => 'datetime', 'reviewed_at' => 'datetime', 'late_alerted_at' => 'datetime', 'missed_alerted_at' => 'datetime',
            'unclosed_alerted_at' => 'datetime', 'recorded_offline' => 'boolean', 'manual_entry' => 'boolean', 'review_reasons' => 'array',
            'worked_minutes' => 'integer', 'approved_minutes' => 'integer',
        ];
    }
}
