<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One slice of a tax table. `width` is minor units of pay in this slice, null for the open-ended top slice; `rate_bp` is basis points (1750 = 17.5%).
 *
 * @property int $table_id
 * @property int $position
 * @property int|null $width
 * @property int $rate_bp
 */
final class PayrollTaxBand extends Model
{
    protected $table = 'payroll_tax_bands';

    protected $fillable = ['table_id', 'position', 'width', 'rate_bp'];
}
