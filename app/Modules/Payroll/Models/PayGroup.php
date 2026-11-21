<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A set of employees paid on the same schedule, in one currency, under one country rule pack.
 *
 * @property int $id
 * @property string $uuid
 * @property string $tenant_id
 * @property string $name
 * @property string $currency
 * @property string $rule_pack
 * @property string $basis salaried, or hourly (paid from approved timesheets)
 * @property int|null $overtime_after_minutes Weekly minutes after which hours are paid as overtime.
 * @property int $overtime_rate Overtime pay as basis points of the hourly rate: 15000 is time and a half.
 * @property bool $separate_approver When true, whoever calculates a run cannot also approve it.
 * @property bool $is_active
 */
final class PayGroup extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'payroll_pay_groups';

    protected $fillable = ['tenant_id', 'name', 'currency', 'rule_pack', 'basis', 'overtime_after_minutes', 'overtime_rate', 'separate_approver', 'is_active'];

    /** @return HasMany<PayProfile, $this> */
    public function profiles(): HasMany
    {
        return $this->hasMany(PayProfile::class, 'pay_group_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['separate_approver' => 'boolean', 'is_active' => 'boolean', 'overtime_after_minutes' => 'integer', 'overtime_rate' => 'integer'];
    }
}
