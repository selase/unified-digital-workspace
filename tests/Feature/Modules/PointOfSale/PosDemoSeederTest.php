<?php

declare(strict_types=1);

use App\Models\Role;
use App\Modules\PointOfSale\Database\Seeders\PointOfSaleDemoSeeder;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Services\PosCatalog;
use App\Modules\PointOfSale\Services\SaleService;
use App\Modules\PointOfSale\Services\ShiftService;
use Illuminate\Support\Str;

require_once __DIR__.'/PosTestHelpers.php';

test('the demo seeder creates a usable till: a sale can be completed on it', function (): void {
    [$user, $tenant] = posUser(['pos.view', 'pos.sell', 'pos.shift.own']);

    (new PointOfSaleDemoSeeder)->run();
    (new PointOfSaleDemoSeeder)->run();

    expect(PosRegister::query()->where('tenant_id', $tenant->id)->count())->toBe(2)
        ->and(PosItem::query()->where('tenant_id', $tenant->id)->count())->toBe(12);

    $item = app(PosCatalog::class)->findByBarcode($tenant->id, '6001000000018');
    expect($item)->not->toBeNull();

    $register = PosRegister::query()->where('tenant_id', $tenant->id)->orderBy('id')->firstOrFail();
    app(ShiftService::class)->open($register, $user, 10_000);
    $sale = app(SaleService::class)->complete($register, $user, [
        'client_reference' => (string) Str::uuid(),
        'lines' => [['pos_item_id' => $item->id, 'quantity_thousandths' => 1_000, 'discount' => null]],
        'basket_discount' => null, 'contact_id' => null, 'approval' => null,
        'payments' => [['method' => 'cash', 'amount' => $item->shelf_price, 'tendered' => $item->shelf_price]],
    ]);

    expect($sale->status)->toBe(PosSale::STATUS_COMPLETED);
});

test('pos:grant-permissions gives admins all seven permissions and creates a Cashier role', function (): void {
    [, $tenant] = posUser([]);

    $this->artisan('pos:grant-permissions', ['tenant' => $tenant->slug])->assertSuccessful();

    setPermissionsTeamId($tenant->id);
    $admin = Role::query()->where('tenant_id', $tenant->id)->where('name', 'Org Admin')->firstOrFail();
    $cashier = Role::query()->where('tenant_id', $tenant->id)->where('name', 'Cashier')->firstOrFail();

    expect($admin->permissions->pluck('name')->intersect(config('modules.point-of-sale.permissions'))->count())->toBe(7)
        ->and($cashier->permissions->pluck('name')->sort()->values()->all())->toBe(['pos.sell', 'pos.shift.own', 'pos.view']);

    $this->artisan('pos:grant-permissions', ['tenant' => 'no-such-tenant'])->assertFailed();
});
