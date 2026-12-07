<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Support;

/**
 * The priced basket: every amount in minor units.
 *
 * @phpstan-type BasketLine array{pos_item_id: int, fin_item_id: int, description: string, quantity_thousandths: int, unit_price: int, discount: int, net_amount: int, tax_id: int|null, tax_amount: int, line_total: int, income_account_id: int|null}
 */
final readonly class BasketTotals
{
    /**
     * @param  list<BasketLine>  $lines
     * @param  int  $subtotal  shelf value before any discount
     * @param  int  $maxDiscountBp  the largest discount given, as basis points of the line or basket it was taken from
     */
    public function __construct(
        public array $lines,
        public int $subtotal,
        public int $discount_total,
        public int $tax_total,
        public int $total,
        public int $maxDiscountBp,
    ) {}

    /** The amount added to (positive) or taken from (negative) the total when it is paid in cash. */
    public function cashRounding(string $method): int
    {
        if ($method !== 'ten_pesewas') {
            return 0;
        }

        return (int) (round($this->total / 10) * 10) - $this->total;
    }
}
