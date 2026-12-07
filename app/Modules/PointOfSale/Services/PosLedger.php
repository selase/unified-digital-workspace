<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Modules\Finance\Models\FinAccount;
use App\Modules\Finance\Services\ChartOfAccounts;
use App\Modules\PointOfSale\Models\PosCashMovement;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosSaleLine;
use App\Modules\PointOfSale\Models\PosShift;

/**
 * Turns an approved shift into one summary journal. Each payment method is debited with what it took
 * (refunds netted), income and tax are credited from the sale lines, and the counted difference goes to
 * cash over and short. Drops go to the bank, pay-outs to the account chosen when they were recorded.
 */
final class PosLedger
{
    /** Accounts the till creates when missing: code, name, type. */
    private const OWN_ACCOUNTS = [
        'cash' => ['1030', 'Cash on hand', 'asset'],
        'card' => ['1040', 'Card clearing', 'asset'],
        'income_default' => ['4010', 'Sales revenue', 'income'],
        'over_short' => ['6450', 'Cash over and short', 'expense'],
    ];

    /** Which account receives each payment method. Other payments are cleared like cards. */
    private const METHOD_ACCOUNTS = ['cash' => 'cash', 'card' => 'card', 'momo_prompt' => 'momo_prompt', 'momo_manual' => 'momo_manual', 'other' => 'card'];

    public function __construct(private readonly ChartOfAccounts $chart, private readonly PosSettings $settings) {}

    /**
     * The account for each role, created on demand; the owner's mapping in settings wins unless `$withMapping` is false.
     *
     * @return array<string, FinAccount>
     */
    public function accounts(string $tenantId, bool $withMapping = true): array
    {
        $this->chart->ensureSeeded($tenantId);
        $accounts = [
            'bank' => $this->chart->bySystemKey($tenantId, ChartOfAccounts::BANK),
            'momo_prompt' => $this->chart->bySystemKey($tenantId, ChartOfAccounts::GATEWAY_CLEARING),
            'tax' => $this->chart->bySystemKey($tenantId, ChartOfAccounts::TAX_PAYABLE),
            'momo_manual' => FinAccount::query()->firstOrCreate(['tenant_id' => $tenantId, 'code' => '1020'], ['name' => 'Mobile money', 'type' => 'asset']),
        ];
        foreach (self::OWN_ACCOUNTS as $key => [$code, $name, $type]) {
            $accounts[$key] = FinAccount::query()->firstOrCreate(['tenant_id' => $tenantId, 'code' => $code], ['name' => $name, 'type' => $type]);
        }

        foreach ($withMapping ? (array) $this->settings->for($tenantId)->accounts : [] as $key => $accountId) {
            $mapped = $accountId !== null && array_key_exists($key, $accounts)
                ? FinAccount::query()->where('tenant_id', $tenantId)->where('is_active', true)->find($accountId)
                : null;
            if ($mapped instanceof FinAccount) {
                $accounts[$key] = $mapped;
            }
        }

        return $accounts;
    }

    /** @return list<array{account_id: int, debit?: int, credit?: int, memo?: string}> */
    public function journalLines(PosShift $shift): array
    {
        $accounts = $this->accounts((string) $shift->tenant_id);
        $saleIds = $shift->sales()->whereIn('status', ShiftService::COUNTED_STATUSES)->pluck('id');
        $entries = [];
        $add = function (int $accountId, int $amount, string $memo) use (&$entries): void {
            $entries[$accountId][$memo] = ($entries[$accountId][$memo] ?? 0) + $amount;
        };

        $byMethod = PosPayment::query()->whereIn('sale_id', $saleIds)->where('status', PosPayment::PAID)
            ->selectRaw('method, sum(amount) as total')->groupBy('method')->pluck('total', 'method');
        foreach ($byMethod as $method => $total) {
            if ($method !== 'cash') {
                $add($accounts[self::METHOD_ACCOUNTS[$method] ?? 'card']->id, (int) $total, (PosPayment::METHODS[$method] ?? $method).' takings');
            }
        }

        $movements = PosCashMovement::query()->where('shift_id', $shift->id)->get();
        $drops = (int) $movements->where('kind', 'drop')->sum('amount');
        $payOuts = (int) $movements->where('kind', 'pay_out')->sum('amount');
        $payIns = (int) $movements->where('kind', 'pay_in')->sum('amount');
        $cashKept = (int) $shift->counted_cash - (int) $shift->opening_float;
        $add($accounts['cash']->id, $cashKept + $drops + $payOuts, 'Cash takings');
        $add($accounts['cash']->id, -($drops + $payOuts), 'Cash taken out of the drawer');
        if ($drops > 0) {
            $add($accounts['bank']->id, $drops, 'Cash taken to the bank');
        }
        foreach ($movements->where('kind', 'pay_out') as $payOut) {
            $add((int) ($payOut->account_id ?? $accounts['over_short']->id), (int) $payOut->amount, 'Paid out: '.$payOut->reason);
        }
        if ($payIns > 0) {
            $add($accounts['bank']->id, -$payIns, 'Cash put into the drawer');
        }

        $lines = PosSaleLine::query()->whereIn('sale_id', $saleIds)->selectRaw('income_account_id, sum(net_amount) as net, sum(tax_amount) as tax')->groupBy('income_account_id')->get();
        foreach ($lines as $line) {
            $add((int) ($line->income_account_id ?? $accounts['income_default']->id), -(int) $line->net, 'Sales');
            $add($accounts['tax']->id, -(int) $line->tax, 'Tax on sales');
        }

        $rounding = (int) $shift->sales()->whereIn('status', ShiftService::COUNTED_STATUSES)->sum('rounding');
        $add($accounts['over_short']->id, -$rounding, 'Cash rounding');
        $add($accounts['over_short']->id, -(int) $shift->difference, (int) $shift->difference < 0 ? 'Cash short' : 'Cash over');

        $journal = [];
        foreach ($entries as $accountId => $byMemo) {
            foreach ($byMemo as $memo => $amount) {
                if ($amount !== 0) {
                    $journal[] = ['account_id' => (int) $accountId, ...($amount > 0 ? ['debit' => $amount] : ['credit' => -$amount]), 'memo' => $memo];
                }
            }
        }

        return $journal;
    }
}
