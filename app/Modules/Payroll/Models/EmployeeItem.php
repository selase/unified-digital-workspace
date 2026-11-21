<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pay item assigned to one employee, optionally with its own value and dates.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $employee_id
 * @property int $item_id
 * @property int|null $value Overrides the item's value for this employee.
 */
final class EmployeeItem extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'payroll_employee_items';

    protected $fillable = ['tenant_id', 'employee_id', 'item_id', 'value', 'effective_from', 'effective_to'];

    /** @return BelongsTo<PayItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(PayItem::class, 'item_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['value' => 'integer', 'effective_from' => 'date', 'effective_to' => 'date'];
    }
}
