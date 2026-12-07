<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Finance\Models\FinContact;
use App\Modules\Finance\Services\NumberSequence;
use App\Modules\Finance\Services\StockService;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Models\PosShift;
use App\Modules\PointOfSale\Support\BasketTotals;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Rings up a sale. Totals always come from the basket calculator; amounts sent by the device are ignored.
 * A resent sale (same client reference) returns the sale already recorded.
 */
final class SaleService
{
    /** Methods taken at the counter. The mobile money prompt has its own flow. */
    public const COUNTER_METHODS = ['cash', 'card', 'momo_manual', 'other'];

    public function __construct(
        private readonly BasketCalculator $calculator,
        private readonly PosSettings $settings,
        private readonly ManagerApproval $approvals,
        private readonly NumberSequence $numbers,
        private readonly StockService $stock,
    ) {}

    /**
     * @param  array{client_reference: string, lines: list<array{pos_item_id: int, quantity_thousandths: int, discount?: array{type: string, value: int}|null}>, basket_discount?: array{type: string, value: int}|null, contact_id?: int|null, payments: list<array{method: string, amount: int, tendered?: int|null, reference?: string|null}>, approval?: array{user_id: string, pin: string}|null}  $payload
     */
    public function complete(PosRegister $register, User $cashier, array $payload): PosSale
    {
        $tenantId = (string) $register->tenant_id;
        if (($existing = $this->existing($tenantId, (string) $payload['client_reference'])) !== null) {
            return $existing;
        }

        $shift = $this->openShift($register);
        $totals = $this->calculator->calculate($tenantId, $payload['lines'], $payload['basket_discount'] ?? null);
        $approvedBy = $this->approveDiscount($tenantId, $totals, $payload['approval'] ?? null);
        $contactId = $this->contact($tenantId, $payload['contact_id'] ?? null);
        $payments = $this->settlePayments($tenantId, $totals, $payload['payments']);

        try {
            return DB::connection('tenant')->transaction(function () use ($register, $shift, $cashier, $payload, $totals, $approvedBy, $contactId, $payments): PosSale {
                $sale = $this->createSale($register, $shift, $cashier, (string) $payload['client_reference'], $totals, $contactId, $approvedBy, PosSale::STATUS_PENDING_PAYMENT, [
                    'rounding' => $payments['rounding'],
                    'paid_total' => $payments['due'],
                    'change_given' => $payments['change'],
                ]);
                foreach ($payments['rows'] as $payment) {
                    $sale->payments()->create(['tenant_id' => $sale->tenant_id, 'received_by' => (string) $cashier->uuid, 'status' => PosPayment::PAID, ...$payment]);
                }

                return $this->finalize($sale, (string) $cashier->uuid);
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->existing($tenantId, (string) $payload['client_reference']) ?? throw $exception;
        }
    }

    /**
     * Records the sale and its lines in a given status, without payments or stock. Used by the counter
     * and by the mobile money prompt, which records the sale before the customer approves.
     *
     * @param  array<string, int>  $amounts
     */
    public function createSale(PosRegister $register, PosShift $shift, User $cashier, string $clientReference, BasketTotals $totals, ?int $contactId, ?string $approvedBy, string $status, array $amounts): PosSale
    {
        $sale = PosSale::query()->create([
            'tenant_id' => $register->tenant_id,
            'register_id' => $register->id,
            'shift_id' => $shift->id,
            'number' => $this->numbers->next((string) $register->tenant_id, 'pos-'.$register->id, (string) $register->receipt_prefix),
            'status' => $status,
            'contact_id' => $contactId,
            'cashier_id' => (string) $cashier->uuid,
            'subtotal' => $totals->subtotal,
            'discount_total' => $totals->discount_total,
            'tax_total' => $totals->tax_total,
            'total' => $totals->total,
            'client_reference' => $clientReference,
            'approved_by' => $approvedBy,
            ...$amounts,
        ]);
        foreach ($totals->lines as $position => $line) {
            $sale->lines()->create(['position' => $position, ...$line]);
        }

        return $sale;
    }

    /**
     * Pays a sale still waiting for payment (a mobile money prompt that failed or was abandoned) at the counter.
     *
     * @param  list<array{method: string, amount: int, tendered?: int|null, reference?: string|null}>  $payments
     */
    public function payPending(PosSale $sale, User $cashier, array $payments): PosSale
    {
        $settled = DB::connection('tenant')->transaction(function () use ($sale, $cashier, $payments): PosSale {
            $locked = PosSale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== PosSale::STATUS_PENDING_PAYMENT) {
                return $locked;
            }
            if ($locked->payments()->whereIn('status', [PosPayment::PENDING, PosPayment::PAID])->exists()) {
                throw new DomainException('A mobile money payment is still waiting on this sale. Check its status first.');
            }
            $settled = $this->settlePayments((string) $locked->tenant_id, $this->totalsOf($locked), $payments);
            foreach ($settled['rows'] as $payment) {
                $locked->payments()->create(['tenant_id' => $locked->tenant_id, 'received_by' => (string) $cashier->uuid, 'status' => PosPayment::PAID, ...$payment]);
            }
            $locked->update(['rounding' => $settled['rounding'], 'paid_total' => $settled['due'], 'change_given' => $settled['change']]);

            return $this->finalize($locked, (string) $cashier->uuid);
        });

        return $settled;
    }

    /**
     * Takes the sold items out of stock and marks the sale completed. Shared by every way a sale is paid.
     * Money already taken by a gateway cannot be refused, so `$forceAllowNegative` lets stock go below zero then.
     */
    public function finalize(PosSale $sale, ?string $userId = null, bool $forceAllowNegative = false): PosSale
    {
        $quantities = [];
        foreach ($sale->lines()->get() as $line) {
            if ($line->fin_item_id !== null) {
                $quantities[$line->fin_item_id] = ($quantities[$line->fin_item_id] ?? 0) + (int) $line->quantity_thousandths;
            }
        }

        $this->stock->applyLines(
            (string) $sale->tenant_id,
            $quantities,
            'sale',
            'pos_sale',
            (int) $sale->id,
            'Sale '.$sale->number,
            now(),
            allowNegative: $forceAllowNegative || $this->settings->enabled((string) $sale->tenant_id, 'allow_negative_stock'),
            userId: $userId,
        );
        $sale->update(['status' => PosSale::STATUS_COMPLETED, 'completed_at' => now()]);

        return $sale->refresh();
    }

    public function openShift(PosRegister $register): PosShift
    {
        if ($register->is_active === false) {
            throw new DomainException('This till is switched off.');
        }

        return PosShift::openFor($register) ?? throw new DomainException('Open a shift on this till before selling.');
    }

    /** @param  array{user_id?: string, pin?: string}|null  $approval */
    public function approveDiscount(string $tenantId, BasketTotals $totals, ?array $approval): ?string
    {
        if ($totals->maxDiscountBp <= (int) $this->settings->for($tenantId)->discount_limit_bp) {
            return null;
        }
        if (! isset($approval['user_id'], $approval['pin'])) {
            throw new DomainException("This discount needs a manager's approval.");
        }

        return (string) $this->approvals->verify($tenantId, (string) $approval['user_id'], (string) $approval['pin'], 'discount')->uuid;
    }

    public function contact(string $tenantId, ?int $contactId): ?int
    {
        if ($contactId !== null && ! FinContact::query()->where('tenant_id', $tenantId)->whereKey($contactId)->exists()) {
            throw new DomainException('That customer was not found.');
        }
        if ($contactId === null && $this->settings->enabled($tenantId, 'customer_required')) {
            throw new DomainException('Choose a customer for this sale.');
        }

        return $contactId;
    }

    public function existing(string $tenantId, string $clientReference): ?PosSale
    {
        return PosSale::query()->where('tenant_id', $tenantId)->where('client_reference', $clientReference)->first();
    }

    /** The stored totals of a recorded sale, for settling its payment later. */
    private function totalsOf(PosSale $sale): BasketTotals
    {
        return new BasketTotals([], (int) $sale->subtotal, (int) $sale->discount_total, (int) $sale->tax_total, (int) $sale->total, 0);
    }

    /**
     * Card, manual mobile money and other payments are taken as sent. Cash covers what is left: the drawer keeps
     * that much and the rest of what was handed over is change. An all-cash sale is rounded when the settings say so.
     *
     * @param  list<array{method: string, amount: int, tendered?: int|null, reference?: string|null}>  $payments
     * @return array{rows: list<array<string, mixed>>, rounding: int, due: int, change: int}
     */
    private function settlePayments(string $tenantId, BasketTotals $totals, array $payments): array
    {
        if ($payments === []) {
            throw new DomainException('Take a payment for this sale.');
        }
        $rows = [];
        $nonCash = 0;
        $cashOffered = 0;
        $hasCash = false;
        foreach ($payments as $payment) {
            $method = (string) $payment['method'];
            $amount = (int) $payment['amount'];
            if ($method === 'momo_prompt') {
                throw new DomainException('Send the mobile money prompt from the payment screen.');
            }
            if (! in_array($method, self::COUNTER_METHODS, true)) {
                throw new DomainException('Choose a payment method.');
            }
            if ($amount < 0) {
                throw new DomainException('Payments cannot be negative.');
            }
            if ($method === 'cash') {
                $hasCash = true;
                $cashOffered += max($amount, (int) ($payment['tendered'] ?? 0));

                continue;
            }
            $reference = mb_trim((string) ($payment['reference'] ?? ''));
            if (in_array($method, ['card', 'momo_manual'], true) && $reference === '') {
                throw new DomainException('Enter the '.($method === 'card' ? 'card machine' : 'mobile money').' reference.');
            }
            $nonCash += $amount;
            $rows[] = ['method' => $method, 'amount' => $amount, 'reference' => $reference !== '' ? $reference : null];
        }

        $rounding = $hasCash && $nonCash === 0 ? $totals->cashRounding((string) $this->settings->for($tenantId)->cash_rounding) : 0;
        $due = $totals->total + $rounding;
        if ($nonCash > $due) {
            throw new DomainException('Card and mobile money payments are more than the total.');
        }
        $cashDue = $due - $nonCash;
        if ($cashOffered < $cashDue) {
            throw new DomainException('The payments do not cover the total.');
        }
        if ($hasCash && $cashDue > 0) {
            $rows[] = ['method' => 'cash', 'amount' => $cashDue, 'tendered' => $cashOffered];
        }

        return ['rows' => $rows, 'rounding' => $rounding, 'due' => $due, 'change' => $hasCash ? $cashOffered - $cashDue : 0];
    }
}
