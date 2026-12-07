<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One customer's purchase at a register, or (with refund_of_sale_id) a refund of one. Refund amounts are stored negative. */
final class PosSale extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const STATUS_PENDING_PAYMENT = 'pending_payment';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_VOIDED = 'voided';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_PART_REFUNDED = 'part_refunded';

    public const STATUS_FAILED = 'failed';

    protected $table = 'pos_sales';

    protected $guarded = ['id'];

    /** @return BelongsTo<PosRegister, $this> */
    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'register_id');
    }

    /** @return BelongsTo<PosShift, $this> */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(PosShift::class, 'shift_id');
    }

    /** @return HasMany<PosSaleLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PosSaleLine::class, 'sale_id')->orderBy('position');
    }

    /** @return HasMany<PosPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(PosPayment::class, 'sale_id');
    }

    /** @return BelongsTo<PosSale, $this> */
    public function refundOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'refund_of_sale_id');
    }

    /** @return HasMany<PosSale, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(self::class, 'refund_of_sale_id');
    }

    public function isRefund(): bool
    {
        return $this->refund_of_sale_id !== null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['completed_at' => 'datetime', 'voided_at' => 'datetime', 'subtotal' => 'integer', 'discount_total' => 'integer', 'tax_total' => 'integer', 'tip' => 'integer', 'total' => 'integer', 'rounding' => 'integer', 'paid_total' => 'integer', 'change_given' => 'integer'];
    }
}
