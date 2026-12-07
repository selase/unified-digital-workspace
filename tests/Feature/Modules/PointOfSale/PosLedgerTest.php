<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Models\FinAccount;
use App\Modules\Finance\Models\FinJournal;
use App\Modules\Finance\Models\FinJournalLine;
use App\Modules\Finance\Models\FinTax;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosShift;
use App\Modules\PointOfSale\Services\PosLedger;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Modules\PointOfSale\Services\ReturnService;
use App\Modules\PointOfSale\Services\SaleService;
use App\Modules\PointOfSale\Services\ShiftService;
use Illuminate\Support\Str;

require_once __DIR__.'/PosTestHelpers.php';

/** @return array{0: User, 1: Tenant, 2: PosRegister, 3: PosShift, 4: User, 5: FinTax} */
function ledgerContext(int $float = 10_000): array
{
    [$cashier, $tenant] = posUser(['pos.view', 'pos.sell', 'pos.shift.own']);
    app(PosSettings::class)->applyPreset($tenant->id, 'shop');
    app(PosSettings::class)->for($tenant->id)->update(['refunds_need_approval' => false]);
    app(FinanceSettings::class)->for($tenant->id)->forceFill(['tax_enabled' => true])->save();
    $tax = FinTax::query()->create(['tenant_id' => $tenant->id, 'name' => 'VAT 20%', 'components' => [], 'rate_basis_points' => 2000, 'is_active' => true]);
    $register = PosRegister::query()->create(['tenant_id' => $tenant->id, 'name' => 'Front counter', 'receipt_prefix' => 'FC']);
    $shift = app(ShiftService::class)->open($register, $cashier, $float);
    $manager = User::factory()->create();
    $tenant->users()->attach($manager->id);
    $manager->givePermissionTo(['pos.view', 'pos.approve']);

    return [$cashier, $tenant, $register, $shift, $manager, $tax];
}

function ledgerSale(PosRegister $register, User $cashier, PosItem $item, string $method = 'cash'): App\Modules\PointOfSale\Models\PosSale
{
    return app(SaleService::class)->complete($register, $cashier, [
        'client_reference' => (string) Str::uuid(), 'lines' => [['pos_item_id' => $item->id, 'quantity_thousandths' => 1_000, 'discount' => null]],
        'basket_discount' => null, 'contact_id' => null, 'approval' => null,
        'payments' => [['method' => $method, 'amount' => $item->shelf_price, 'tendered' => $item->shelf_price, 'reference' => $method === 'cash' ? null : 'REF1']],
    ]);
}

/** @return array<string, array{debit: int, credit: int}> by account code */
function journalByCode(FinJournal $journal): array
{
    $rows = [];
    foreach (FinJournalLine::query()->where('journal_id', $journal->id)->get() as $line) {
        $code = FinAccount::query()->whereKey($line->account_id)->value('code');
        $rows[$code] = ['debit' => ($rows[$code]['debit'] ?? 0) + (int) $line->debit, 'credit' => ($rows[$code]['credit'] ?? 0) + (int) $line->credit];
    }
    ksort($rows);

    return $rows;
}

test('a shift with cash and mobile money sales posts a balanced journal to the right accounts', function (): void {
    [$cashier, $tenant, $register, $shift, $manager, $tax] = ledgerContext();
    ledgerSale($register, $cashier, posItem($tenant, 'Rice', 12_000, taxId: $tax->id));
    ledgerSale($register, $cashier, posItem($tenant, 'Oil', 6_000, taxId: $tax->id));
    $momo = ledgerSale($register, $cashier, posItem($tenant, 'Sugar', 3_000, taxId: $tax->id));
    $momo->payments()->update(['method' => 'momo_prompt', 'reference' => null, 'tendered' => null, 'gateway_reference' => 'pos_fixture']);
    $closed = app(ShiftService::class)->close($shift, $cashier, 27_800, null);

    $posted = app(ShiftService::class)->approve($closed, $manager);

    $journal = FinJournal::query()->findOrFail($posted->journal_id);
    expect($posted->status)->toBe(PosShift::STATUS_POSTED)->and($journal->source_type)->toBe('pos_shift')->and($journal->source_id)->toBe($shift->id)
        ->and($journal->memo)->toBe('Front counter shift close '.now()->format('j M Y'))
        ->and(journalByCode($journal))->toBe([
            '1010' => ['debit' => 3_000, 'credit' => 0],
            '1030' => ['debit' => 17_800, 'credit' => 0],
            '2100' => ['debit' => 0, 'credit' => 3_500],
            '4010' => ['debit' => 0, 'credit' => 17_500],
            '6450' => ['debit' => 200, 'credit' => 0],
        ]);
});

test('a refund in the shift nets off', function (): void {
    [$cashier, $tenant, $register, $shift, $manager, $tax] = ledgerContext(0);
    $sale = ledgerSale($register, $cashier, posItem($tenant, 'Rice', 12_000, taxId: $tax->id));
    ledgerSale($register, $cashier, posItem($tenant, 'Oil', 6_000, taxId: $tax->id));
    app(ReturnService::class)->refund($sale, $cashier, [['sale_line_id' => $sale->lines()->sole()->id, 'quantity_thousandths' => 1_000, 'restock' => true]], 'cash', null, null);
    $closed = app(ShiftService::class)->close($shift, $cashier, 6_000, null);

    $journal = FinJournal::query()->findOrFail(app(ShiftService::class)->approve($closed, $manager)->journal_id);

    expect(journalByCode($journal))->toBe([
        '1030' => ['debit' => 6_000, 'credit' => 0],
        '2100' => ['debit' => 0, 'credit' => 1_000],
        '4010' => ['debit' => 0, 'credit' => 5_000],
    ]);
});

test('drops go to the bank and pay-outs to their account, and an over count is credited', function (): void {
    [$cashier, $tenant, $register, $shift, $manager] = ledgerContext(10_000);
    ledgerSale($register, $cashier, posItem($tenant, 'Plain', 20_000));
    $service = app(ShiftService::class);
    $service->cashMovement($shift, $cashier, 'drop', 15_000, 'Bank run');
    $service->cashMovement($shift, $cashier, 'pay_out', 1_000, 'Cleaner');
    $closed = $service->close($shift, $cashier, 14_100, null);

    $journal = FinJournal::query()->findOrFail($service->approve($closed, $manager)->journal_id);

    expect(journalByCode($journal))->toBe([
        '1000' => ['debit' => 15_000, 'credit' => 0],
        '1030' => ['debit' => 20_100, 'credit' => 16_000],
        '4010' => ['debit' => 0, 'credit' => 20_000],
        '6450' => ['debit' => 1_000, 'credit' => 100],
    ]);
});

test('approving into a locked period is refused and nothing is posted', function (): void {
    [$cashier, $tenant, $register, $shift, $manager] = ledgerContext(0);
    ledgerSale($register, $cashier, posItem($tenant, 'Plain', 1_000));
    $closed = app(ShiftService::class)->close($shift, $cashier, 1_000, null);
    app(FinanceSettings::class)->for($tenant->id)->forceFill(['lock_date' => today()->toDateString()])->save();

    expect(fn () => app(ShiftService::class)->approve($closed, $manager))->toThrow(DomainException::class, 'locked')
        ->and($closed->fresh()->status)->toBe(PosShift::STATUS_CLOSED)
        ->and(FinJournal::query()->where('source_type', 'pos_shift')->count())->toBe(0);
});

test('a tenant whose chart of accounts was never set up gets it seeded, not an error', function (): void {
    [$cashier, $tenant, $register, $shift, $manager] = ledgerContext(0);
    ledgerSale($register, $cashier, posItem($tenant, 'Plain', 1_000));
    $closed = app(ShiftService::class)->close($shift, $cashier, 1_000, null);
    FinAccount::query()->where('tenant_id', $tenant->id)->delete();

    $posted = app(ShiftService::class)->approve($closed, $manager);

    expect($posted->journal_id)->not->toBeNull()->and(array_keys(app(PosLedger::class)->accounts($tenant->id)))
        ->toEqualCanonicalizing(['cash', 'card', 'momo_prompt', 'momo_manual', 'income_default', 'tax', 'over_short', 'bank']);
});

test('approving twice does not post twice', function (): void {
    [$cashier, $tenant, $register, $shift, $manager] = ledgerContext(0);
    ledgerSale($register, $cashier, posItem($tenant, 'Plain', 1_000));
    $closed = app(ShiftService::class)->close($shift, $cashier, 1_000, null);

    app(ShiftService::class)->approve($closed, $manager);
    app(ShiftService::class)->approve($closed->fresh(), $manager);

    expect(FinJournal::query()->where('source_type', 'pos_shift')->count())->toBe(1);
});

test('only pos.approve can approve', function (): void {
    [$cashier, $tenant, $register, $shift, $manager] = ledgerContext(0);
    $closed = app(ShiftService::class)->close($shift, $cashier, 0, null);

    expect(fn () => app(ShiftService::class)->approve($closed, $cashier))->toThrow(DomainException::class, 'approve');
    $this->actingAs($cashier)->post('/point-of-sale/shifts/'.$closed->uuid.'/approve')->assertForbidden();
    $this->actingAs($manager)->post('/point-of-sale/shifts/'.$closed->uuid.'/approve')->assertRedirect()->assertSessionHasNoErrors();

    expect($closed->fresh()->status)->toBe(PosShift::STATUS_POSTED);
});

test('an empty shift is approved without a journal', function (): void {
    [$cashier, , , $shift, $manager] = ledgerContext(5_000);
    $closed = app(ShiftService::class)->close($shift, $cashier, 5_000, null);

    $posted = app(ShiftService::class)->approve($closed, $manager);

    expect($posted->status)->toBe(PosShift::STATUS_POSTED)->and($posted->journal_id)->toBeNull();
});

test('the owner can point cash at another account, and a pay-out can name its expense account', function (): void {
    [$cashier, $tenant, $register, $shift, $manager] = ledgerContext(0);
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id);
    $owner->givePermissionTo(['pos.view', 'pos.manage']);
    $safe = FinAccount::query()->create(['tenant_id' => $tenant->id, 'code' => '1035', 'name' => 'Shop safe', 'type' => 'asset']);
    $cleaning = FinAccount::query()->create(['tenant_id' => $tenant->id, 'code' => '6195', 'name' => 'Cleaning', 'type' => 'expense']);
    $this->actingAs($owner)->put('/point-of-sale/settings', ['preset' => 'shop', 'features' => ['barcodes' => '1'], 'prices_include_tax' => '1', 'accounts' => ['cash' => $safe->id]])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($owner)->get('/point-of-sale/settings')->assertOk()->assertSee('Where shifts are posted in the books');

    ledgerSale($register, $cashier, posItem($tenant, 'Plain', 5_000));
    app(ShiftService::class)->cashMovement($shift, $cashier, 'pay_out', 500, 'Mop', $cleaning->id);
    $closed = app(ShiftService::class)->close($shift, $cashier, 4_500, null);
    $journal = FinJournal::query()->findOrFail(app(ShiftService::class)->approve($closed, $manager)->journal_id);

    expect(journalByCode($journal))->toBe([
        '1035' => ['debit' => 5_000, 'credit' => 500],
        '4010' => ['debit' => 0, 'credit' => 5_000],
        '6195' => ['debit' => 500, 'credit' => 0],
    ]);
});
