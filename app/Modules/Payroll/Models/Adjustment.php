<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-off addition or deduction for one employee in one run. Survives recalculation.
 *
 * @property int $id
 * @property int $run_id
 * @property int $employee_id
 * @property string $name
 * @property string $kind earning or deduction
 * @property int $amount Minor units, always positive.
 * @property bool $is_taxable
 */
final class Adjustment extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'payroll_adjustments';

    protected $fillable = ['tenant_id', 'run_id', 'employee_id', 'name', 'kind', 'amount', 'is_taxable', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'is_taxable' => 'boolean'];
    }
}
