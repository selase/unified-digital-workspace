<?php

declare(strict_types=1);

use App\Services\ModuleManager;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/PosTestHelpers.php';

test('the module enables for a tenant with Finance and creates its tables', function (): void {
    [, $tenant] = createPosContext();

    expect(app(ModuleManager::class)->isEnabledForTenant('point-of-sale', $tenant))->toBeTrue()
        ->and(Schema::connection('tenant')->hasTable('pos_sales'))->toBeTrue()
        ->and(Schema::connection('tenant')->hasTable('pos_staff_pins'))->toBeTrue();
});

test('the package costs GHS 350 or USD 30 and needs Finance', function (): void {
    $package = config('usage-pricing.hybrid.packages.point_of_sale');

    expect($package['GHS'])->toBe(350.00)->and($package['USD'])->toBe(30.00)
        ->and($package['requires'])->toBe(['finance'])->and($package['modules'])->toBe(['point-of-sale']);
});

test('a user without pos.view cannot open the module', function (): void {
    [$user] = posUser([]);

    $this->actingAs($user)->get('/point-of-sale')->assertForbidden();
});

test('a user with pos.view and pos.sell reaches the module', function (): void {
    [$user] = posUser(['pos.view', 'pos.sell']);

    $this->actingAs($user)->get('/point-of-sale')->assertSuccessful();
});
