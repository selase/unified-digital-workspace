<?php

declare(strict_types=1);

use App\Modules\PointOfSale\Models\PosBarcode;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Modules\PointOfSale\Support\Presets;

require_once __DIR__.'/PosTestHelpers.php';

dataset('presets', [
    'shop' => ['shop', ['barcodes']],
    'supermarket' => ['supermarket', ['barcodes', 'weighed_items', 'quick_keys', 'batches_expiry', 'allow_negative_stock']],
    'pharmacy' => ['pharmacy', ['barcodes', 'batches_expiry', 'prescriptions']],
    'restaurant' => ['restaurant', ['quick_keys', 'tables_kitchen', 'modifiers', 'tips', 'allow_negative_stock']],
    'service counter' => ['service_counter', ['quick_keys', 'tips', 'services']],
]);

test('each preset switches on exactly the features in the design table', function (string $type, array $on): void {
    [, $tenant] = createPosContext();

    $settings = app(PosSettings::class)->applyPreset($tenant->id, $type);

    expect($settings->preset)->toBe($type)
        ->and(array_keys(array_filter($settings->features)))->toEqualCanonicalizing($on)
        ->and(array_keys($settings->features))->toEqualCanonicalizing(Presets::FEATURES);
})->with('presets');

test('the owner can switch a single feature off after choosing a preset', function (): void {
    [, $tenant] = createPosContext();
    $service = app(PosSettings::class);
    $service->applyPreset($tenant->id, 'supermarket');

    $service->setFeature($tenant->id, 'quick_keys', false);

    expect($service->enabled($tenant->id, 'quick_keys'))->toBeFalse()
        ->and($service->enabled($tenant->id, 'barcodes'))->toBeTrue();
});

test('switching a feature off keeps its data', function (): void {
    [, $tenant] = createPosContext();
    $service = app(PosSettings::class);
    $service->applyPreset($tenant->id, 'shop');
    $item = posItem($tenant, 'Soap', 1_200);
    PosBarcode::query()->create(['tenant_id' => $tenant->id, 'pos_item_id' => $item->id, 'code' => '6001234567890']);

    $service->setFeature($tenant->id, 'barcodes', false);

    expect(PosBarcode::query()->where('code', '6001234567890')->exists())->toBeTrue();
});

test('settings start with prices including tax and a 10% discount limit', function (): void {
    [, $tenant] = createPosContext();

    $settings = app(PosSettings::class)->for($tenant->id);

    expect($settings->preset)->toBe('shop')->and($settings->prices_include_tax)->toBeTrue()->and($settings->discount_limit_bp)->toBe(1000);
});

test('only pos.manage can change settings', function (): void {
    [$user] = posUser(['pos.view']);

    $this->actingAs($user)->put('/point-of-sale/settings', ['preset' => 'pharmacy'])->assertForbidden();
});

test('a manager saves a preset and individual switches from the settings page', function (): void {
    [$user, $tenant] = posUser(['pos.view', 'pos.manage']);

    $this->actingAs($user)->put('/point-of-sale/settings', [
        'preset' => 'pharmacy', 'features' => ['barcodes' => '1', 'prescriptions' => '1'], 'prices_include_tax' => '1',
        'cash_rounding' => 'ten_pesewas', 'discount_limit_percent' => '5', 'refunds_need_approval' => '1', 'receipt_footer' => 'Thank you',
    ])->assertRedirect();

    $settings = app(PosSettings::class)->for($tenant->id);
    expect($settings->preset)->toBe('pharmacy')->and($settings->features['prescriptions'])->toBeTrue()->and($settings->features['batches_expiry'])->toBeFalse()
        ->and($settings->cash_rounding)->toBe('ten_pesewas')->and($settings->discount_limit_bp)->toBe(500)->and($settings->receipt_footer)->toBe('Thank you');
});

test('the first visit with no settings shows the setup page, and setup creates settings and a register', function (): void {
    [$user, $tenant] = posUser(['pos.view', 'pos.manage']);

    $this->actingAs($user)->get('/point-of-sale')->assertSee('What kind of business');
    $this->actingAs($user)->post('/point-of-sale/setup', ['preset' => 'service_counter', 'register_name' => 'Front desk'])->assertRedirect();

    expect(app(PosSettings::class)->for($tenant->id)->preset)->toBe('service_counter')
        ->and(App\Modules\PointOfSale\Models\PosRegister::query()->where('tenant_id', $tenant->id)->value('name'))->toBe('Front desk');
});
