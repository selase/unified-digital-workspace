<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Models\PosShift;
use App\Modules\PointOfSale\Services\ShiftService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

require_once __DIR__.'/PosTestHelpers.php';

/** A finished sale on the shift paid in one method; negative amounts make it a refund. */
function shiftSale(PosShift $shift, string $method, int $amount, string $status = PosSale::STATUS_COMPLETED, ?int $refundOf = null): PosSale
{
    $sale = PosSale::query()->create([
        'tenant_id' => $shift->tenant_id, 'register_id' => $shift->register_id, 'shift_id' => $shift->id, 'number' => 'T'.Str::random(8),
        'status' => $status, 'cashier_id' => $shift->opened_by, 'total' => $amount, 'paid_total' => $amount, 'completed_at' => now(),
        'client_reference' => (string) Str::uuid(), 'refund_of_sale_id' => $refundOf,
    ]);
    PosPayment::query()->create(['tenant_id' => $shift->tenant_id, 'sale_id' => $sale->id, 'method' => $method, 'amount' => $amount]);

    return $sale;
}

function posRegister(string $tenantId, string $name = 'Front counter'): PosRegister
{
    return PosRegister::query()->create(['tenant_id' => $tenantId, 'name' => $name, 'receipt_prefix' => 'FC']);
}

test('a register can have only one open shift', function (): void {
    [$user, $tenant] = posUser(['pos.view', 'pos.shift.own']);
    $register = posRegister($tenant->id);
    $service = app(ShiftService::class);
    $service->open($register, $user, 20_000);

    expect(fn () => $service->open($register, $user, 10_000))->toThrow(DomainException::class, 'This till already has an open shift.')
        ->and(fn () => PosShift::query()->create(['tenant_id' => $tenant->id, 'register_id' => $register->id, 'opened_by' => $user->uuid, 'opened_at' => now(), 'status' => 'open']))->toThrow(QueryException::class);
});

test('expected cash adds float, cash sales and pay-ins and takes away refunds, pay-outs and drops', function (): void {
    [$user, $tenant] = posUser(['pos.view', 'pos.shift.own']);
    $service = app(ShiftService::class);
    $shift = $service->open(posRegister($tenant->id), $user, 20_000);
    $sale = shiftSale($shift, 'cash', 30_000);
    shiftSale($shift, 'card', 50_000);
    shiftSale($shift, 'cash', -5_000, refundOf: $sale->id);
    shiftSale($shift, 'cash', 9_000, PosSale::STATUS_VOIDED);
    $service->cashMovement($shift, $user, 'pay_in', 2_000, 'Change from bank');
    $service->cashMovement($shift, $user, 'pay_out', 1_500, 'Cleaner');
    $service->cashMovement($shift, $user, 'drop', 10_000, 'Safe');

    expect($service->expectedCash($shift))->toBe(20_000 + 30_000 - 5_000 + 2_000 - 1_500 - 10_000)
        ->and($service->summary($shift)['by_method'])->toBe(['cash' => 25_000, 'card' => 50_000])
        ->and($service->summary($shift)['sales_count'])->toBe(2)
        ->and($service->summary($shift)['refunds_total'])->toBe(-5_000);
});

test('closing records the difference', function (): void {
    [$user, $tenant] = posUser(['pos.view', 'pos.shift.own']);
    $service = app(ShiftService::class);
    $shift = $service->open(posRegister($tenant->id), $user, 20_000);
    shiftSale($shift, 'cash', 30_000);

    $closed = $service->close($shift, $user, 49_500, 'Short by five');

    expect($closed->status)->toBe(PosShift::STATUS_CLOSED)->and($closed->expected_cash)->toBe(50_000)
        ->and($closed->counted_cash)->toBe(49_500)->and($closed->difference)->toBe(-500)->and($closed->closed_by)->toBe((string) $user->uuid)
        ->and(fn () => $service->cashMovement($closed, $user, 'pay_in', 100, 'Late'))->toThrow(DomainException::class);
});

test("a cashier with pos.shift.own can close their own shift but not someone else's", function (): void {
    [$cashier, $tenant] = posUser(['pos.view', 'pos.shift.own']);
    $colleague = User::factory()->create();
    $register = posRegister($tenant->id);
    $other = app(ShiftService::class)->open(posRegister($tenant->id, 'Back counter'), $colleague, 0);

    $this->actingAs($cashier)->post('/point-of-sale/shifts', ['register_id' => $register->id, 'opening_float' => '200.00'])->assertRedirect();
    $mine = PosShift::openFor($register);
    expect($mine?->opening_float)->toBe(20_000);

    $this->actingAs($cashier)->post('/point-of-sale/shifts/'.$other->uuid.'/close', ['counted_cash' => '0'])->assertForbidden();
    $this->actingAs($cashier)->post('/point-of-sale/shifts/'.$mine->uuid.'/close', ['counted_cash' => '200.00'])->assertRedirect();

    expect($mine->fresh()->status)->toBe(PosShift::STATUS_CLOSED)->and($other->fresh()->status)->toBe(PosShift::STATUS_OPEN);
});

test('the shift page shows the totals and the close count, and the shifts list opens', function (): void {
    [$user, $tenant] = posUser(['pos.view', 'pos.shift.own']);
    $shift = app(ShiftService::class)->open(posRegister($tenant->id), $user, 20_000);
    shiftSale($shift, 'card', 5_000);

    $this->actingAs($user)->get('/point-of-sale/shifts/'.$shift->uuid)->assertOk()->assertSee('Close shift')->assertSee('Card');
    $this->actingAs($user)->get('/point-of-sale/shifts')->assertOk()->assertSee('View shift');
});
