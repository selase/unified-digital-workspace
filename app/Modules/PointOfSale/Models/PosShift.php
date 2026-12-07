<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A cashier's time on a register, from opening float to counted close and approval. */
final class PosShift extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_POSTED = 'posted';

    protected $table = 'pos_shifts';

    protected $guarded = ['id'];

    public static function openFor(PosRegister $register): ?self
    {
        return self::query()->where('register_id', $register->id)->where('status', self::STATUS_OPEN)->first();
    }

    /** @return BelongsTo<PosRegister, $this> */
    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'register_id');
    }

    /** @return HasMany<PosSale, $this> */
    public function sales(): HasMany
    {
        return $this->hasMany(PosSale::class, 'shift_id');
    }

    /** @return HasMany<PosCashMovement, $this> */
    public function cashMovements(): HasMany
    {
        return $this->hasMany(PosCashMovement::class, 'shift_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['opened_at' => 'datetime', 'closed_at' => 'datetime', 'approved_at' => 'datetime', 'difference_alerted_at' => 'datetime', 'open_alerted_at' => 'datetime', 'opening_float' => 'integer', 'counted_cash' => 'integer', 'expected_cash' => 'integer', 'difference' => 'integer'];
    }
}
