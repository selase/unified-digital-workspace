<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * A skill a caregiver can hold, for example dementia care or hoist use.
 */
final class HcSkill extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_skills';

    protected $fillable = ['tenant_id', 'name'];
}
