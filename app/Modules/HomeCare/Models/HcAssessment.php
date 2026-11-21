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
 * An assessment of a client's needs. Editable until finalised; after that it is a record and a change is a new version.
 *
 * @property int $id
 * @property string $uuid
 * @property int $client_id
 * @property int $version
 * @property string $type
 * @property CarbonInterface $assessed_on
 * @property int|null $assessor_id
 * @property array<string, array{level?: string, notes?: string}>|null $answers
 * @property string|null $summary
 * @property CarbonInterface|null $next_review_on
 * @property CarbonInterface|null $finalised_at
 */
final class HcAssessment extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const TYPES = ['initial' => 'Initial assessment', 'review' => 'Review'];

    public const AREAS = [
        'personal_care' => 'Personal care (washing, dressing)', 'mobility' => 'Mobility and transfers', 'nutrition' => 'Eating and drinking',
        'continence' => 'Continence', 'cognition' => 'Memory and understanding', 'medication' => 'Medication support',
        'communication' => 'Communication, hearing and sight', 'home_safety' => 'Home safety',
    ];

    public const LEVELS = ['independent' => 'Independent', 'some_help' => 'Needs some help', 'full_help' => 'Needs full help', 'not_applicable' => 'Not applicable'];

    protected $table = 'hc_assessments';

    protected $fillable = ['tenant_id', 'client_id', 'version', 'type', 'assessed_on', 'assessor_id', 'answers', 'summary', 'next_review_on', 'finalised_at', 'finalised_by'];

    public function isFinal(): bool
    {
        return $this->finalised_at !== null;
    }

    /** @return BelongsTo<Employee, $this> */
    public function assessor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assessor_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['assessed_on' => 'date', 'next_review_on' => 'date', 'finalised_at' => 'datetime', 'answers' => 'array'];
    }
}
