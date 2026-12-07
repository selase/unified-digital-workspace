<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Point of Sale settings for one organisation: business type, feature switches, receipt text and ledger account mapping. */
final class PosSetting extends Model
{
    use BelongsToTenant;

    protected $table = 'pos_settings';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['features' => 'array', 'accounts' => 'array', 'prices_include_tax' => 'boolean', 'refunds_need_approval' => 'boolean', 'auto_print' => 'boolean', 'discount_limit_bp' => 'integer', 'difference_alert' => 'integer', 'receipt_width' => 'integer'];
    }
}
