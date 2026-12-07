<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Modules\Finance\Models\FinTax;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Services\BasketCalculator;
use App\Modules\PointOfSale\Services\PosSettings;

require_once __DIR__.'/PosTestHelpers.php';

function basketVat(Tenant $tenant, bool $enabled = true): FinTax
{
    app(FinanceSettings::class)->for($tenant->id)->forceFill(['tax_enabled' => $enabled])->save();

    return FinTax::query()->create(['tenant_id' => $tenant->id, 'name' => 'VAT 20%', 'components' => [], 'rate_basis_points' => 2000, 'is_active' => true]);
}

/** @return array{pos_item_id: int, quantity_thousandths: int, discount: array{type: string, value: int}|null} */
function basketLine(PosItem $item, int $quantityThousandths = 1000, ?array $discount = null): array
{
    return ['pos_item_id' => $item->id, 'quantity_thousandths' => $quantityThousandths, 'discount' => $discount];
}

test('one item at 120.00 including 20% tax is 100.00 net and 20.00 tax', function (): void {
    [, $tenant] = createPosContext();
    $tax = basketVat($tenant);
    $item = posItem($tenant, 'Rice', 12_000, taxId: $tax->id);

    $totals = app(BasketCalculator::class)->calculate($tenant->id, [basketLine($item)]);

    expect($totals->lines[0]['net_amount'])->toBe(10_000)->and($totals->lines[0]['tax_amount'])->toBe(2_000)
        ->and($totals->lines[0]['tax_id'])->toBe($tax->id)
        ->and($totals->tax_total)->toBe(2_000)->and($totals->total)->toBe(12_000)->and($totals->subtotal)->toBe(12_000);
});

test('a line of 1.500 at 3.33 is rounded once to 5.00', function (): void {
    [, $tenant] = createPosContext();
    $item = posItem($tenant, 'Tomatoes', 333);

    $totals = app(BasketCalculator::class)->calculate($tenant->id, [basketLine($item, 1_500)]);

    expect($totals->lines[0]['line_total'])->toBe(500)->and($totals->total)->toBe(500);
});

test('a 10% basket discount on lines of 60.00 and 40.00 takes 6.00 and 4.00', function (): void {
    [, $tenant] = createPosContext();
    $a = posItem($tenant, 'Shirt', 6_000);
    $b = posItem($tenant, 'Cap', 4_000);

    $totals = app(BasketCalculator::class)->calculate($tenant->id, [basketLine($a), basketLine($b)], ['type' => 'percent', 'value' => 1_000]);

    expect(array_column($totals->lines, 'discount'))->toBe([600, 400])
        ->and($totals->discount_total)->toBe(1_000)->and($totals->total)->toBe(9_000)
        ->and($totals->maxDiscountBp)->toBe(1_000);
});

test('a basket discount that does not divide evenly puts the remainder on the last line', function (): void {
    [, $tenant] = createPosContext();
    $items = [posItem($tenant, 'A', 1_000), posItem($tenant, 'B', 1_000), posItem($tenant, 'C', 1_000)];

    $totals = app(BasketCalculator::class)->calculate($tenant->id, array_map(fn (PosItem $item): array => basketLine($item), $items), ['type' => 'amount', 'value' => 100]);

    expect(array_column($totals->lines, 'discount'))->toBe([33, 33, 34])->and($totals->total)->toBe(2_900);
});

test('prices excluding tax add 20% on top of 100.00', function (): void {
    [, $tenant] = createPosContext();
    $tax = basketVat($tenant);
    app(PosSettings::class)->for($tenant->id)->update(['prices_include_tax' => false]);
    $item = posItem($tenant, 'Service', 10_000, taxId: $tax->id);

    $totals = app(BasketCalculator::class)->calculate($tenant->id, [basketLine($item)]);

    expect($totals->lines[0]['net_amount'])->toBe(10_000)->and($totals->tax_total)->toBe(2_000)->and($totals->total)->toBe(12_000);
});

test('no tax is charged while tax is switched off in Finance', function (): void {
    [, $tenant] = createPosContext();
    $tax = basketVat($tenant, enabled: false);
    $item = posItem($tenant, 'Rice', 12_000, taxId: $tax->id);

    $totals = app(BasketCalculator::class)->calculate($tenant->id, [basketLine($item)]);

    expect($totals->tax_total)->toBe(0)->and($totals->lines[0]['tax_id'])->toBeNull()->and($totals->total)->toBe(12_000);
});

test('cash totals round to the nearest 10 pesewas', function (int $price, int $rounding): void {
    [, $tenant] = createPosContext();
    $item = posItem($tenant, 'Bread', $price);

    $totals = app(BasketCalculator::class)->calculate($tenant->id, [basketLine($item)]);

    expect($totals->cashRounding('ten_pesewas'))->toBe($rounding)->and($totals->cashRounding('none'))->toBe(0);
})->with([
    '12.34 to 12.30' => [1_234, -4],
    '12.35 to 12.40' => [1_235, 5],
]);

test('a discount above the line total is refused', function (): void {
    [, $tenant] = createPosContext();
    $item = posItem($tenant, 'Soap', 1_000);

    app(BasketCalculator::class)->calculate($tenant->id, [basketLine($item, 1_000, ['type' => 'amount', 'value' => 1_001])]);
})->throws(DomainException::class, 'A discount cannot be more than the line.');
