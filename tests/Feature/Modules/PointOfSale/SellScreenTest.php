<?php

declare(strict_types=1);

use App\Modules\Finance\Models\FinTax;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\PointOfSale\Models\PosBarcode;
use App\Modules\PointOfSale\Models\PosHeldBasket;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Modules\PointOfSale\Services\ShiftService;
use Illuminate\Support\Str;

require_once __DIR__.'/PosTestHelpers.php';

test('the sell page asks to open a shift when none is open', function (): void {
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell', 'pos.shift.own']);
    app(PosSettings::class)->applyPreset($tenant->id, 'shop');
    $register = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC']);

    $this->actingAs($cashier)->get('/point-of-sale/sell')->assertOk()->assertSee('Open a shift to start selling')->assertSee('Open shift');

    app(ShiftService::class)->open($register, $cashier, 0);
    $this->actingAs($cashier)->get('/point-of-sale/sell')->assertOk()->assertSee('Front counter')->assertSee('x-data="posSell', false);
});

test('quote returns the same totals the sale will store', function (): void {
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell', 'pos.shift.own']);
    app(PosSettings::class)->applyPreset($tenant->id, 'shop');
    app(FinanceSettings::class)->for($tenant->id)->forceFill(['tax_enabled' => true])->save();
    $tax = FinTax::query()->create(['tenant_id' => $tenant->id, 'name' => 'VAT 20%', 'components' => [], 'rate_basis_points' => 2000, 'is_active' => true]);
    $register = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC']);
    app(ShiftService::class)->open($register, $cashier, 0);
    $item = posItem($tenant, 'Rice', 12_000, taxId: $tax->id);
    $basket = ['lines' => [['pos_item_id' => $item->id, 'quantity_thousandths' => 2_500, 'discount' => ['type' => 'percent', 'value' => 500]]], 'basket_discount' => ['type' => 'amount', 'value' => 100]];

    $quote = $this->actingAs($cashier)->postJson('/point-of-sale/sell/quote', $basket)->assertOk()->json('totals');
    $this->actingAs($cashier)->postJson('/point-of-sale/sell/complete', [
        'register_id' => $register->id, 'client_reference' => (string) Str::uuid(), ...$basket,
        'payments' => [['method' => 'cash', 'amount' => $quote['total'], 'tendered' => 50_000]], 'approval' => null,
    ])->assertCreated();

    $sale = PosSale::query()->sole();
    expect([$sale->subtotal, $sale->discount_total, $sale->tax_total, $sale->total])->toBe([$quote['subtotal'], $quote['discount_total'], $quote['tax_total'], $quote['total']])
        ->and($quote['total'])->toBe(28_400)->and($quote['cash_rounding'])->toBe(0);
});

test('search and scan find items for the till', function (): void {
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell']);
    app(PosSettings::class)->applyPreset($tenant->id, 'shop');
    $item = posItem($tenant, 'Key Soap', 1_200);
    PosBarcode::query()->create(['tenant_id' => $tenant->id, 'pos_item_id' => $item->id, 'code' => '6001234567890']);

    $this->actingAs($cashier)->getJson('/point-of-sale/sell/search?q=soap')->assertOk()->assertJsonPath('items.0.name', 'Key Soap')->assertJsonPath('items.0.price', 1_200);
    $this->actingAs($cashier)->getJson('/point-of-sale/sell/barcode/6001234567890')->assertOk()->assertJsonPath('item.id', $item->id);
    $this->actingAs($cashier)->getJson('/point-of-sale/sell/barcode/000')->assertNotFound()->assertJsonPath('message', 'No item has barcode 000.');
});

test('a held basket can be parked and taken back by the same register', function (): void {
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell', 'pos.shift.own']);
    $register = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC']);
    $other = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Back counter', 'receipt_prefix' => 'BC']);
    $payload = ['lines' => [['pos_item_id' => 1, 'quantity_thousandths' => 1_000, 'name' => 'Soap', 'price' => 1_200]]];

    $held = $this->actingAs($cashier)->postJson('/point-of-sale/sell/held', ['register_id' => $register->id, 'label' => 'Lady in blue', 'payload' => $payload])->assertCreated()->json('held.uuid');
    $this->actingAs($cashier)->getJson('/point-of-sale/sell/held?register_id='.$other->id)->assertOk()->assertJsonCount(0, 'held');
    $this->actingAs($cashier)->getJson('/point-of-sale/sell/held?register_id='.$register->id)->assertOk()->assertJsonPath('held.0.label', 'Lady in blue');
    $this->actingAs($cashier)->deleteJson('/point-of-sale/sell/held/'.$held.'?register_id='.$other->id)->assertNotFound();
    $this->actingAs($cashier)->deleteJson('/point-of-sale/sell/held/'.$held.'?register_id='.$register->id)->assertOk()->assertJsonPath('payload.lines.0.name', 'Soap');

    expect(PosHeldBasket::query()->count())->toBe(0);
});

test('a cashier without pos.sell cannot reach any sell endpoint', function (string $method, string $uri): void {
    [$viewer, $tenant] = posUser(['pos.view']);

    $this->actingAs($viewer)->json($method, $uri)->assertForbidden();
})->with([
    ['GET', '/point-of-sale/sell'],
    ['GET', '/point-of-sale/sell/search?q=a'],
    ['GET', '/point-of-sale/sell/barcode/1'],
    ['POST', '/point-of-sale/sell/quote'],
    ['POST', '/point-of-sale/sell/complete'],
    ['POST', '/point-of-sale/sell/momo'],
    ['GET', '/point-of-sale/sell/momo/x'],
    ['GET', '/point-of-sale/sell/held'],
    ['POST', '/point-of-sale/sell/held'],
    ['DELETE', '/point-of-sale/sell/held/x'],
]);
