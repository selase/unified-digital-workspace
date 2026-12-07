<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Finance\Models\FinAccount;
use App\Modules\Finance\Services\LedgerService;
use App\Modules\PointOfSale\Models\PosCashMovement;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Models\PosShift;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Opening, cash movements and closing of a shift on a till.
 * Expected cash = float + cash taken on sales − cash refunded + pay-ins − pay-outs − drops.
 */
final class ShiftService
{
    /** Sales whose payments count towards the shift: voided, failed and unpaid sales do not. */
    public const COUNTED_STATUSES = [PosSale::STATUS_COMPLETED, PosSale::STATUS_REFUNDED, PosSale::STATUS_PART_REFUNDED];

    public function __construct(private readonly PosLedger $ledger, private readonly LedgerService $journals) {}

    public function open(PosRegister $register, User $user, int $float): PosShift
    {
        if ($register->is_active === false) {
            throw new DomainException('This till is switched off.');
        }
        if ($float < 0) {
            throw new DomainException('The opening float cannot be negative.');
        }

        try {
            return DB::connection('tenant')->transaction(function () use ($register, $user, $float): PosShift {
                PosRegister::query()->whereKey($register->id)->lockForUpdate()->first();
                if (PosShift::openFor($register) !== null) {
                    throw new DomainException('This till already has an open shift.');
                }

                return PosShift::query()->create([
                    'tenant_id' => $register->tenant_id,
                    'register_id' => $register->id,
                    'opened_by' => (string) $user->uuid,
                    'opened_at' => now(),
                    'opening_float' => $float,
                    'status' => PosShift::STATUS_OPEN,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('This till already has an open shift.');
        }
    }

    /** A pay-out may name the expense account it is booked to; otherwise it goes to cash over and short. */
    public function cashMovement(PosShift $shift, User $user, string $kind, int $amount, string $reason, ?int $accountId = null): PosCashMovement
    {
        $this->assertOpen($shift);
        if (! array_key_exists($kind, PosCashMovement::KINDS)) {
            throw new DomainException('Choose cash put in, paid out or taken to the bank.');
        }
        if ($amount <= 0) {
            throw new DomainException('The amount must be above zero.');
        }
        if (mb_trim($reason) === '') {
            throw new DomainException('Say what the cash was for.');
        }

        return PosCashMovement::query()->create([
            'tenant_id' => $shift->tenant_id,
            'shift_id' => $shift->id,
            'kind' => $kind,
            'amount' => $amount,
            'reason' => mb_trim($reason),
            'account_id' => $kind === 'pay_out' && $accountId !== null && FinAccount::query()->where('tenant_id', $shift->tenant_id)->whereKey($accountId)->exists() ? $accountId : null,
            'user_id' => (string) $user->uuid,
        ]);
    }

    public function expectedCash(PosShift $shift): int
    {
        $movements = $this->movementTotals($shift);

        return (int) $shift->opening_float
            + ($this->paymentTotals($shift)['cash'] ?? 0)
            + $movements['pay_in'] - $movements['pay_out'] - $movements['drop'];
    }

    public function close(PosShift $shift, User $user, int $counted, ?string $notes): PosShift
    {
        if ($counted < 0) {
            throw new DomainException('The counted cash cannot be negative.');
        }

        return DB::connection('tenant')->transaction(function () use ($shift, $user, $counted, $notes): PosShift {
            $locked = PosShift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($locked);
            if (PosSale::query()->where('shift_id', $locked->id)->where('status', PosSale::STATUS_PENDING_PAYMENT)->exists()) {
                throw new DomainException('A mobile money payment is still waiting. Confirm or cancel it before closing.');
            }
            $expected = $this->expectedCash($locked);
            $locked->update([
                'status' => PosShift::STATUS_CLOSED,
                'closed_by' => (string) $user->uuid,
                'closed_at' => now(),
                'expected_cash' => $expected,
                'counted_cash' => $counted,
                'difference' => $counted - $expected,
                'notes' => $notes !== null && mb_trim($notes) !== '' ? mb_trim($notes) : null,
            ]);

            return $locked;
        });
    }

    /**
     * A manager checks a closed shift and posts it to the books as one summary journal. Approving again does nothing.
     */
    public function approve(PosShift $shift, User $approver): PosShift
    {
        if (! $approver->can('pos.approve')) {
            throw new DomainException('Only someone who can approve shifts can do this.');
        }

        return DB::connection('tenant')->transaction(function () use ($shift, $approver): PosShift {
            $locked = PosShift::query()->whereKey($shift->id)->lockForUpdate()->with('register')->firstOrFail();
            if ($locked->status === PosShift::STATUS_POSTED) {
                return $locked;
            }
            if ($locked->status !== PosShift::STATUS_CLOSED) {
                throw new DomainException('Close the shift before approving it.');
            }
            $date = ($locked->closed_at ?? now())->copy()->startOfDay();
            $lines = $this->ledger->journalLines($locked);
            $journal = count($lines) >= 2
                ? $this->journals->post((string) $locked->tenant_id, $date, $lines, $locked->register?->name.' shift close '.$date->format('j M Y'), 'pos_shift', (int) $locked->id, (string) $approver->uuid)
                : null;
            $locked->update(['status' => PosShift::STATUS_POSTED, 'approved_by' => (string) $approver->uuid, 'approved_at' => now(), 'journal_id' => $journal?->id]);

            return $locked;
        });
    }

    /**
     * @return array{sales_count: int, sales_total: int, refunds_count: int, refunds_total: int, by_method: array<string, int>, movements: array{pay_in: int, pay_out: int, drop: int}, expected_cash: int, counted_cash: int|null, difference: int|null}
     */
    public function summary(PosShift $shift): array
    {
        $sales = PosSale::query()->where('shift_id', $shift->id)->whereIn('status', self::COUNTED_STATUSES);
        $refunds = (clone $sales)->whereNotNull('refund_of_sale_id');
        $sales->whereNull('refund_of_sale_id');

        return [
            'sales_count' => (clone $sales)->count(),
            'sales_total' => (int) (clone $sales)->sum('total'),
            'refunds_count' => (clone $refunds)->count(),
            'refunds_total' => (int) (clone $refunds)->sum('total'),
            'by_method' => $this->paymentTotals($shift),
            'movements' => $this->movementTotals($shift),
            'expected_cash' => $shift->status === PosShift::STATUS_OPEN ? $this->expectedCash($shift) : (int) $shift->expected_cash,
            'counted_cash' => $shift->counted_cash,
            'difference' => $shift->difference,
        ];
    }

    /** @return array<string, int> net amount kept per payment method; refunds are negative payments */
    private function paymentTotals(PosShift $shift): array
    {
        return PosPayment::query()
            ->where('status', PosPayment::PAID)
            ->whereHas('sale', fn ($sale) => $sale->where('shift_id', $shift->id)->whereIn('status', self::COUNTED_STATUSES))
            ->selectRaw('method, sum(amount) as total')
            ->groupBy('method')
            ->orderBy('method')
            ->pluck('total', 'method')
            ->map(fn ($total): int => (int) $total)
            ->sortBy(fn (int $total, string $method): string => $method === 'cash' ? '0' : '1'.$method)
            ->all();
    }

    /** @return array{pay_in: int, pay_out: int, drop: int} */
    private function movementTotals(PosShift $shift): array
    {
        $totals = PosCashMovement::query()->where('shift_id', $shift->id)->selectRaw('kind, sum(amount) as total')->groupBy('kind')->pluck('total', 'kind');

        return ['pay_in' => (int) ($totals['pay_in'] ?? 0), 'pay_out' => (int) ($totals['pay_out'] ?? 0), 'drop' => (int) ($totals['drop'] ?? 0)];
    }

    private function assertOpen(PosShift $shift): void
    {
        if ($shift->status !== PosShift::STATUS_OPEN) {
            throw new DomainException('This shift is closed.');
        }
    }
}
