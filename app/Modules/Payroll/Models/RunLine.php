<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One employee's pay in one run. The name and staff id are copied so a payslip never changes later.
 *
 * @property int $id
 * @property string $uuid
 * @property int $run_id
 * @property int $employee_id
 * @property string $employee_name
 * @property string|null $employee_staff_id
 * @property int $gross
 * @property int $deductions
 * @property int $net
 * @property int $employer
 * @property string|null $warning
 */
final class RunLine extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'payroll_run_lines';

    protected $fillable = ['tenant_id', 'run_id', 'employee_id', 'employee_name', 'employee_staff_id', 'gross', 'deductions', 'net', 'employer', 'warning', 'payslip_emailed_at'];

    /** @return BelongsTo<PayrollRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'run_id');
    }

    /** @return HasMany<RunLineItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(RunLineItem::class, 'line_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['gross' => 'integer', 'deductions' => 'integer', 'net' => 'integer', 'employer' => 'integer', 'payslip_emailed_at' => 'datetime'];
    }
}
