<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** A basket parked at a register so the cashier can serve the next customer. */
final class PosHeldBasket extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'pos_held_baskets';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
