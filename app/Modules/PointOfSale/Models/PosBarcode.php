<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One barcode for an item; an item may have several. */
final class PosBarcode extends Model
{
    use BelongsToTenant;

    protected $table = 'pos_barcodes';

    protected $guarded = ['id'];

    /** @return BelongsTo<PosItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(PosItem::class, 'pos_item_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [];
    }
}
