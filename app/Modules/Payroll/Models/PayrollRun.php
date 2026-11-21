<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One payroll for one pay group and period. Moves draft, calculated, approved, locked, paid; a draft or
 * calculated run can also be cancelled. A locked run is never edited: corrections go in an adjustment run.
 *
 * @property int $id
 * @property string $uuid
 * @property string $tenant_id
 * @property int $pay_group_id
 * @property string $kind
 * @property int|null $adjusts_run_id
 * @property CarbonInterface $period_start
 * @property CarbonInterface $period_end
 * @property CarbonInterface $pay_date
 * @property string $status
 * @property string $currency
 * @property string $rule_pack
 * @property int $total_gross
 * @property int $total_deductions
 * @property int $total_net
 * @property int $total_employer
 * @property string|null $created_by
 * @property string|null $calculated_by
 * @property string|null $approved_by
 * @property int|null $journal_id Ledger journal for the pay, once posted.
 * @property int|null $payment_journal_id Ledger journal for the payment, once posted.
 */
final class PayrollRun extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const DRAFT = 'draft';

    public const CALCULATED = 'calculated';

    public const APPROVED = 'approved';

    public const LOCKED = 'locked';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    public const REGULAR = 'regular';

    public const ADJUSTMENT = 'adjustment';

    protected $table = 'payroll_runs';

    protected $fillable = [
        'tenant_id', 'pay_group_id', 'kind', 'adjusts_run_id', 'period_start', 'period_end', 'pay_date', 'status', 'currency', 'rule_pack',
        'total_gross', 'total_deductions', 'total_net', 'total_employer', 'created_by', 'calculated_by', 'calculated_at',
        'approved_by', 'approved_at', 'locked_at', 'paid_at', 'journal_id', 'payment_journal_id',
    ];

    public function isEditable(): bool
    {
        return in_array($this->status, [self::DRAFT, self::CALCULATED], true);
    }

    /** @return BelongsTo<PayGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(PayGroup::class, 'pay_group_id');
    }

    /** @return HasMany<RunLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(RunLine::class, 'run_id');
    }

    /** @return HasMany<RunEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(RunEvent::class, 'run_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'period_start' => 'date', 'period_end' => 'date', 'pay_date' => 'date',
            'total_gross' => 'integer', 'total_deductions' => 'integer', 'total_net' => 'integer', 'total_employer' => 'integer',
            'calculated_at' => 'datetime', 'approved_at' => 'datetime', 'locked_at' => 'datetime', 'paid_at' => 'datetime',
        ];
    }
}
