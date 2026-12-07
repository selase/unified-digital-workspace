<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Modules\Finance\Models\FinItem;
use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A Finance item offered at the till, with the price the till charges (tax included when the organisation prices that way). */
final class PosItem extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'pos_items';

    protected $guarded = ['id'];

    /** @return BelongsTo<FinItem, $this> */
    public function finItem(): BelongsTo
    {
        return $this->belongsTo(FinItem::class, 'fin_item_id');
    }

    /** @return BelongsTo<PosCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(PosCategory::class, 'category_id');
    }

    /** @return HasMany<PosBarcode, $this> */
    public function barcodes(): HasMany
    {
        return $this->hasMany(PosBarcode::class, 'pos_item_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['shelf_price' => 'integer', 'is_visible' => 'boolean', 'sold_by_weight' => 'boolean', 'prescription_only' => 'boolean', 'quick_key_position' => 'integer'];
    }
}
