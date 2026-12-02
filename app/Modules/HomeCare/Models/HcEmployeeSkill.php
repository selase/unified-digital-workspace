<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * Links a caregiver to a skill they hold.
 */
final class HcEmployeeSkill extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_employee_skills';

    protected $fillable = ['tenant_id', 'employee_id', 'skill_id'];
}
