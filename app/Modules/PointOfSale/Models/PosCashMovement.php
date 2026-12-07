<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Cash put into or taken out of the drawer during a shift, other than sales. */
final class PosCashMovement extends Model
{
    use BelongsToTenant;

    public const KINDS = ['pay_in' => 'Cash put in', 'pay_out' => 'Cash paid out', 'drop' => 'Cash taken to the bank'];

    protected $table = 'pos_cash_movements';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}
