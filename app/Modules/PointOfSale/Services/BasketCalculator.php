<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Modules\Finance\Models\FinTax;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Support\BasketTotals;
use DomainException;

/**
 * Prices a basket. Each line is rounded once. With tax-inclusive prices the tax is taken out of the line
 * total; otherwise it is added on top. A basket discount is shared over the lines in proportion to their
 * value, with any remainder on the last line.
 */
final class BasketCalculator
{
    public function __construct(private readonly PosSettings $settings, private readonly FinanceSettings $financeSettings) {}

    /**
     * @param  list<array{pos_item_id: int, quantity_thousandths: int, discount?: array{type: string, value: int}|null}>  $lines
     * @param  array{type: string, value: int}|null  $basketDiscount  amount in minor units, or percent in basis points
     */
    public function calculate(string $tenantId, array $lines, ?array $basketDiscount = null): BasketTotals
    {
        if ($lines === []) {
            throw new DomainException('The basket is empty.');
        }

        $items = PosItem::query()->where('tenant_id', $tenantId)->whereIn('id', array_column($lines, 'pos_item_id'))->with('finItem')->get()->keyBy('id');
        $includeTax = (bool) $this->settings->for($tenantId)->prices_include_tax;
        $rates = $this->financeSettings->for($tenantId)->tax_enabled
            ? FinTax::query()->where('tenant_id', $tenantId)->where('is_active', true)->pluck('rate_basis_points', 'id')->all()
            : [];

        $maxDiscountBp = 0;
        $priced = [];
        foreach ($lines as $line) {
            $item = $items->get($line['pos_item_id']);
            if ($item === null || $item->finItem === null) {
                throw new DomainException('That item is not on sale.');
            }
            $quantity = (int) $line['quantity_thousandths'];
            if ($quantity <= 0) {
                throw new DomainException('Quantities must be above zero.');
            }
            $gross = (int) round($item->shelf_price * $quantity / 1000);
            $discount = $this->discountOn($gross, $line['discount'] ?? null, 'A discount cannot be more than the line.');
            if ($gross > 0) {
                $maxDiscountBp = max($maxDiscountBp, (int) round($discount * 10_000 / $gross));
            }
            $priced[] = ['item' => $item, 'quantity' => $quantity, 'gross' => $gross, 'discount' => $discount];
        }

        $afterLineDiscounts = array_sum(array_map(fn (array $line): int => $line['gross'] - $line['discount'], $priced));
        $basketAmount = $this->discountOn($afterLineDiscounts, $basketDiscount, 'A discount cannot be more than the basket.');
        if ($basketAmount > 0) {
            $maxDiscountBp = max($maxDiscountBp, (int) round($basketAmount * 10_000 / $afterLineDiscounts));
            $priced = $this->spread($priced, $basketAmount, $afterLineDiscounts);
        }

        $result = [];
        foreach ($priced as $line) {
            $item = $line['item'];
            $taxId = $item->finItem->tax_id !== null && array_key_exists($item->finItem->tax_id, $rates) ? (int) $item->finItem->tax_id : null;
            $rate = $taxId === null ? 0 : (int) $rates[$taxId];
            $value = $line['gross'] - $line['discount'];
            if ($includeTax) {
                $tax = (int) round($value * $rate / (10_000 + $rate));
                [$net, $lineTotal] = [$value - $tax, $value];
            } else {
                $tax = (int) round($value * $rate / 10_000);
                [$net, $lineTotal] = [$value, $value + $tax];
            }
            $result[] = [
                'pos_item_id' => $item->id,
                'fin_item_id' => $item->finItem->id,
                'description' => (string) $item->finItem->name,
                'quantity_thousandths' => $line['quantity'],
                'unit_price' => (int) $item->shelf_price,
                'discount' => $line['discount'],
                'net_amount' => $net,
                'tax_id' => $taxId,
                'tax_amount' => $tax,
                'line_total' => $lineTotal,
                'income_account_id' => $item->finItem->income_account_id,
            ];
        }

        return new BasketTotals(
            lines: $result,
            subtotal: array_sum(array_column($priced, 'gross')),
            discount_total: array_sum(array_column($result, 'discount')),
            tax_total: array_sum(array_column($result, 'tax_amount')),
            total: array_sum(array_column($result, 'line_total')),
            maxDiscountBp: $maxDiscountBp,
        );
    }

    /** @param  array{type: string, value: int}|null  $discount */
    private function discountOn(int $base, ?array $discount, string $tooLarge): int
    {
        if ($discount === null || (int) ($discount['value'] ?? 0) === 0) {
            return 0;
        }
        $value = (int) $discount['value'];
        if ($value < 0) {
            throw new DomainException('A discount cannot be negative.');
        }
        $amount = match ($discount['type'] ?? null) {
            'amount' => $value,
            'percent' => $value > 10_000 ? throw new DomainException($tooLarge) : (int) round($base * $value / 10_000),
            default => throw new DomainException('Choose an amount or a percentage discount.'),
        };
        if ($amount > $base) {
            throw new DomainException($tooLarge);
        }

        return $amount;
    }

    /**
     * Share the basket discount in proportion to each line's value after its own discount; the remainder
     * goes on the last line that still has value left to discount.
     *
     * @param  list<array{item: PosItem, quantity: int, gross: int, discount: int}>  $priced
     * @return list<array{item: PosItem, quantity: int, gross: int, discount: int}>
     */
    private function spread(array $priced, int $amount, int $base): array
    {
        $given = 0;
        foreach ($priced as $index => $line) {
            $share = intdiv($amount * ($line['gross'] - $line['discount']), $base);
            $priced[$index]['discount'] += $share;
            $given += $share;
        }
        for ($index = count($priced) - 1; $index >= 0 && $given < $amount; $index--) {
            $room = $priced[$index]['gross'] - $priced[$index]['discount'];
            $extra = min($room, $amount - $given);
            $priced[$index]['discount'] += $extra;
            $given += $extra;
        }

        return $priced;
    }
}
