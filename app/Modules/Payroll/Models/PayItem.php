<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * A kind of earning, deduction or employer contribution.
 *
 * Amounts are whole minor units (pesewas, cents). For a percent item, `value` is basis points: 550 means 5.5%.
 *
 * @property int $id
 * @property string $uuid
 * @property string $tenant_id
 * @property string $code
 * @property string $name
 * @property string $kind
 * @property string $calc
 * @property string $base What a percent item is taken of: basic, gross, taxable or pensionable.
 * @property int $value
 * @property bool $is_taxable
 * @property bool $is_pensionable
 * @property bool $auto_apply Applies to every employee in the pay group without an individual assignment.
 * @property int|null $pay_group_id Limits an auto-applied item to one pay group.
 * @property bool $is_active
 */
final class PayItem extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const EARNING = 'earning';

    public const DEDUCTION = 'deduction';

    public const EMPLOYER = 'employer_contribution';

    public const KINDS = [self::EARNING => 'Earning', self::DEDUCTION => 'Deduction', self::EMPLOYER => 'Employer contribution'];

    public const CALC_FIXED = 'fixed';

    public const CALC_PERCENT = 'percent';

    public const BASES = ['basic' => 'Basic pay', 'gross' => 'Gross pay', 'taxable' => 'Taxable pay', 'pensionable' => 'Pensionable pay'];

    protected $table = 'payroll_items';

    protected $fillable = [
        'tenant_id', 'code', 'name', 'kind', 'calc', 'base', 'value', 'is_taxable', 'is_pensionable', 'auto_apply', 'pay_group_id', 'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['value' => 'integer', 'is_taxable' => 'boolean', 'is_pensionable' => 'boolean', 'auto_apply' => 'boolean', 'is_active' => 'boolean'];
    }
}
