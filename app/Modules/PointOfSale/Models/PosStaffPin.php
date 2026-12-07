<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** A manager's PIN for approving discounts, voids and refunds on a cashier's screen. */
final class PosStaffPin extends Model
{
    use BelongsToTenant;

    protected $table = 'pos_staff_pins';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['locked_until' => 'datetime', 'failed_attempts' => 'integer'];
    }
}
