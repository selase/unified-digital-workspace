<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A versioned plan of what staff do at each visit. One plan per client is active; approving a new version supersedes it.
 *
 * @property int $id
 * @property string $uuid
 * @property int $client_id
 * @property int $version
 * @property string $status
 * @property string|null $goals
 * @property CarbonInterface|null $start_on
 * @property CarbonInterface|null $review_on
 */
final class HcCarePlan extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const SUPERSEDED = 'superseded';

    protected $table = 'hc_care_plans';

    protected $fillable = ['tenant_id', 'client_id', 'version', 'status', 'goals', 'start_on', 'review_on', 'approved_by', 'approved_at'];

    /** @return HasMany<HcCarePlanTask, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(HcCarePlanTask::class, 'plan_id')->orderBy('sort')->orderBy('id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['start_on' => 'date', 'review_on' => 'date', 'approved_at' => 'datetime'];
    }
}
