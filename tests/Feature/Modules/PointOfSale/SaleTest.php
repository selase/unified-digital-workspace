<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Models\FinStockMovement;
use App\Modules\Finance\Services\StockService;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Services\ManagerApproval;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Modules\PointOfSale\Services\SaleService;
use App\Modules\PointOfSale\Services\ShiftService;
use Illuminate\Support\Str;

require_once __DIR__.'/PosTestHelpers.php';

/** @return array{0: User, 1: Tenant, 2: PosRegister} a cashier with an open shift on a till */
function sellingContext(): array
{
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell', 'pos.shift.own']);
    app(PosSettings::class)->applyPreset($tenant->id, 'shop');
    $register = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC']);
    app(ShiftService::class)->open($register, $cashier, 0);

    return [$cashier, $tenant, $register];
}

/** @param  list<array<string, mixed>>  $payments */
function salePayload(PosItem $item, array $payments, int $quantity = 1_000, array $extra = []): array
{
    return [
        'client_reference' => (string) Str::uuid(),
        'lines' => [['pos_item_id' => $item->id, 'quantity_thousandths' => $quantity, 'discount' => null]],
        'basket_discount' => null,
        'contact_id' => null,
        'payments' => $payments,
        'approval' => null,
        ...$extra,
    ];
}

function posManager(Tenant $tenant, string $pin = '4321'): User
{
    $manager = User::factory()->create();
    $manager->givePermissionTo('pos.approve');
    app(ManagerApproval::class)->setPin($tenant->id, $manager, $pin);

    return $manager;
}

test('a cash sale records the sale, lines, payment and change and takes the items out of stock', function (): void {
    [$cashier, $tenant, $register] = sellingContext();
    $item = posItem($tenant, 'Rice 5kg', 12_000);

    $sale = app(SaleService::class)->complete($register, $cashier, salePayload($item, [['method' => 'cash', 'amount' => 24_000, 'tendered' => 30_000]], 2_000));

    expect($sale->status)->toBe(PosSale::STATUS_COMPLETED)->and($sale->number)->toBe('FC00001')->and($sale->total)->toBe(24_000)
        ->and($sale->change_given)->toBe(6_000)->and($sale->paid_total)->toBe(24_000)->and($sale->cashier_id)->toBe((string) $cashier->uuid)
        ->and($sale->lines()->count())->toBe(1)->and($sale->lines()->first()->line_total)->toBe(24_000)
        ->and($sale->payments()->sole()->only(['method', 'amount', 'tendered']))->toBe(['method' => 'cash', 'amount' => 24_000, 'tendered' => 30_000])
        ->and(app(StockService::class)->onHand($item->finItem))->toBe(8_000)
        ->and(FinStockMovement::query()->where('source_type', 'pos_sale')->where('source_id', $sale->id)->value('kind'))->toBe('sale');
});

test('the server ignores totals sent by the device', function (): void {
    [$cashier, $tenant, $register] = sellingContext();
    $item = posItem($tenant, 'Rice 5kg', 12_000);

    $this->actingAs($cashier)->postJson('/point-of-sale/sales', [
        'register_id' => $register->id, ...salePayload($item, [['method' => 'cash', 'amount' => 12_000, 'tendered' => 12_000]]), 'total' => 100,
    ])->assertCreated()->assertJsonPath('sale.total', 12_000);

    expect(PosSale::query()->sole()->total)->toBe(12_000);
});

test('the same client reference twice gives one sale, one payment and one stock movement', function (): void {
    [$cashier, $tenant, $register] = sellingContext();
    $item = posItem($tenant, 'Soap', 1_000);
    $payload = salePayload($item, [['method' => 'cash', 'amount' => 1_000, 'tendered' => 1_000]]);

    $first = app(SaleService::class)->complete($register, $cashier, $payload);
    $second = app(SaleService::class)->complete($register, $cashier, $payload);

    expect($second->id)->toBe($first->id)->and(PosSale::query()->count())->toBe(1)->and(PosPayment::query()->count())->toBe(1)
        ->and(FinStockMovement::query()->where('kind', 'sale')->count())->toBe(1);
});

test('the last unit sold twice: the second sale is told there is not enough stock', function (): void {
    [$cashier, $tenant, $register] = sellingContext();
    $item = posItem($tenant, 'Last kettle', 15_000, opening: 1);
    $sales = app(SaleService::class);
    $sales->complete($register, $cashier, salePayload($item, [['method' => 'cash', 'amount' => 15_000, 'tendered' => 15_000]]));

    expect(fn () => $sales->complete($register, $cashier, salePayload($item, [['method' => 'cash', 'amount' => 15_000, 'tendered' => 15_000]])))
        ->toThrow(DomainException::class, 'Not enough stock of Last kettle')
        ->and(PosSale::query()->count())->toBe(1);
});

test('with negative stock allowed the second sale goes through and stock shows minus one', function (): void {
    [$cashier, $tenant, $register] = sellingContext();
    app(PosSettings::class)->setFeature($tenant->id, 'allow_negative_stock', true);
    $item = posItem($tenant, 'Last kettle', 15_000, opening: 1);
    $sales = app(SaleService::class);
    $sales->complete($register, $cashier, salePayload($item, [['method' => 'cash', 'amount' => 15_000, 'tendered' => 15_000]]));
    $sales->complete($register, $cashier, salePayload($item, [['method' => 'cash', 'amount' => 15_000, 'tendered' => 15_000]]));

    expect(app(StockService::class)->onHand($item->finItem))->toBe(-1_000);
});

test('a split payment of card and cash completes when they cover the total and is refused when they do not', function (): void {
    [$cashier, $tenant, $register] = sellingContext();
    $item = posItem($tenant, 'Shoes', 50_000);
    $sales = app(SaleService::class);

    $sale = $sales->complete($register, $cashier, salePayload($item, [['method' => 'card', 'amount' => 30_000, 'reference' => 'AUTH123'], ['method' => 'cash', 'amount' => 20_000, 'tendered' => 25_000]]));
    expect($sale->payments()->pluck('amount', 'method')->all())->toBe(['card' => 30_000, 'cash' => 20_000])->and($sale->change_given)->toBe(5_000);

    expect(fn () => $sales->complete($register, $cashier, salePayload($item, [['method' => 'card', 'amount' => 30_000, 'reference' => 'AUTH124'], ['method' => 'cash', 'amount' => 10_000, 'tendered' => 10_000]])))
        ->toThrow(DomainException::class, 'The payments do not cover the total.');
});

test('cash rounding to 10 pesewas applies to an all-cash sale', function (): void {
    [$cashier, $tenant, $register] = sellingContext();
    app(PosSettings::class)->for($tenant->id)->update(['cash_rounding' => 'ten_pesewas']);
    $item = posItem($tenant, 'Bread', 1_234);

    $sale = app(SaleService::class)->complete($register, $cashier, salePayload($item, [['method' => 'cash', 'amount' => 1_230, 'tendered' => 1_230]]));

    expect($sale->total)->toBe(1_234)->and($sale->rounding)->toBe(-4)->and($sale->paid_total)->toBe(1_230)->and($sale->payments()->sole()->amount)->toBe(1_230);
});

test('a 15% discount needs a manager PIN when the limit is 10%', function (): void {
    [$cashier, $tenant, $register] = sellingContext();
    $item = posItem($tenant, 'Shirt', 10_000);
    $manager = posManager($tenant);
    $discounted = fn (?array $approval): array => salePayload($item, [['method' => 'cash', 'amount' => 8_500, 'tendered' => 8_500]], extra: [
        'basket_discount' => ['type' => 'percent', 'value' => 1_500], 'approval' => $approval,
    ]);

    expect(fn () => app(SaleService::class)->complete($register, $cashier, $discounted(null)))->toThrow(DomainException::class, "This discount needs a manager's approval.");

    $sale = app(SaleService::class)->complete($register, $cashier, $discounted(['user_id' => (string) $manager->uuid, 'pin' => '4321']));
    expect($sale->total)->toBe(8_500)->and($sale->approved_by)->toBe((string) $manager->uuid);
});

test('a wrong PIN five times locks the PIN for 15 minutes', function (): void {
    [, $tenant] = sellingContext();
    $manager = posManager($tenant);
    $approvals = app(ManagerApproval::class);

    foreach (range(1, 5) as $attempt) {
        expect(fn () => $approvals->verify($tenant->id, (string) $manager->uuid, '0000', 'discount'))->toThrow(DomainException::class, 'Wrong PIN.');
    }

    expect(fn () => $approvals->verify($tenant->id, (string) $manager->uuid, '4321', 'discount'))->toThrow(DomainException::class, 'Too many wrong PINs.');
    $this->travel(16)->minutes();
    expect($approvals->verify($tenant->id, (string) $manager->uuid, '4321', 'discount')->id)->toBe($manager->id);
});

test('a PIN only approves for someone with pos.approve', function (): void {
    [$cashier, $tenant] = sellingContext();
    app(ManagerApproval::class)->setPin($tenant->id, $cashier, '1111');

    expect(fn () => app(ManagerApproval::class)->verify($tenant->id, (string) $cashier->uuid, '1111', 'discount'))->toThrow(DomainException::class, 'cannot approve');
});

test('selling without an open shift is refused', function (): void {
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell']);
    $register = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC']);
    $item = posItem($tenant, 'Soap', 1_000);

    expect(fn () => app(SaleService::class)->complete($register, $cashier, salePayload($item, [['method' => 'cash', 'amount' => 1_000, 'tendered' => 1_000]])))
        ->toThrow(DomainException::class, 'Open a shift on this till before selling.');
});

test('card and manual mobile money need a reference', function (string $method): void {
    [$cashier, $tenant, $register] = sellingContext();
    $item = posItem($tenant, 'Soap', 1_000);

    expect(fn () => app(SaleService::class)->complete($register, $cashier, salePayload($item, [['method' => $method, 'amount' => 1_000]])))
        ->toThrow(DomainException::class, 'reference');
})->with(['card', 'momo_manual']);

test('a sale over HTTP needs pos.sell and reports problems as a message', function (): void {
    [$cashier, $tenant, $register] = sellingContext();
    $item = posItem($tenant, 'Soap', 1_000, opening: 0);
    [$viewer] = [User::factory()->create()];
    $viewer->givePermissionTo('pos.view');

    $this->actingAs($viewer)->postJson('/point-of-sale/sales', ['register_id' => $register->id, ...salePayload($item, [['method' => 'cash', 'amount' => 1_000]])])->assertForbidden();
    $this->actingAs($cashier)->postJson('/point-of-sale/sales', ['register_id' => $register->id, ...salePayload($item, [['method' => 'cash', 'amount' => 1_000]])])
        ->assertUnprocessable()->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Not enough stock of Soap'));
});

test('a manager sets their approval PIN from the settings page', function (): void {
    [$manager, $tenant] = posUser(['pos.view', 'pos.approve']);

    $this->actingAs($manager)->get('/point-of-sale/settings')->assertOk()->assertSee('My approval PIN')->assertDontSee('Save settings');
    $this->actingAs($manager)->post('/point-of-sale/settings/pin', ['pin' => '2468', 'pin_confirmation' => '2468'])->assertRedirect()->assertSessionHasNoErrors();

    expect(app(ManagerApproval::class)->verify($tenant->id, (string) $manager->uuid, '2468', 'refund')->id)->toBe($manager->id);
});
