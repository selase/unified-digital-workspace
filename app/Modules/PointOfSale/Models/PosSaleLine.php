<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One item on a sale, with the price, discount and tax as charged. */
final class PosSaleLine extends Model
{
    protected $connection = 'tenant';

    protected $table = 'pos_sale_lines';

    protected $guarded = ['id'];

    /** @return BelongsTo<PosSale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(PosSale::class, 'sale_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['quantity_thousandths' => 'integer', 'returned_thousandths' => 'integer', 'unit_price' => 'integer', 'discount' => 'integer', 'tax_amount' => 'integer', 'net_amount' => 'integer', 'line_total' => 'integer', 'restock' => 'boolean'];
    }
}
