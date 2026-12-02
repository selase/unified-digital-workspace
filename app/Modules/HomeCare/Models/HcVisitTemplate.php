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
 * A repeating visit for a client ("Mon, Wed, Fri at 09:00 for 90 minutes"). Visits are generated from it ahead of time.
 *
 * @property int $id
 * @property string $uuid
 * @property string $tenant_id
 * @property int $client_id
 * @property int $visit_type_id
 * @property list<int> $weekdays Carbon day-of-week numbers, 0 = Sunday.
 * @property string $starts_at Local wall-clock time, H:i:s.
 * @property int $duration_minutes
 * @property int $interval_weeks
 * @property CarbonInterface $starts_on
 * @property CarbonInterface|null $ends_on
 * @property int|null $default_employee_id
 * @property bool $is_active
 * @property CarbonInterface|null $generated_until
 */
final class HcVisitTemplate extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_visit_templates';

    protected $fillable = [
        'tenant_id', 'client_id', 'visit_type_id', 'weekdays', 'starts_at', 'duration_minutes', 'interval_weeks',
        'starts_on', 'ends_on', 'default_employee_id', 'is_active', 'generated_until',
    ];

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

    /** @return BelongsTo<Employee, $this> */
    public function defaultEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'default_employee_id');
    }

    /** @return HasMany<HcVisit, $this> */
    public function visits(): HasMany
    {
        return $this->hasMany(HcVisit::class, 'template_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'weekdays' => 'array', 'starts_on' => 'date', 'ends_on' => 'date', 'generated_until' => 'date',
            'is_active' => 'boolean', 'duration_minutes' => 'integer', 'interval_weeks' => 'integer',
        ];
    }
}
