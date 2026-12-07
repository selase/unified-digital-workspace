<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Models\PosShift;
use App\Modules\PointOfSale\Services\PosReports;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Modules\PointOfSale\Services\ReturnService;
use App\Modules\PointOfSale\Services\SaleService;
use App\Modules\PointOfSale\Services\ShiftService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

require_once __DIR__.'/PosTestHelpers.php';

/** @return array{0: User, 1: Tenant, 2: PosRegister} */
function reportsContext(): array
{
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell', 'pos.shift.own', 'pos.reports']);
    app(PosSettings::class)->applyPreset($tenant->id, 'shop');
    app(PosSettings::class)->for($tenant->id)->update(['refunds_need_approval' => false]);
    $register = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC']);
    app(ShiftService::class)->open($register, $cashier, 0);

    return [$cashier, $tenant, $register];
}

function reportSale(PosRegister $register, User $cashier, PosItem $item, string $method = 'cash', int $quantity = 1_000): PosSale
{
    $total = (int) round($item->shelf_price * $quantity / 1000);

    return app(SaleService::class)->complete($register, $cashier, [
        'client_reference' => (string) Str::uuid(), 'basket_discount' => null, 'contact_id' => null, 'approval' => null,
        'lines' => [['pos_item_id' => $item->id, 'quantity_thousandths' => $quantity, 'discount' => null]],
        'payments' => [['method' => $method, 'amount' => $total, 'tendered' => $total, 'reference' => $method === 'cash' ? null : 'REF']],
    ]);
}

test('sales by payment method add up to the shift totals and refunds reduce them', function (): void {
    [$cashier, $tenant, $register] = reportsContext();
    $soap = posItem($tenant, 'Soap', 1_000);
    $sale = reportSale($register, $cashier, $soap, 'cash', 3_000);
    reportSale($register, $cashier, $soap, 'card');
    app(ReturnService::class)->refund($sale, $cashier, [['sale_line_id' => $sale->lines()->sole()->id, 'quantity_thousandths' => 1_000, 'restock' => true]], 'cash', null, null);

    $rows = app(PosReports::class)->sales($tenant->id, today(), today(), 'payment_method')->keyBy('label');

    expect($rows['Cash']['total'])->toBe(2_000)->and($rows['Card']['total'])->toBe(1_000)
        ->and($rows->sum('total'))->toBe(array_sum(app(ShiftService::class)->summary(PosShift::openFor($register))['by_method']));

    $byItem = app(PosReports::class)->sales($tenant->id, today(), today(), 'item');
    expect($byItem->sole()['quantity'])->toBe(3_000)->and($byItem->sole()['total'])->toBe(3_000);
});

test("sales by day use the tenant's timezone", function (): void {
    [$cashier, $tenant, $register] = reportsContext();
    $tenant->update(['meta' => [...(array) $tenant->meta, 'timezone' => 'Africa/Lagos']]);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 23:30:00', 'UTC'));
    reportSale($register, $cashier, posItem($tenant, 'Soap', 1_000));

    $rows = app(PosReports::class)->sales($tenant->id, CarbonImmutable::parse('2026-12-07'), CarbonImmutable::parse('2026-12-08'), 'day');

    expect($rows->pluck('label')->all())->toBe(['2026-12-08']);
});

test('slow sellers are stocked items with no sales in the period', function (): void {
    [$cashier, $tenant, $register] = reportsContext();
    reportSale($register, $cashier, posItem($tenant, 'Soap', 1_000));
    posItem($tenant, 'Dusty vase', 9_000);
    posItem($tenant, 'Service fee', 500, track: false);

    expect(app(PosReports::class)->slowSellers($tenant->id)->pluck('name')->all())->toBe(['Dusty vase']);
});

test('the reports page needs pos.reports and exports CSV', function (): void {
    [$cashier, $tenant, $register] = reportsContext();
    reportSale($register, $cashier, posItem($tenant, 'Soap', 1_000));
    [$viewer] = [User::factory()->create()];
    $tenant->users()->attach($viewer->id);
    $viewer->givePermissionTo('pos.view');

    $this->actingAs($viewer)->get('/point-of-sale/reports')->assertForbidden();
    $this->actingAs($cashier)->get('/point-of-sale/reports?group=item')->assertOk()->assertSee('Soap')->assertSee('Slow sellers');
    $csv = $this->actingAs($cashier)->get('/point-of-sale/reports?group=item&format=csv')->assertOk();
    expect($csv->headers->get('Content-Type'))->toContain('text/csv')->and($csv->streamedContent())->toContain('Soap');
});
