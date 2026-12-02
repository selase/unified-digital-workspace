<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An income tax table that applies from a date: progressive bands over one kind of pay period. A later table replaces it from its own date,
 * so a change in the law never rewrites older periods.
 *
 * @property int $id
 * @property string $uuid
 * @property string $tenant_id
 * @property string $code The short code shown on the payslip line.
 * @property string $name
 * @property string $period One of PERIODS: what the band widths are measured over.
 * @property CarbonInterface $effective_from
 * @property bool $is_active
 */
final class PayrollTaxTable extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const PERIODS = ['month' => 'Calendar month', 'fortnight' => 'Two weeks (14 days)', 'week' => 'Week (7 days)'];

    protected $table = 'payroll_tax_tables';

    protected $fillable = ['tenant_id', 'code', 'name', 'period', 'effective_from', 'is_active'];

    /** @return HasMany<PayrollTaxBand, $this> */
    public function bands(): HasMany
    {
        return $this->hasMany(PayrollTaxBand::class, 'table_id')->orderBy('position');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['effective_from' => 'date', 'is_active' => 'boolean'];
    }
}
