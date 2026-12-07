<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money taken for a sale by one method. Refund payments are negative. */
final class PosPayment extends Model
{
    use BelongsToTenant;

    public const METHODS = ['cash' => 'Cash', 'momo_prompt' => 'Mobile money (prompt)', 'momo_manual' => 'Mobile money (transfer)', 'card' => 'Card', 'other' => 'Other'];

    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const FAILED = 'failed';

    protected $table = 'pos_payments';

    protected $guarded = ['id'];

    /** @return BelongsTo<PosSale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(PosSale::class, 'sale_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'tendered' => 'integer'];
    }
}
