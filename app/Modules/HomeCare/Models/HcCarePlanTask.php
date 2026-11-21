<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * One thing staff do on a visit.
 *
 * @property int $id
 * @property int $plan_id
 * @property string $category
 * @property string $title
 * @property string|null $instructions
 * @property string $frequency
 * @property int $sort
 */
final class HcCarePlanTask extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const CATEGORIES = [
        'personal_care' => 'Personal care', 'meals' => 'Meals and drinks', 'medication' => 'Medication prompt', 'mobility' => 'Mobility',
        'household' => 'Household tasks', 'companionship' => 'Companionship', 'other' => 'Other',
    ];

    protected $table = 'hc_care_plan_tasks';

    protected $fillable = ['tenant_id', 'plan_id', 'category', 'title', 'instructions', 'frequency', 'sort'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sort' => 'integer'];
    }
}
