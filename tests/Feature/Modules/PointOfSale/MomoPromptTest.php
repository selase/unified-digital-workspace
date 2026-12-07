<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantPaymentGateway;
use App\Models\User;
use App\Modules\Finance\Events\GatewayChargeSucceeded;
use App\Modules\Finance\Models\FinStockMovement;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\Finance\Services\StockService;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Services\MomoPromptService;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Modules\PointOfSale\Services\SaleService;
use App\Modules\PointOfSale\Services\ShiftService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/PosTestHelpers.php';

/** @return array{0: User, 1: Tenant, 2: PosRegister, 3: PosItem} */
function momoContext(bool $paystack = true): array
{
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell', 'pos.shift.own']);
    app(PosSettings::class)->applyPreset($tenant->id, 'shop');
    app(FinanceSettings::class)->for($tenant->id)->update(['email' => 'shop@example.test']);
    if ($paystack) {
        TenantPaymentGateway::query()->create(['tenant_id' => $tenant->id, 'provider' => 'paystack', 'api_key_encrypted' => 'sk_test_pos', 'is_active' => true]);
    }
    $register = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC']);
    app(ShiftService::class)->open($register, $cashier, 0);

    return [$cashier, $tenant, $register, posItem($tenant, 'Rice 5kg', 12_000)];
}

function momoPayload(PosItem $item): array
{
    return ['client_reference' => (string) Str::uuid(), 'lines' => [['pos_item_id' => $item->id, 'quantity_thousandths' => 1_000, 'discount' => null]], 'basket_discount' => null, 'contact_id' => null, 'approval' => null];
}

/** Paystack answers: the prompt is sent, and verification reports the given status for any reference. */
function fakePaystack(string $verifyStatus = 'success', int $amount = 12_000, ?string $saleUuid = null): void
{
    Http::fake([
        'api.paystack.co/charge' => fn (Request $request) => Http::response(['status' => true, 'data' => ['status' => 'pay_offline', 'reference' => $request['reference'], 'display_text' => 'Approve the payment on your phone']]),
        'api.paystack.co/transaction/verify/*' => fn (Request $request) => Http::response(['status' => true, 'data' => [
            'status' => $verifyStatus, 'amount' => $amount, 'currency' => 'GHS', 'reference' => basename($request->url()),
            'metadata' => ['type' => 'pos_sale', 'pos_sale_uuid' => $saleUuid ?? PosSale::query()->latest('id')->value('uuid')],
        ]]),
    ]);
}

test('starting a prompt sends the phone and network to Paystack and leaves the sale pending with no stock moved', function (): void {
    [$cashier, $tenant, $register, $item] = momoContext();
    fakePaystack();

    $sale = app(MomoPromptService::class)->start($register, $cashier, momoPayload($item), '024 412 3456', 'mtn');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.paystack.co/charge'
        && $request['mobile_money'] === ['phone' => '0244123456', 'provider' => 'mtn'] && $request['amount'] === 12_000
        && $request['email'] === 'shop@example.test' && $request['metadata']['type'] === 'pos_sale' && $request['metadata']['pos_sale_uuid'] === $sale->uuid);
    $payment = $sale->payments()->sole();
    expect($sale->status)->toBe(PosSale::STATUS_PENDING_PAYMENT)->and($payment->status)->toBe(PosPayment::PENDING)
        ->and($payment->method)->toBe('momo_prompt')->and($payment->provider)->toBe('mtn')
        ->and(app(StockService::class)->onHand($item->finItem))->toBe(10_000);
});

test('a successful webhook completes the sale and takes stock out', function (): void {
    [$cashier, $tenant, $register, $item] = momoContext();
    fakePaystack();
    $sale = app(MomoPromptService::class)->start($register, $cashier, momoPayload($item), '0244123456', 'mtn');

    event(new GatewayChargeSucceeded($tenant->id, $sale->payments()->sole()->gateway_reference));

    expect($sale->fresh()->status)->toBe(PosSale::STATUS_COMPLETED)->and($sale->payments()->sole()->status)->toBe(PosPayment::PAID)
        ->and(app(StockService::class)->onHand($item->finItem))->toBe(9_000);
});

test("the webhook and the screen's status check both confirming: one paid payment, one stock movement", function (): void {
    [$cashier, $tenant, $register, $item] = momoContext();
    fakePaystack();
    $service = app(MomoPromptService::class);
    $sale = $service->start($register, $cashier, momoPayload($item), '0244123456', 'vod');
    $reference = $sale->payments()->sole()->gateway_reference;

    event(new GatewayChargeSucceeded($tenant->id, $reference));
    $service->refresh($sale->fresh());
    $service->confirm($tenant->id, $reference);

    expect(PosPayment::query()->where('status', PosPayment::PAID)->count())->toBe(1)
        ->and(FinStockMovement::query()->where('source_type', 'pos_sale')->count())->toBe(1);
});

test('a confirmation for a different amount is not accepted', function (): void {
    [$cashier, $tenant, $register, $item] = momoContext();
    fakePaystack(amount: 100);
    $sale = app(MomoPromptService::class)->start($register, $cashier, momoPayload($item), '0244123456', 'mtn');

    app(MomoPromptService::class)->confirm($tenant->id, $sale->payments()->sole()->gateway_reference);

    expect($sale->fresh()->status)->toBe(PosSale::STATUS_PENDING_PAYMENT);
});

test('a failed charge marks the payment failed and the sale can then be paid in cash', function (): void {
    [$cashier, $tenant, $register, $item] = momoContext();
    fakePaystack('failed');
    $service = app(MomoPromptService::class);
    $sale = $service->start($register, $cashier, momoPayload($item), '0244123456', 'atl');

    $sale = $service->refresh($sale);
    expect($sale->payments()->sole()->status)->toBe(PosPayment::FAILED)->and($sale->status)->toBe(PosSale::STATUS_PENDING_PAYMENT);

    $paid = app(SaleService::class)->payPending($sale, $cashier, [['method' => 'cash', 'amount' => 12_000, 'tendered' => 20_000]]);
    expect($paid->status)->toBe(PosSale::STATUS_COMPLETED)->and($paid->change_given)->toBe(8_000)
        ->and(app(StockService::class)->onHand($item->finItem))->toBe(9_000);
});

test('a tenant without Paystack set up is told to connect it', function (): void {
    [$cashier, $tenant, $register, $item] = momoContext(paystack: false);
    Http::fake();

    expect(fn () => app(MomoPromptService::class)->start($register, $cashier, momoPayload($item), '0244123456', 'mtn'))
        ->toThrow(DomainException::class, 'Mobile money prompts need your Paystack account connected in Finance settings.')
        ->and(PosSale::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('the till starts a prompt and checks its status over HTTP', function (): void {
    [$cashier, $tenant, $register, $item] = momoContext();
    fakePaystack();

    $response = $this->actingAs($cashier)->postJson('/point-of-sale/sales/momo', ['register_id' => $register->id, ...momoPayload($item), 'phone' => '0244123456', 'provider' => 'mtn'])
        ->assertCreated()->assertJsonPath('sale.status', PosSale::STATUS_PENDING_PAYMENT)->assertJsonPath('display_text', 'Approve the payment on your phone');

    $this->actingAs($cashier)->getJson('/point-of-sale/sales/'.$response->json('sale.uuid').'/status')->assertOk()->assertJsonPath('sale.status', PosSale::STATUS_COMPLETED);
});

test("Paystack's signed webhook to the organisation's Finance endpoint completes the sale", function (): void {
    [$cashier, $tenant, $register, $item] = momoContext();
    fakePaystack();
    $sale = app(MomoPromptService::class)->start($register, $cashier, momoPayload($item), '0244123456', 'mtn');
    $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $sale->payments()->sole()->gateway_reference]]);

    $this->call('POST', route('finance.webhooks.paystack', ['tenant' => $tenant->id]), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_pos')], $body)->assertOk();

    expect($sale->fresh()->status)->toBe(PosSale::STATUS_COMPLETED);
});
