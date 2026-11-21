<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use App\Models\TenantModule;
use App\Modules\Finance\Services\LedgerService;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Models\PayrollSettings;
use Carbon\CarbonInterface;
use DomainException;

/**
 * Posts payroll to the Finance ledger. The pay journal is raised when a run is locked, the payment journal
 * when it is paid. Nothing posts until Finance is on and every account is chosen, and nothing posts twice.
 */
final class PayrollLedger
{
    public function __construct(private readonly LedgerService $ledger) {}

    public function isAvailable(string $tenantId): bool
    {
        return TenantModule::query()->where('tenant_id', $tenantId)->where('module_slug', 'finance')->where('is_enabled', true)->exists();
    }

    public function settings(string $tenantId): PayrollSettings
    {
        return PayrollSettings::query()->firstOrNew(['tenant_id' => $tenantId]);
    }

    /** Debit gross pay and employer cost; credit net pay, deductions and employer contributions owed. */
    public function postPay(PayrollRun $run, ?string $actor = null): PayrollRun
    {
        if ($run->journal_id !== null) {
            throw new DomainException('This run has already been posted to the ledger.');
        }
        $settings = $this->requireSettings($run);
        $lines = [];
        $this->add($lines, $settings->expense_account_id, $run->total_gross, true);
        $this->add($lines, $settings->net_pay_account_id, $run->total_net, false);
        $this->add($lines, $settings->deductions_account_id, $run->total_deductions, false);
        $this->add($lines, $settings->employer_expense_account_id, $run->total_employer, true);
        $this->add($lines, $settings->employer_payable_account_id, $run->total_employer, false);

        $journal = $this->post($run, $lines, 'Payroll '.$run->period_start->format('d M').' to '.$run->period_end->format('d M Y'), $run->pay_date, $actor);
        $run->update(['journal_id' => $journal]);

        return $run->refresh();
    }

    /** Debit net pay owed; credit the bank. */
    public function postPayment(PayrollRun $run, ?string $actor = null): PayrollRun
    {
        if ($run->journal_id === null) {
            throw new DomainException('Post the run to the ledger before recording its payment.');
        }
        if ($run->payment_journal_id !== null) {
            throw new DomainException('The payment has already been posted to the ledger.');
        }
        $settings = $this->requireSettings($run);
        $lines = [];
        $this->add($lines, $settings->net_pay_account_id, $run->total_net, true);
        $this->add($lines, $settings->bank_account_id, $run->total_net, false);

        $journal = $this->post($run, $lines, 'Payroll payment '.$run->period_start->format('d M').' to '.$run->period_end->format('d M Y'), $run->paid_at ?? $run->pay_date, $actor);
        $run->update(['payment_journal_id' => $journal]);

        return $run->refresh();
    }

    private function requireSettings(PayrollRun $run): PayrollSettings
    {
        if (! $this->isAvailable($run->tenant_id)) {
            throw new DomainException('Finance is not switched on for this organisation.');
        }
        $settings = $this->settings($run->tenant_id);
        if (! $settings->isComplete()) {
            throw new DomainException('Choose every payroll ledger account under Setup before posting.');
        }

        return $settings;
    }

    /**
     * @param  list<array{account_id: int, debit?: int, credit?: int}>  $lines
     */
    private function add(array &$lines, ?int $accountId, int $amount, bool $debit): void
    {
        if ($amount === 0 || $accountId === null) {
            return;
        }
        $isDebit = $amount > 0 ? $debit : ! $debit;
        $lines[] = ['account_id' => $accountId, ($isDebit ? 'debit' : 'credit') => abs($amount)];
    }

    /** @param list<array{account_id: int, debit?: int, credit?: int}> $lines */
    private function post(PayrollRun $run, array $lines, string $memo, CarbonInterface $date, ?string $actor): int
    {
        if ($lines === []) {
            throw new DomainException('There is nothing to post: every amount is zero.');
        }

        return $this->ledger->post($run->tenant_id, $date, $lines, $memo, 'payroll_run', $run->id, $actor)->id;
    }
}
