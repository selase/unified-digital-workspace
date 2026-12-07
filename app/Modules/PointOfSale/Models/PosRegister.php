<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A till: a named point where sales are rung up, with its own receipt numbering. */
final class PosRegister extends Model
{
    use BelongsToTenant;
    use HasUuid;

    /** Active registers included in the Point of Sale package. */
    public const INCLUDED_ACTIVE = 2;

    protected $table = 'pos_registers';

    protected $guarded = ['id'];

    /** @return HasMany<PosShift, $this> */
    public function shifts(): HasMany
    {
        return $this->hasMany(PosShift::class, 'register_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
