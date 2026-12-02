<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Which ledger accounts payroll posts to. Ids refer to Finance accounts; nothing posts until all are chosen.
 *
 * @property string $tenant_id
 * @property int|null $expense_account_id Salaries and wages (debited with gross pay).
 * @property int|null $net_pay_account_id Net pay owed to staff until paid.
 * @property int|null $deductions_account_id Tax, pension and other amounts held for third parties.
 * @property int|null $employer_expense_account_id Employer contributions as a cost.
 * @property int|null $employer_payable_account_id Employer contributions owed to third parties.
 * @property int|null $bank_account_id Where staff are paid from.
 */
final class PayrollSettings extends Model
{
    use BelongsToTenant;

    public const FIELDS = [
        'expense_account_id' => 'Salaries and wages (expense)',
        'net_pay_account_id' => 'Net pay owed to staff (liability)',
        'deductions_account_id' => 'Deductions owed to others, such as tax and pension (liability)',
        'employer_expense_account_id' => 'Employer contributions (expense)',
        'employer_payable_account_id' => 'Employer contributions owed (liability)',
        'bank_account_id' => 'Bank account staff are paid from',
    ];

    protected $table = 'payroll_settings';

    protected $fillable = ['tenant_id', 'expense_account_id', 'net_pay_account_id', 'deductions_account_id', 'employer_expense_account_id', 'employer_payable_account_id', 'bank_account_id', 'email_payslips'];

    public function isComplete(): bool
    {
        foreach (array_keys(self::FIELDS) as $field) {
            if ($this->{$field} === null) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['email_payslips' => 'boolean'];
    }
}
