<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Finance\Services\NumberSequence;
use App\Modules\Finance\Services\StockService;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Models\PosSaleLine;
use App\Modules\PointOfSale\Models\PosShift;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Voids (undo a sale in the same shift) and returns (a refund sale with negative amounts against the
 * original receipt). Approvals are checked before any transaction so a wrong PIN is still counted.
 */
final class ReturnService
{
    /** A cashier may void their own sale this many minutes after it without a manager. */
    public const SELF_VOID_MINUTES = 5;

    public const REFUND_METHODS = ['cash', 'card', 'momo_manual', 'other'];

    public function __construct(
        private readonly ManagerApproval $approvals,
        private readonly PosSettings $settings,
        private readonly StockService $stock,
        private readonly NumberSequence $numbers,
    ) {}

    /** @param  array{user_id?: string, pin?: string}|null  $approval */
    public function void(PosSale $sale, User $user, string $reason, ?array $approval): PosSale
    {
        $reason = mb_trim($reason);
        if ($reason === '') {
            throw new DomainException('Say why the sale is being voided.');
        }
        if ($sale->isRefund() || $sale->status !== PosSale::STATUS_COMPLETED) {
            throw new DomainException('Only a completed sale with nothing returned can be voided.');
        }
        if ($sale->shift?->status !== PosShift::STATUS_OPEN) {
            throw new DomainException('This sale is from a closed shift. Use a return instead.');
        }
        if ($sale->payments()->where('method', 'momo_prompt')->where('status', PosPayment::PAID)->exists()) {
            throw new DomainException('This sale was paid by a mobile money prompt. Use a return instead and record how the money went back.');
        }

        $ownAndRecent = $sale->cashier_id === (string) $user->uuid && $sale->completed_at !== null && $sale->completed_at->gt(now()->subMinutes(self::SELF_VOID_MINUTES));
        if (! $ownAndRecent) {
            $this->approve((string) $sale->tenant_id, $approval, 'void');
        }

        return DB::connection('tenant')->transaction(function () use ($sale, $user, $reason): PosSale {
            $locked = PosSale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== PosSale::STATUS_COMPLETED) {
                throw new DomainException('This sale has already been voided or returned.');
            }
            $this->stock->applyLines((string) $locked->tenant_id, $this->quantities($locked->lines()->get()), 'return', 'pos_sale', (int) $locked->id, 'Voided '.$locked->number, now(), userId: (string) $user->uuid);
            $locked->update([
                'status' => PosSale::STATUS_VOIDED,
                'voided_at' => now(),
                'voided_by' => (string) $user->uuid,
                'void_reason' => $reason,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * @param  list<array{sale_line_id: int, quantity_thousandths: int, restock: bool}>  $lines
     * @param  array{user_id?: string, pin?: string}|null  $approval
     * @param  PosRegister|null  $register  the till handing the money back; the sale's own till when not given
     */
    public function refund(PosSale $sale, User $user, array $lines, string $method, ?string $reference, ?array $approval, ?PosRegister $register = null): PosSale
    {
        $tenantId = (string) $sale->tenant_id;
        if ($sale->isRefund() || ! in_array($sale->status, [PosSale::STATUS_COMPLETED, PosSale::STATUS_PART_REFUNDED], true)) {
            throw new DomainException('Only a completed sale can have items returned.');
        }
        if ($lines === []) {
            throw new DomainException('Choose what is being returned.');
        }
        if (! in_array($method, self::REFUND_METHODS, true)) {
            throw new DomainException('Choose how the money goes back.');
        }
        $reference = $reference !== null && mb_trim($reference) !== '' ? mb_trim($reference) : null;
        if (in_array($method, ['card', 'momo_manual'], true) && $reference === null) {
            throw new DomainException('Enter the '.($method === 'card' ? 'card machine' : 'mobile money transfer').' reference for the refund.');
        }
        $register ??= $sale->register;
        $shift = $register instanceof PosRegister ? PosShift::openFor($register) : null;
        if (! $shift instanceof PosShift) {
            throw new DomainException('Open a shift on this till before giving a refund.');
        }
        $approvedBy = $this->settings->for($tenantId)->refunds_need_approval ? $this->approve($tenantId, $approval, 'refund') : null;

        return DB::connection('tenant')->transaction(function () use ($sale, $user, $lines, $method, $reference, $register, $shift, $approvedBy, $tenantId): PosSale {
            $original = PosSale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $soldLines = PosSaleLine::query()->where('sale_id', $original->id)->lockForUpdate()->get()->keyBy('id');

            $refundLines = [];
            $restock = [];
            foreach ($lines as $request) {
                $line = $soldLines->get((int) $request['sale_line_id']) ?? throw new DomainException('That line is not on this receipt.');
                $quantity = (int) $request['quantity_thousandths'];
                if ($quantity <= 0) {
                    throw new DomainException('Return quantities must be above zero.');
                }
                if ($line->returned_thousandths + $quantity > $line->quantity_thousandths) {
                    throw new DomainException('You cannot return more than was sold of '.$line->description.'.');
                }
                $refundLines[] = [...$this->share($line, $quantity), 'restock' => (bool) $request['restock']];
                $line->returned_thousandths += $quantity;
                $line->save();
                if ((bool) $request['restock'] && $line->fin_item_id !== null) {
                    $restock[$line->fin_item_id] = ($restock[$line->fin_item_id] ?? 0) + $quantity;
                }
            }

            $refund = PosSale::query()->create([
                'tenant_id' => $tenantId,
                'register_id' => $register->id,
                'shift_id' => $shift->id,
                'number' => $this->numbers->next($tenantId, 'pos-'.$register->id, (string) $register->receipt_prefix),
                'status' => PosSale::STATUS_COMPLETED,
                'contact_id' => $original->contact_id,
                'cashier_id' => (string) $user->uuid,
                'subtotal' => array_sum(array_map(fn (array $line): int => (int) round($line['unit_price'] * $line['quantity_thousandths'] / 1000), $refundLines)),
                'discount_total' => array_sum(array_column($refundLines, 'discount')),
                'tax_total' => array_sum(array_column($refundLines, 'tax_amount')),
                'total' => array_sum(array_column($refundLines, 'line_total')),
                'paid_total' => array_sum(array_column($refundLines, 'line_total')),
                'client_reference' => (string) Str::uuid(),
                'refund_of_sale_id' => $original->id,
                'approved_by' => $approvedBy,
                'completed_at' => now(),
            ]);
            foreach ($refundLines as $position => $line) {
                $refund->lines()->create(['position' => $position, ...$line]);
            }
            $refund->payments()->create(['tenant_id' => $tenantId, 'method' => $method, 'amount' => (int) $refund->total, 'reference' => $reference, 'status' => PosPayment::PAID, 'received_by' => (string) $user->uuid]);

            $this->stock->applyLines($tenantId, $restock, 'return', 'pos_sale', (int) $refund->id, 'Return '.$refund->number.' of '.$original->number, now(), userId: (string) $user->uuid);

            $fullyReturned = $soldLines->every(fn (PosSaleLine $line): bool => $line->returned_thousandths >= $line->quantity_thousandths);
            $original->update(['status' => $fullyReturned ? PosSale::STATUS_REFUNDED : PosSale::STATUS_PART_REFUNDED]);

            return $refund->refresh();
        });
    }

    /**
     * The negative share of a sold line for a returned quantity. The last return of a line takes whatever is
     * left, so the returns always add up exactly to what was paid.
     *
     * @return array<string, mixed>
     */
    private function share(PosSaleLine $line, int $quantity): array
    {
        $alreadyReturned = PosSaleLine::query()->where('return_of_line_id', $line->id)->get();
        $isLast = $line->returned_thousandths + $quantity === (int) $line->quantity_thousandths;
        $part = fn (string $column): int => $isLast
            ? (int) $line->{$column} + (int) $alreadyReturned->sum($column)
            : (int) round($line->{$column} * $quantity / $line->quantity_thousandths);

        return [
            'pos_item_id' => $line->pos_item_id,
            'fin_item_id' => $line->fin_item_id,
            'description' => $line->description,
            'quantity_thousandths' => -$quantity,
            'unit_price' => $line->unit_price,
            'discount' => -$part('discount'),
            'tax_id' => $line->tax_id,
            'tax_amount' => -$part('tax_amount'),
            'net_amount' => -$part('net_amount'),
            'line_total' => -$part('line_total'),
            'income_account_id' => $line->income_account_id,
            'return_of_line_id' => $line->id,
        ];
    }

    /**
     * @param  iterable<PosSaleLine>  $lines
     * @return array<int, int>
     */
    private function quantities(iterable $lines): array
    {
        $quantities = [];
        foreach ($lines as $line) {
            if ($line->fin_item_id !== null) {
                $quantities[$line->fin_item_id] = ($quantities[$line->fin_item_id] ?? 0) + (int) $line->quantity_thousandths;
            }
        }

        return $quantities;
    }

    /** @param  array{user_id?: string, pin?: string}|null  $approval */
    private function approve(string $tenantId, ?array $approval, string $action): string
    {
        if (! isset($approval['user_id'], $approval['pin']) || $approval['pin'] === '') {
            throw new DomainException(($action === 'void' ? 'This void' : 'This refund')." needs a manager's approval.");
        }

        return (string) $this->approvals->verify($tenantId, (string) $approval['user_id'], (string) $approval['pin'], $action)->uuid;
    }
}
