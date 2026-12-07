<?php

declare(strict_types=1);

use App\Models\AlertRule;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Services\PosWatcher;
use App\Modules\PointOfSale\Services\ShiftService;
use App\Services\Alerts\AlertEvent;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__.'/PosTestHelpers.php';

/** @return array{0: User, 1: Tenant, 2: PosRegister} */
function alertsContext(): array
{
    [$user, $tenant] = posUser(['pos.view', 'pos.shift.own']);
    if (! Schema::hasTable('alert_rules')) {
        test()->markTestSkipped('Alert tables are not available in this environment.');
    }
    foreach ([AlertEvent::POS_SHIFT_DIFFERENCE, AlertEvent::POS_SHIFT_OPEN_LONG, AlertEvent::POS_MOMO_PENDING] as $event) {
        AlertRule::query()->create(['tenant_id' => $tenant->id, 'name' => $event, 'event' => $event, 'is_active' => true, 'channels' => ['database'], 'recipients' => []]);
    }

    return [$user, $tenant, PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC'])];
}

test('a shift closed 20.00 short raises one alert and a second run does not repeat it', function (): void {
    [$user, , $register] = alertsContext();
    $shift = app(ShiftService::class)->open($register, $user, 10_000);
    app(ShiftService::class)->close($shift, $user, 8_000, null);
    $watcher = app(PosWatcher::class);

    expect($watcher->run())->toBe(1)->and($watcher->run())->toBe(0)
        ->and($user->notifications()->count())->toBe(1)->and($shift->fresh()->difference_alerted_at)->not->toBeNull();
});

test('a small difference under the threshold raises nothing', function (): void {
    [$user, , $register] = alertsContext();
    $shift = app(ShiftService::class)->open($register, $user, 10_000);
    app(ShiftService::class)->close($shift, $user, 9_500, null);

    expect(app(PosWatcher::class)->run())->toBe(0);
});

test('a shift open for 17 hours raises an alert', function (): void {
    [$user, , $register] = alertsContext();
    app(ShiftService::class)->open($register, $user, 0);
    $watcher = app(PosWatcher::class);

    expect($watcher->run())->toBe(0);
    $this->travel(17)->hours();
    expect($watcher->run())->toBe(1)->and($watcher->run())->toBe(0);
});

test('a prompt pending for 11 minutes raises an alert', function (): void {
    [$user, $tenant, $register] = alertsContext();
    $shift = app(ShiftService::class)->open($register, $user, 0);
    $sale = PosSale::query()->create(['tenant_id' => $tenant->id, 'register_id' => $register->id, 'shift_id' => $shift->id, 'number' => 'FC00001', 'status' => PosSale::STATUS_PENDING_PAYMENT, 'cashier_id' => (string) $user->uuid, 'total' => 5_000, 'client_reference' => (string) Str::uuid()]);
    PosPayment::query()->create(['tenant_id' => $tenant->id, 'sale_id' => $sale->id, 'method' => 'momo_prompt', 'amount' => 5_000, 'status' => PosPayment::PENDING, 'gateway_reference' => 'pos_pending_1']);
    $watcher = app(PosWatcher::class);

    expect($watcher->run())->toBe(0);
    $this->travel(11)->minutes();
    expect($watcher->run())->toBe(1)->and($watcher->run())->toBe(0);
});

test('the three till alerts can be chosen under Alert Settings', function (): void {
    expect(AlertEvent::exists(AlertEvent::POS_SHIFT_DIFFERENCE))->toBeTrue()
        ->and(AlertEvent::exists(AlertEvent::POS_SHIFT_OPEN_LONG))->toBeTrue()
        ->and(AlertEvent::exists(AlertEvent::POS_MOMO_PENDING))->toBeTrue();
});
