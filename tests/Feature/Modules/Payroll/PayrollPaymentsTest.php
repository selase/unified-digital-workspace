<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantFeature;
use App\Models\User;
use App\Modules\Finance\Models\FinAccount;
use App\Modules\Finance\Models\FinJournal;
use App\Modules\Finance\Services\ChartOfAccounts;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Models\PayrollSettings;
use App\Modules\Payroll\Services\PayrollRunService;
use App\Services\ModuleManager;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

require_once __DIR__.'/PayrollTestHelpers.php';

/** @return array{0: User, 1: Tenant} */
function payrollFinanceUser(): array
{
    [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage', 'payroll.run', 'payroll.approve']);
    foreach (config('modules.finance.permissions') as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web'], ['category' => 'finance', 'uuid' => (string) Illuminate\Support\Str::uuid()]);
    }
    app(TenantDatabaseManager::class)->configure($tenant);
    TenantFeature::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'module-finance', 'enabled' => true, 'meta' => ['source' => 'complimentary']]);
    app(ModuleManager::class)->enableForTenant('finance', $tenant);
    Artisan::call('migrate', ['--database' => 'tenant', '--path' => app_path('Modules/Finance/Database/Migrations'), '--realpath' => true, '--force' => true]);
    app(ChartOfAccounts::class)->ensureSeeded($tenant->id);

    return [$user, $tenant];
}

/** @return array<string, int> */
function mapPayrollAccounts(Tenant $tenant): array
{
    $liability = FinAccount::query()->where('tenant_id', $tenant->id)->where('type', 'liability')->orderBy('code')->pluck('id');
    $ids = [
        'expense_account_id' => FinAccount::query()->where('tenant_id', $tenant->id)->where('type', 'expense')->where('name', 'Salaries and wages')->value('id'),
        'net_pay_account_id' => $liability[0], 'deductions_account_id' => $liability[1],
        'employer_expense_account_id' => FinAccount::query()->where('tenant_id', $tenant->id)->where('type', 'expense')->where('name', 'Professional fees')->value('id'),
        'employer_payable_account_id' => $liability[2],
        'bank_account_id' => FinAccount::query()->where('tenant_id', $tenant->id)->where('system_key', ChartOfAccounts::BANK)->value('id'),
    ];
    PayrollSettings::query()->create(['tenant_id' => $tenant->id, ...$ids]);

    return $ids;
}

describe('Payment details and files', function (): void {
    test('the account number is stored encrypted, shown masked and kept when left blank', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage']);
        $group = payGroup($tenant);
        $employee = Employee::factory()->forTenant($tenant->id)->create(['is_active' => true]);
        $form = ['employee_id' => $employee->id, 'pay_group_id' => $group->id, 'payment_method' => 'bank', 'bank_name' => 'GCB', 'account_name' => 'Ama Mensah', 'is_payable' => 1];

        $this->actingAs($user)->post(route('payroll.setup.profiles.save'), $form + ['account_number' => '1234567890'])->assertSessionHas('success');
        $profile = PayProfile::query()->firstOrFail();
        expect($profile->account_number)->toBe('1234567890')
            ->and(DB::table('payroll_profiles')->value('account_number'))->not->toContain('1234567890')
            ->and($profile->maskedAccount())->toBe('••••••7890');

        $this->actingAs($user)->post(route('payroll.setup.profiles.save'), [...$form, 'bank_name' => 'Fidelity'])->assertSessionHas('success');
        expect($profile->refresh()->account_number)->toBe('1234567890')->and($profile->bank_name)->toBe('Fidelity');
        $this->actingAs($user)->get(route('payroll.setup.index'))->assertSee('7890')->assertDontSee('1234567890');
        $this->actingAs($user)->post(route('payroll.setup.profiles.save'), $form + ['account_number' => '12;DROP'])->assertSessionHasErrors('account_number');
    });

    test('the payment file lists staff owed money by transfer and reports who is missing details', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.run', 'payroll.approve']);
        $group = payGroup($tenant);
        $bank = paidEmployee($tenant, $group, 800_000);
        PayProfile::query()->where('employee_id', $bank->id)->firstOrFail()->update(['payment_method' => 'bank', 'bank_name' => 'GCB', 'account_name' => 'Ama Mensah', 'account_number' => '1234567890']);
        $momo = paidEmployee($tenant, $group, 500_050);
        PayProfile::query()->where('employee_id', $momo->id)->firstOrFail()->update(['payment_method' => 'momo', 'bank_name' => 'MTN', 'account_number' => '0244000000']);
        $cash = paidEmployee($tenant, $group, 300_000);
        PayProfile::query()->where('employee_id', $cash->id)->firstOrFail()->update(['payment_method' => 'cash']);
        $none = paidEmployee($tenant, $group, 200_000);
        $none->update(['first_name' => '=HYPERLINK("evil")', 'last_name' => 'Person']);

        $run = app(PayrollRunService::class)->calculate(novemberRun($group));
        $this->actingAs($user)->get(route('payroll.runs.export.payments', $run->uuid))->assertStatus(409);
        app(PayrollRunService::class)->approve($run);

        $response = $this->actingAs($user)->get(route('payroll.runs.export.payments', $run->uuid))->assertOk();
        $csv = $response->getContent();
        expect($response->headers->get('Content-Type'))->toContain('text/csv')
            ->and($csv)->toContain('1234567890')->and($csv)->toContain('8000.00')->and($csv)->toContain('5000.50')->and($csv)->toContain('Mobile money')
            ->and($csv)->not->toContain('3000.00')->and($csv)->not->toContain('HYPERLINK');

        $this->actingAs($user)->get(route('payroll.runs.show', $run->uuid))->assertSee('Payment details are missing for 1 employee');
    });

    test('spreadsheet formulas in names are neutralised in the register', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.run']);
        $group = payGroup($tenant);
        $employee = paidEmployee($tenant, $group, 100_000);
        $employee->update(['first_name' => '=SUM(1)', 'last_name' => 'X']);
        $run = app(PayrollRunService::class)->calculate(novemberRun($group));

        $csv = $this->actingAs($user)->get(route('payroll.runs.export.register', $run->uuid))->assertOk()->getContent();
        expect($csv)->toContain("'=SUM(1) X")->and($csv)->toContain('1000.00');
    });

    test('exports follow permissions and organisation boundaries', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view']);
        $group = payGroup($tenant);
        paidEmployee($tenant, $group);
        $service = app(PayrollRunService::class);
        $run = $service->approve($service->calculate(novemberRun($group)));

        $this->actingAs($user)->get(route('payroll.runs.export.register', $run->uuid))->assertOk();
        $this->actingAs($user)->get(route('payroll.runs.export.payments', $run->uuid))->assertForbidden();

        $foreignGroup = payGroup(Tenant::factory()->create(), 'Theirs');
        $foreign = PayrollRun::query()->create(['tenant_id' => $foreignGroup->tenant_id, 'pay_group_id' => $foreignGroup->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'pay_date' => '2026-11-30', 'currency' => 'GHS', 'rule_pack' => 'manual']);
        $this->actingAs($user)->get(route('payroll.runs.export.register', $foreign->uuid))->assertNotFound();
    });
});

describe('Ledger posting', function (): void {
    test('without Finance a locked run simply stays unposted', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        paidEmployee($tenant, $group);
        $service = app(PayrollRunService::class);

        $run = $service->lock($service->approve($service->calculate(novemberRun($group))));

        expect($run->status)->toBe('locked')->and($run->journal_id)->toBeNull();
    });

    test('locking posts the pay and paying posts the payment, each balanced and only once', function (): void {
        [, $tenant] = payrollFinanceUser();
        $ids = mapPayrollAccounts($tenant);
        $group = payGroup($tenant);
        paidEmployee($tenant, $group, 1_000_000);
        payItem($tenant, 'PEN', 'deduction', 'percent', 550);
        payItem($tenant, 'PENR', 'employer_contribution', 'percent', 1300);
        $service = app(PayrollRunService::class);

        $run = $service->lock($service->approve($service->calculate(novemberRun($group))));
        $journal = FinJournal::query()->with('lines')->findOrFail($run->journal_id);
        $byAccount = $journal->lines->groupBy('account_id');

        expect($run->journal_id)->not->toBeNull()
            ->and((int) $journal->lines->sum('debit'))->toBe((int) $journal->lines->sum('credit'))
            ->and((int) $byAccount[$ids['expense_account_id']]->sum('debit'))->toBe(1_000_000)
            ->and((int) $byAccount[$ids['net_pay_account_id']]->sum('credit'))->toBe(945_000)
            ->and((int) $byAccount[$ids['deductions_account_id']]->sum('credit'))->toBe(55_000)
            ->and((int) $byAccount[$ids['employer_expense_account_id']]->sum('debit'))->toBe(130_000)
            ->and((int) $byAccount[$ids['employer_payable_account_id']]->sum('credit'))->toBe(130_000);

        $run = $service->markPaid($run);
        $payment = FinJournal::query()->with('lines')->findOrFail($run->payment_journal_id);
        expect((int) $payment->lines->where('account_id', $ids['net_pay_account_id'])->sum('debit'))->toBe(945_000)
            ->and((int) $payment->lines->where('account_id', $ids['bank_account_id'])->sum('credit'))->toBe(945_000)
            ->and(FinJournal::query()->where('source_type', 'payroll_run')->count())->toBe(2);
    });

    test('a locked run can be posted by hand once accounts are chosen, and never twice', function (): void {
        [$user, $tenant] = payrollFinanceUser();
        $group = payGroup($tenant);
        paidEmployee($tenant, $group, 500_000);
        $service = app(PayrollRunService::class);
        $run = $service->lock($service->approve($service->calculate(novemberRun($group))));
        expect($run->journal_id)->toBeNull();

        $this->actingAs($user)->post(route('payroll.runs.ledger', $run->uuid))->assertSessionHas('error');
        mapPayrollAccounts($tenant);
        $this->actingAs($user)->post(route('payroll.runs.ledger', $run->uuid))->assertSessionHas('success');
        expect($run->refresh()->journal_id)->not->toBeNull();
        $this->actingAs($user)->post(route('payroll.runs.ledger', $run->uuid))->assertSessionHas('error');
        expect(FinJournal::query()->where('source_type', 'payroll_run')->count())->toBe(1);
    });

    test('an adjustment run that recovers pay posts with the sides reversed', function (): void {
        [, $tenant] = payrollFinanceUser();
        $ids = mapPayrollAccounts($tenant);
        $group = payGroup($tenant);
        $employee = paidEmployee($tenant, $group, 500_000);
        $service = app(PayrollRunService::class);
        $original = $service->lock($service->approve($service->calculate(novemberRun($group))));
        $fix = $service->createAdjustmentRun($original->refresh(), Carbon\Carbon::parse('2026-12-05'));
        $service->addAdjustment($fix, $employee->id, 'Overpayment recovery', 'deduction', 50_000, false);

        $fix = $service->lock($service->approve($service->calculate($fix)));
        $lines = FinJournal::query()->with('lines')->findOrFail($fix->journal_id)->lines;

        expect((int) $lines->where('account_id', $ids['net_pay_account_id'])->sum('debit'))->toBe(50_000)
            ->and((int) $lines->where('account_id', $ids['deductions_account_id'])->sum('credit'))->toBe(50_000)
            ->and((int) $lines->sum('debit'))->toBe((int) $lines->sum('credit'));
    });

    test('ledger accounts are saved only with the right account types', function (): void {
        [$user, $tenant] = payrollFinanceUser();
        $expense = FinAccount::query()->where('tenant_id', $tenant->id)->where('type', 'expense')->value('id');
        $liability = FinAccount::query()->where('tenant_id', $tenant->id)->where('type', 'liability')->value('id');
        $asset = FinAccount::query()->where('tenant_id', $tenant->id)->where('type', 'asset')->value('id');
        $good = ['expense_account_id' => $expense, 'net_pay_account_id' => $liability, 'deductions_account_id' => $liability, 'employer_expense_account_id' => $expense, 'employer_payable_account_id' => $liability, 'bank_account_id' => $asset];

        $this->actingAs($user)->post(route('payroll.setup.ledger.save'), [...$good, 'bank_account_id' => $expense])->assertSessionHas('error');
        expect(PayrollSettings::query()->count())->toBe(0);
        $this->actingAs($user)->post(route('payroll.setup.ledger.save'), $good)->assertSessionHas('success');
        expect(PayrollSettings::query()->firstOrFail()->isComplete())->toBeTrue();
        $this->actingAs($user)->get(route('payroll.setup.index'))->assertSee('Ledger accounts');
    });
});
