<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One earning, deduction or employer contribution on a payslip.
 *
 * @property int $id
 * @property int $line_id
 * @property string $code
 * @property string $name
 * @property string $kind
 * @property string $source basic, allowance, item, adjustment or rule
 * @property int $amount
 */
final class RunLineItem extends Model
{
    public $timestamps = false;

    protected $table = 'payroll_run_line_items';

    protected $fillable = ['line_id', 'code', 'name', 'kind', 'source', 'amount', 'is_taxable', 'is_pensionable', 'minutes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'is_taxable' => 'boolean', 'is_pensionable' => 'boolean'];
    }
}
