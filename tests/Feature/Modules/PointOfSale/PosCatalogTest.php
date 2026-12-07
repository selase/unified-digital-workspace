<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Modules\Finance\Models\FinItem;
use App\Modules\Finance\Models\FinTax;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\Finance\Services\StockService;
use App\Modules\PointOfSale\Models\PosBarcode;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Services\PosCatalog;
use App\Modules\PointOfSale\Services\PosSettings;
use Illuminate\Database\UniqueConstraintViolationException;

require_once __DIR__.'/PosTestHelpers.php';

function posVat(Tenant $tenant): FinTax
{
    app(FinanceSettings::class)->for($tenant->id)->forceFill(['tax_enabled' => true])->save();

    return FinTax::query()->create(['tenant_id' => $tenant->id, 'name' => 'VAT 20%', 'components' => [], 'rate_basis_points' => 2000, 'is_active' => true]);
}

test('adding a Finance item at GHS 100.00 before 20% tax gives a shelf price of GHS 120.00 when prices include tax', function (): void {
    [, $tenant] = createPosContext();
    $tax = posVat($tenant);
    $item = FinItem::query()->create(['tenant_id' => $tenant->id, 'name' => 'Rice 5kg', 'unit_price' => 10_000, 'tax_id' => $tax->id, 'is_active' => true]);

    $posItem = app(PosCatalog::class)->addItem($tenant->id, $item, []);

    expect($posItem->shelf_price)->toBe(12_000)
        ->and(app(PosCatalog::class)->addItem($tenant->id, FinItem::query()->create(['tenant_id' => $tenant->id, 'name' => 'Oil', 'unit_price' => 5_000, 'is_active' => true]), ['shelf_price' => 5_500])->shelf_price)->toBe(5_500);
});

test('a barcode is unique within a tenant but may repeat across tenants', function (): void {
    [, $tenant] = createPosContext();
    $soap = posItem($tenant, 'Soap', 1_200);
    $other = posItem($tenant, 'Sponge', 800);
    PosBarcode::query()->create(['tenant_id' => $tenant->id, 'pos_item_id' => $soap->id, 'code' => '6001234567890']);
    PosBarcode::query()->create(['tenant_id' => 'b6f1d2a4-0000-4000-8000-000000000001', 'pos_item_id' => $other->id, 'code' => '6001234567890']);

    expect(app(PosCatalog::class)->findByBarcode($tenant->id, '6001234567890')?->id)->toBe($soap->id)
        ->and(fn () => PosBarcode::query()->create(['tenant_id' => $tenant->id, 'pos_item_id' => $other->id, 'code' => '6001234567890']))->toThrow(UniqueConstraintViolationException::class);
});

test('search finds an item by name, SKU and barcode and hides invisible ones', function (): void {
    [, $tenant] = createPosContext();
    $soap = posItem($tenant, 'Key Soap', 1_200);
    $soap->finItem->update(['sku' => 'SOAP-01']);
    PosBarcode::query()->create(['tenant_id' => $tenant->id, 'pos_item_id' => $soap->id, 'code' => '6001234567890']);
    posItem($tenant, 'Hidden Soap', 900)->update(['is_visible' => false]);
    $catalog = app(PosCatalog::class);

    expect($catalog->search($tenant->id, 'soap')->pluck('id')->all())->toBe([$soap->id])
        ->and($catalog->search($tenant->id, 'SOAP-01')->pluck('id')->all())->toBe([$soap->id])
        ->and($catalog->search($tenant->id, '6001234567890')->pluck('id')->all())->toBe([$soap->id]);
});

test('a third active register is refused', function (): void {
    [$user, $tenant] = posUser(['pos.view', 'pos.manage']);
    PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Till 1', 'receipt_prefix' => 'T1']);
    $second = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Till 2', 'receipt_prefix' => 'T2', 'is_active' => false]);

    $this->actingAs($user)->post('/point-of-sale/registers', ['name' => 'Till 3', 'receipt_prefix' => 'T3'])->assertSessionHasNoErrors();
    $this->actingAs($user)->put('/point-of-sale/registers/'.$second->uuid, ['name' => 'Till 2', 'receipt_prefix' => 'T2', 'is_active' => '1'])
        ->assertSessionHasErrors(['is_active' => 'Your plan includes 2 registers.']);
    $this->actingAs($user)->post('/point-of-sale/registers', ['name' => 'Till 4', 'receipt_prefix' => 'T4'])
        ->assertSessionHasErrors(['name' => 'Your plan includes 2 registers.']);

    expect(PosRegister::query()->where('is_active', true)->count())->toBe(2);
});

test("items can be created from the till's item page, which also creates the Finance item", function (): void {
    [$user, $tenant] = posUser(['pos.view', 'pos.items.manage']);
    $tax = posVat($tenant);

    $this->actingAs($user)->post('/point-of-sale/items', [
        'name' => 'Rice 5kg', 'sku' => 'RICE-5', 'price' => '120.00', 'tax_id' => $tax->id, 'track_stock' => '1', 'opening_quantity' => '24', 'barcode' => '6009876543210',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $posItem = PosItem::query()->with('finItem')->sole();
    expect($posItem->shelf_price)->toBe(12_000)
        ->and($posItem->finItem->unit_price)->toBe(10_000)
        ->and($posItem->finItem->sku)->toBe('RICE-5')
        ->and($posItem->finItem->tax_id)->toBe($tax->id)
        ->and(app(StockService::class)->onHand($posItem->finItem))->toBe(24_000)
        ->and(app(PosCatalog::class)->findByBarcode($tenant->id, '6009876543210')?->id)->toBe($posItem->id);
});

test('the item form shows the barcode field only while barcodes are switched on', function (): void {
    [$user, $tenant] = posUser(['pos.view', 'pos.items.manage']);
    app(PosSettings::class)->applyPreset($tenant->id, 'shop');
    $item = posItem($tenant, 'Soap', 1_200);

    $this->actingAs($user)->get('/point-of-sale/items/'.$item->uuid.'/edit')->assertOk()->assertSee('name="barcode"', false);
    app(PosSettings::class)->setFeature($tenant->id, 'barcodes', false);
    $this->actingAs($user)->get('/point-of-sale/items/'.$item->uuid.'/edit')->assertOk()->assertDontSee('name="barcode"', false);
});

test('only pos.items.manage can add items', function (): void {
    [$user] = posUser(['pos.view']);

    $this->actingAs($user)->post('/point-of-sale/items', ['name' => 'Rice', 'price' => '10'])->assertForbidden();
});
