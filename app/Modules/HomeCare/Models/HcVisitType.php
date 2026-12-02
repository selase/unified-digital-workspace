<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A kind of visit (personal care, companionship) with a default length and optional skill and credential requirements.
 */
final class HcVisitType extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_visit_types';

    protected $fillable = ['tenant_id', 'name', 'default_minutes', 'required_skill_id', 'required_credential_type_id', 'is_active'];

    /** @return BelongsTo<HcSkill, $this> */
    public function skill(): BelongsTo
    {
        return $this->belongsTo(HcSkill::class, 'required_skill_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'default_minutes' => 'integer'];
    }
}
