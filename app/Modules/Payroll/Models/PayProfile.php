<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How one employee is paid: which pay group, and any override of the basic pay taken from their salary step.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $employee_id
 * @property int $pay_group_id
 * @property int|null $basic_override Minor units a month; replaces the salary step when set.
 * @property int|null $hourly_rate Minor units an hour; used by timesheet-based pay.
 * @property bool $is_payable
 */
final class PayProfile extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'payroll_profiles';

    protected $fillable = ['tenant_id', 'employee_id', 'pay_group_id', 'basic_override', 'hourly_rate', 'is_payable'];

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<PayGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(PayGroup::class, 'pay_group_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['basic_override' => 'integer', 'hourly_rate' => 'integer', 'is_payable' => 'boolean'];
    }
}
