<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Models\FinTax;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\Finance\Services\StockService;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Models\PosShift;
use App\Modules\PointOfSale\Services\ManagerApproval;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Modules\PointOfSale\Services\ReturnService;
use App\Modules\PointOfSale\Services\SaleService;
use App\Modules\PointOfSale\Services\ShiftService;
use Illuminate\Support\Str;

require_once __DIR__.'/PosTestHelpers.php';

/** @return array{0: User, 1: Tenant, 2: PosRegister, 3: User} a cashier on an open shift and a manager with PIN 4321 */
function returnsContext(): array
{
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell', 'pos.shift.own']);
    app(PosSettings::class)->applyPreset($tenant->id, 'shop');
    $register = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC']);
    app(ShiftService::class)->open($register, $cashier, 0);
    $manager = User::factory()->create();
    $manager->givePermissionTo('pos.approve');
    app(ManagerApproval::class)->setPin($tenant->id, $manager, '4321');

    return [$cashier, $tenant, $register, $manager];
}

/** @param  list<array{0: PosItem, 1: int}>  $lines */
function cashSale(PosRegister $register, User $cashier, array $lines, string $method = 'cash', ?string $reference = null): PosSale
{
    $sales = app(SaleService::class);
    $total = 0;
    $payloadLines = [];
    foreach ($lines as [$item, $quantity]) {
        $payloadLines[] = ['pos_item_id' => $item->id, 'quantity_thousandths' => $quantity, 'discount' => null];
        $total += (int) round($item->shelf_price * $quantity / 1000);
    }

    return $sales->complete($register, $cashier, [
        'client_reference' => (string) Str::uuid(), 'lines' => $payloadLines, 'basket_discount' => null, 'contact_id' => null, 'approval' => null,
        'payments' => [['method' => $method, 'amount' => $total, 'tendered' => $total, 'reference' => $reference]],
    ]);
}

function approval(User $manager, string $pin = '4321'): array
{
    return ['user_id' => (string) $manager->uuid, 'pin' => $pin];
}

test("a void in the same shift puts stock back and needs no PIN for the cashier's own sale within 5 minutes", function (): void {
    [$cashier, $tenant, $register] = returnsContext();
    $item = posItem($tenant, 'Soap', 1_000);
    $sale = cashSale($register, $cashier, [[$item, 3_000]]);

    $voided = app(ReturnService::class)->void($sale, $cashier, 'Rang up the wrong item', null);

    expect($voided->status)->toBe(PosSale::STATUS_VOIDED)->and($voided->void_reason)->toBe('Rang up the wrong item')
        ->and($voided->voided_by)->toBe((string) $cashier->uuid)
        ->and(app(StockService::class)->onHand($item->finItem))->toBe(10_000)
        ->and(app(ShiftService::class)->expectedCash(PosShift::openFor($register)))->toBe(0);
});

test('a void after 5 minutes needs a manager', function (): void {
    [$cashier, $tenant, $register, $manager] = returnsContext();
    $sale = cashSale($register, $cashier, [[posItem($tenant, 'Soap', 1_000), 1_000]]);
    $this->travel(6)->minutes();

    expect(fn () => app(ReturnService::class)->void($sale, $cashier, 'Customer changed mind', null))->toThrow(DomainException::class, "needs a manager's approval");

    expect(app(ReturnService::class)->void($sale, $cashier, 'Customer changed mind', approval($manager))->status)->toBe(PosSale::STATUS_VOIDED);
});

test('a void from a closed shift is refused with "Use a return instead."', function (): void {
    [$cashier, $tenant, $register, $manager] = returnsContext();
    $sale = cashSale($register, $cashier, [[posItem($tenant, 'Soap', 1_000), 1_000]]);
    app(ShiftService::class)->close(PosShift::openFor($register), $cashier, 1_000, null);

    expect(fn () => app(ReturnService::class)->void($sale, $manager, 'Late', approval($manager)))->toThrow(DomainException::class, 'Use a return instead.');
});

test('a part return refunds the right share including tax and marks the sale part refunded', function (): void {
    [$cashier, $tenant, $register, $manager] = returnsContext();
    app(FinanceSettings::class)->for($tenant->id)->forceFill(['tax_enabled' => true])->save();
    $tax = FinTax::query()->create(['tenant_id' => $tenant->id, 'name' => 'VAT 20%', 'components' => [], 'rate_basis_points' => 2000, 'is_active' => true]);
    $item = posItem($tenant, 'Rice 5kg', 12_000, taxId: $tax->id);
    $sale = cashSale($register, $cashier, [[$item, 3_000]]);
    $line = $sale->lines()->sole();

    $refund = app(ReturnService::class)->refund($sale, $cashier, [['sale_line_id' => $line->id, 'quantity_thousandths' => 1_000, 'restock' => true]], 'cash', null, approval($manager));

    expect($refund->refund_of_sale_id)->toBe($sale->id)->and($refund->total)->toBe(-12_000)->and($refund->tax_total)->toBe(-2_000)
        ->and($refund->payments()->sole()->only(['method', 'amount']))->toBe(['method' => 'cash', 'amount' => -12_000])
        ->and($line->fresh()->returned_thousandths)->toBe(1_000)
        ->and($sale->fresh()->status)->toBe(PosSale::STATUS_PART_REFUNDED)
        ->and(app(StockService::class)->onHand($item->finItem))->toBe(8_000)
        ->and(app(ShiftService::class)->expectedCash(PosShift::openFor($register)))->toBe(24_000);
});

test('returning more than was sold, across two returns, is refused', function (): void {
    [$cashier, $tenant, $register, $manager] = returnsContext();
    $sale = cashSale($register, $cashier, [[posItem($tenant, 'Soap', 1_000), 2_000]]);
    $line = $sale->lines()->sole();
    $returns = app(ReturnService::class);
    $returns->refund($sale, $cashier, [['sale_line_id' => $line->id, 'quantity_thousandths' => 1_500, 'restock' => true]], 'cash', null, approval($manager));

    expect(fn () => $returns->refund($sale->fresh(), $cashier, [['sale_line_id' => $line->id, 'quantity_thousandths' => 1_000, 'restock' => true]], 'cash', null, approval($manager)))
        ->toThrow(DomainException::class, 'more than was sold');

    $returns->refund($sale->fresh(), $cashier, [['sale_line_id' => $line->id, 'quantity_thousandths' => 500, 'restock' => true]], 'cash', null, approval($manager));
    expect($sale->fresh()->status)->toBe(PosSale::STATUS_REFUNDED)
        ->and(PosSale::query()->where('refund_of_sale_id', $sale->id)->sum('total'))->toEqual(-2_000);
});

test('an item returned as damaged is not put back in stock', function (): void {
    [$cashier, $tenant, $register, $manager] = returnsContext();
    $item = posItem($tenant, 'Kettle', 15_000);
    $sale = cashSale($register, $cashier, [[$item, 1_000]]);

    app(ReturnService::class)->refund($sale, $cashier, [['sale_line_id' => $sale->lines()->sole()->id, 'quantity_thousandths' => 1_000, 'restock' => false]], 'cash', null, approval($manager));

    expect(app(StockService::class)->onHand($item->finItem))->toBe(9_000);
});

test('a refund needs a manager when refunds need approval, and not when they do not', function (): void {
    [$cashier, $tenant, $register] = returnsContext();
    $sale = cashSale($register, $cashier, [[posItem($tenant, 'Soap', 1_000), 2_000]]);
    $line = $sale->lines()->sole();

    expect(fn () => app(ReturnService::class)->refund($sale, $cashier, [['sale_line_id' => $line->id, 'quantity_thousandths' => 1_000, 'restock' => true]], 'cash', null, null))
        ->toThrow(DomainException::class, "needs a manager's approval");

    app(PosSettings::class)->for($tenant->id)->update(['refunds_need_approval' => false]);
    expect(app(ReturnService::class)->refund($sale, $cashier, [['sale_line_id' => $line->id, 'quantity_thousandths' => 1_000, 'restock' => true]], 'cash', null, null)->total)->toBe(-1_000);
});

test('a refunded mobile money prompt sale records how the money went back', function (): void {
    [$cashier, $tenant, $register, $manager] = returnsContext();
    $sale = cashSale($register, $cashier, [[posItem($tenant, 'Soap', 1_000), 1_000]]);
    $sale->payments()->update(['method' => 'momo_prompt', 'gateway_reference' => 'pos_test_1']);

    expect(fn () => app(ReturnService::class)->void($sale, $cashier, 'Wrong', null))->toThrow(DomainException::class, 'Use a return');
    expect(fn () => app(ReturnService::class)->refund($sale, $cashier, [['sale_line_id' => $sale->lines()->sole()->id, 'quantity_thousandths' => 1_000, 'restock' => true]], 'momo_manual', null, approval($manager)))
        ->toThrow(DomainException::class, 'reference');

    $refund = app(ReturnService::class)->refund($sale, $cashier, [['sale_line_id' => $sale->lines()->sole()->id, 'quantity_thousandths' => 1_000, 'restock' => true]], 'momo_manual', 'MOMO-TRF-889', approval($manager));
    expect($refund->payments()->sole()->only(['method', 'amount', 'reference']))->toBe(['method' => 'momo_manual', 'amount' => -1_000, 'reference' => 'MOMO-TRF-889']);
});

test('the sales list, a receipt page and the return form work over HTTP', function (): void {
    [$cashier, $tenant, $register, $manager] = returnsContext();
    $sale = cashSale($register, $cashier, [[posItem($tenant, 'Soap', 1_000), 2_000]]);
    $line = $sale->lines()->sole();

    $this->actingAs($cashier)->get('/point-of-sale/sales')->assertOk()->assertSee($sale->number);
    $this->actingAs($cashier)->get('/point-of-sale/sales/'.$sale->uuid)->assertOk()->assertSee('Soap')->assertSee('Return items');
    $this->actingAs($cashier)->post('/point-of-sale/sales/'.$sale->uuid.'/refund', [
        'lines' => [$line->id => ['quantity' => '1', 'restock' => '1']], 'method' => 'cash', 'approval_user_id' => (string) $manager->uuid, 'approval_pin' => '4321',
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($sale->fresh()->status)->toBe(PosSale::STATUS_PART_REFUNDED);
});
