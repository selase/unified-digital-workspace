<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * A pension, social security or similar contribution worked out from pay: a rate of a chosen base, optionally capped. An employee rule becomes a
 * deduction (before tax if `pre_tax`); an employer rule is a cost to the employer that is not taken from pay.
 *
 * @property string $tenant_id
 * @property string $code
 * @property string $name
 * @property string $party employee or employer
 * @property int $rate_bp Basis points: 550 is 5.5%.
 * @property string $base basic, gross, taxable or pensionable
 * @property int|null $ceiling Most pay (minor units, per pay period) the rate is applied to.
 * @property bool $pre_tax Employee rules only: reduces the pay that tax is worked out on.
 * @property CarbonInterface $effective_from
 * @property CarbonInterface|null $effective_to
 * @property bool $is_active
 */
final class PayrollContributionRule extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const PARTIES = ['employee' => 'Employee (taken from pay)', 'employer' => 'Employer (cost to the employer)'];

    public const BASES = ['pensionable' => 'Pensionable pay', 'basic' => 'Basic pay', 'gross' => 'Gross pay', 'taxable' => 'Taxable pay'];

    protected $table = 'payroll_contribution_rules';

    protected $fillable = ['tenant_id', 'code', 'name', 'party', 'rate_bp', 'base', 'ceiling', 'pre_tax', 'effective_from', 'effective_to', 'is_active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['pre_tax' => 'boolean', 'is_active' => 'boolean', 'effective_from' => 'date', 'effective_to' => 'date', 'rate_bp' => 'integer', 'ceiling' => 'integer'];
    }
}
