<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Models\FinTax;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\PointOfSale\Mail\ReceiptMail;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Modules\PointOfSale\Services\ReceiptSender;
use App\Modules\PointOfSale\Services\SaleService;
use App\Modules\PointOfSale\Services\ShiftService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

require_once __DIR__.'/PosTestHelpers.php';

/** @return array{0: User, 1: Tenant, 2: PosSale} a completed sale of two items with 20% tax, paid partly by card and partly in cash */
function receiptSale(): array
{
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell', 'pos.shift.own']);
    $cashier->update(['first_name' => 'Ama', 'last_name' => 'Mensah']);
    app(PosSettings::class)->applyPreset($tenant->id, 'shop');
    app(PosSettings::class)->for($tenant->id)->update(['receipt_header' => 'Open daily 8am to 8pm', 'receipt_footer' => 'Thank you for shopping with us']);
    app(FinanceSettings::class)->for($tenant->id)->forceFill(['tax_enabled' => true, 'legal_name' => 'Kofi Stores Ltd', 'tax_number' => 'C0012345678', 'address' => '12 Ring Road, Accra', 'phone' => '0302 123 456'])->save();
    $tax = FinTax::query()->create(['tenant_id' => $tenant->id, 'name' => 'VAT 20%', 'components' => [], 'rate_basis_points' => 2000, 'is_active' => true]);
    $register = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC']);
    app(ShiftService::class)->open($register, $cashier, 0);
    $rice = posItem($tenant, 'Rice 5kg', 12_000, taxId: $tax->id);
    $oil = posItem($tenant, 'Cooking oil', 6_000, taxId: $tax->id);

    $sale = app(SaleService::class)->complete($register, $cashier, [
        'client_reference' => (string) Str::uuid(), 'basket_discount' => null, 'contact_id' => null, 'approval' => null,
        'lines' => [['pos_item_id' => $rice->id, 'quantity_thousandths' => 2_000, 'discount' => null], ['pos_item_id' => $oil->id, 'quantity_thousandths' => 1_000, 'discount' => null]],
        'payments' => [['method' => 'card', 'amount' => 10_000, 'reference' => 'AUTH-987654'], ['method' => 'cash', 'amount' => 20_000, 'tendered' => 25_000]],
    ]);

    return [$cashier, $tenant, $sale];
}

test('the printed receipt shows the business tax number, every line, tax and change', function (): void {
    [$cashier, , $sale] = receiptSale();

    $this->actingAs($cashier)->get('/point-of-sale/receipts/'.$sale->uuid.'/print')->assertOk()
        ->assertSee('Kofi Stores Ltd')->assertSee('C0012345678')->assertSee('12 Ring Road, Accra')->assertSee('Open daily 8am to 8pm')
        ->assertSee($sale->number)->assertSee('Front counter')->assertSee('Ama')->assertDontSee('Mensah')
        ->assertSee('Rice 5kg')->assertSee('Cooking oil')->assertSee('VAT 20%')->assertSee('50.00')
        ->assertSee('****7654')->assertDontSee('AUTH-987654')->assertSee('Change')->assertSee('Thank you for shopping with us')
        ->assertSee('window.print()', false);
});

test('a refund receipt says Refund and shows the original number', function (): void {
    [$cashier, $tenant, $sale] = receiptSale();
    app(PosSettings::class)->for($tenant->id)->update(['refunds_need_approval' => false]);
    $refund = app(App\Modules\PointOfSale\Services\ReturnService::class)->refund($sale, $cashier, [['sale_line_id' => $sale->lines()->first()->id, 'quantity_thousandths' => 1_000, 'restock' => true]], 'cash', null, null);

    $this->actingAs($cashier)->get('/point-of-sale/receipts/'.$refund->uuid.'/print')->assertOk()->assertSee('Refund')->assertSee($sale->number);
});

test('the signed link opens the receipt without logging in and an altered link is refused', function (): void {
    [, , $sale] = receiptSale();
    $url = app(ReceiptSender::class)->url($sale);
    Auth::logout();

    $this->get($url)->assertOk()->assertSee($sale->number)->assertSee('Kofi Stores Ltd');
    $this->get(str_replace($sale->uuid, (string) Str::uuid(), $url))->assertForbidden();
    $this->get(preg_replace('/expires=\d+/', 'expires='.(time() + 999_999_999), $url))->assertForbidden();
});

test('emailing a receipt queues one mail to that address', function (): void {
    [$cashier, , $sale] = receiptSale();
    Mail::fake();

    $this->actingAs($cashier)->post('/point-of-sale/receipts/'.$sale->uuid.'/email', ['email' => 'customer@example.test'])->assertRedirect()->assertSessionHasNoErrors();

    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('customer@example.test') && $mail->receipt['number'] === $sale->number);
    Mail::assertQueuedCount(1);
});

test("an SMS receipt goes through the tenant's SMS provider with the link", function (): void {
    [$cashier, , $sale] = receiptSale();
    config(['services.sms.default' => 'mnotify', 'services.mnotify.key' => 'test-key', 'services.mnotify.sender_id' => 'KOFISTORES']);
    Http::fake();

    $this->actingAs($cashier)->post('/point-of-sale/receipts/'.$sale->uuid.'/sms', ['phone' => '0244123456'])->assertRedirect()->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request): bool => str_contains((string) $request['msg'], 'Kofi Stores Ltd: receipt '.$sale->number)
        && str_contains((string) $request['msg'], 'receipts/'.$sale->uuid) && str_contains(json_encode($request->data()), '0244123456'));
});

test('58 mm paper and auto-print are saved from settings and used by the till', function (): void {
    [$cashier, $tenant, $sale] = receiptSale();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id);
    $owner->givePermissionTo(['pos.view', 'pos.manage']);

    $this->actingAs($owner)->put('/point-of-sale/settings', ['preset' => 'shop', 'prices_include_tax' => '1', 'receipt_width' => '58', 'auto_print' => '1'])->assertRedirect()->assertSessionHasNoErrors();

    $this->actingAs($cashier)->get('/point-of-sale/receipts/'.$sale->uuid.'/print')->assertOk()->assertSee('48mm');
    $this->actingAs($cashier)->get('/point-of-sale/sell')->assertOk()->assertSee('autoPrint', false);
    $this->actingAs($cashier)->get('/point-of-sale/sales/'.$sale->uuid)->assertOk()->assertSee('Print receipt');
});
