<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Modules\Payroll\Models\PayrollContributionRule;
use App\Modules\Payroll\Models\PayrollTaxTable;
use App\Modules\Payroll\RulePacks\CustomRulePack;
use App\Modules\Payroll\RulePacks\GhanaRulePack;
use App\Modules\Payroll\RulePacks\PackContext;
use App\Modules\Payroll\Services\PayrollRunService;
use App\Modules\Payroll\Services\StatutoryTables;
use Carbon\CarbonImmutable;

require_once __DIR__.'/PayrollTestHelpers.php';

function customLines(Tenant $tenant, int $pay, string $start = '2026-11-01', string $end = '2026-11-30', ?int $taxable = null): array
{
    return collect((new CustomRulePack)->lines(new PackContext($pay, $pay, $taxable ?? $pay, $pay, CarbonImmutable::parse($start), CarbonImmutable::parse($end), 'USD', $tenant->id)))
        ->mapWithKeys(fn ($line): array => [$line->code => $line->amount])->all();
}

function taxTable(Tenant $tenant, string $bands, string $from = '2026-01-01', string $period = 'month', string $code = 'TAX'): PayrollTaxTable
{
    $tables = app(StatutoryTables::class);

    return $tables->createTable($tenant->id, $code, 'Income tax', $period, $from, $tables->parseBands($bands));
}

function contribution(Tenant $tenant, string $code, string $party, int $bp, array $overrides = []): PayrollContributionRule
{
    return PayrollContributionRule::query()->create(['tenant_id' => $tenant->id, 'code' => $code, 'name' => $code, 'party' => $party, 'rate_bp' => $bp, 'base' => 'pensionable', 'pre_tax' => false, 'effective_from' => '2026-01-01', 'is_active' => true, ...$overrides]);
}

describe('Entering bands', function (): void {
    test('lines of amount and rate become bands and the last one is open-ended', function (): void {
        $bands = app(StatutoryTables::class)->parseBands("588, 0\n80, 5%\n 1000.50 ; 17.5\nrest, 35");

        expect($bands)->toBe([[58_800, 0], [8_000, 500], [100_050, 1_750], [null, 3_500]]);
    });

    test('mistakes are explained in plain words', function (): void {
        $tables = app(StatutoryTables::class);

        foreach ([
            '' => 'at least one band', "100, 5\n200, 10" => 'last band must be "rest"', "rest, 5\n100, 10" => 'only be on the last line', '100' => 'must look like', "abc, 5\nrest, 10" => 'needs an amount',
            "100, 101\nrest, 5" => 'between 0 and 100', "0, 5\nrest, 10" => 'above zero',
        ] as $text => $message) {
            expect(fn () => $tables->parseBands((string) $text))->toThrow(DomainException::class, $message);
        }
    });
});

describe('Working out tax and contributions', function (): void {
    test('a flat contribution with a ceiling, like a wage-base cap, stops at the ceiling', function (): void {
        [, $tenant] = createPayrollContext();
        contribution($tenant, 'SS-EE', 'employee', 620, ['ceiling' => 1_000_000]);
        contribution($tenant, 'SS-ER', 'employer', 620, ['ceiling' => 1_000_000]);
        contribution($tenant, 'MED-EE', 'employee', 145);

        expect(customLines($tenant, 600_000))->toBe(['MED-EE' => 8_700, 'SS-EE' => 37_200, 'SS-ER' => 37_200])
            ->and(customLines($tenant, 1_500_000))->toBe(['MED-EE' => 21_750, 'SS-EE' => 62_000, 'SS-ER' => 62_000]);
    });

    test('progressive bands add each slice and round once', function (): void {
        [, $tenant] = createPayrollContext();
        taxTable($tenant, "1000, 10\n2000, 20\nrest, 30");

        // 4,000.00 taxable: 100 + 400 + 30% of 1,000 = 300 -> 800.00. 1,500: 100 + 100 = 200.00.
        expect(customLines($tenant, 400_000))->toBe(['TAX' => 80_000])->and(customLines($tenant, 150_000))->toBe(['TAX' => 20_000])->and(customLines($tenant, 0))->toBe([]);
    });

    test('a contribution taken before tax lowers the pay that tax is worked out on, and one that is not does not', function (): void {
        [, $tenant] = createPayrollContext();
        taxTable($tenant, 'rest, 10');
        contribution($tenant, 'PEN', 'employee', 1_000, ['pre_tax' => true]);
        contribution($tenant, 'UNION', 'employee', 500);

        // Pay 1,000.00: PEN 100.00 before tax, so tax is 10% of 900.00 = 90.00; UNION 50.00 does not change it.
        expect(customLines($tenant, 100_000))->toBe(['PEN' => 10_000, 'UNION' => 5_000, 'TAX' => 9_000]);
    });

    test('the table and the rules in force on the first day of the period are the ones used', function (): void {
        [, $tenant] = createPayrollContext();
        taxTable($tenant, 'rest, 10', '2026-01-01');
        taxTable($tenant, 'rest, 20', '2026-07-01');
        contribution($tenant, 'OLD', 'employer', 500, ['effective_to' => '2026-06-30']);
        contribution($tenant, 'NEW', 'employer', 800, ['effective_from' => '2026-07-01']);

        expect(customLines($tenant, 100_000, '2026-06-01', '2026-06-30'))->toBe(['OLD' => 5_000, 'TAX' => 10_000])
            ->and(customLines($tenant, 100_000, '2026-07-01', '2026-07-31'))->toBe(['NEW' => 8_000, 'TAX' => 20_000]);
    });

    test('switched-off entries and other organisations\' entries are ignored', function (): void {
        [, $tenant] = createPayrollContext();
        $other = Tenant::factory()->create();
        taxTable($tenant, 'rest, 10')->update(['is_active' => false]);
        contribution($tenant, 'OFF', 'employee', 500, ['is_active' => false]);
        taxTable($other, 'rest, 50');
        contribution($other, 'THEIRS', 'employee', 900);

        expect(customLines($tenant, 100_000))->toBe([]);
    });

    test('with tax tables but none in force for the period the run is refused, and with none at all no tax is taken', function (): void {
        [, $tenant] = createPayrollContext();
        expect(customLines($tenant, 100_000))->toBe([]);

        taxTable($tenant, 'rest, 10', '2026-07-01');

        expect(fn () => customLines($tenant, 100_000, '2026-06-01', '2026-06-30'))->toThrow(DomainException::class, 'No tax table is in force');
    });

    test('a table measured over a month, a fortnight or a week only fits runs of that length', function (): void {
        [, $tenant] = createPayrollContext();
        taxTable($tenant, 'rest, 10', '2026-01-01', 'fortnight');

        expect(customLines($tenant, 100_000, '2026-11-02', '2026-11-15'))->toBe(['TAX' => 10_000])
            ->and(fn () => customLines($tenant, 100_000, '2026-11-01', '2026-11-30'))->toThrow(DomainException::class, 'works over a two weeks')
            ->and(fn () => customLines($tenant, 100_000, '2026-11-02', '2026-11-08'))->toThrow(DomainException::class, 'covers 7 days');
    });

    test('the Ghana preset gives exactly the figures of the fixed Ghana pack', function (): void {
        [, $tenant] = createPayrollContext();
        app(StatutoryTables::class)->loadGhanaPreset($tenant->id);
        $ghana = new GhanaRulePack;

        foreach ([50_000, 70_000, 300_000, 1_250_000, 6_000_000, 8_000_000] as $pay) {
            $context = new PackContext($pay, $pay, $pay, $pay, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30'), 'GHS', $tenant->id);
            $expected = collect($ghana->lines($context))->mapWithKeys(fn ($line): array => [$line->code => $line->amount])->all();
            $actual = collect((new CustomRulePack)->lines($context))->mapWithKeys(fn ($line): array => [$line->code => $line->amount])->all();

            expect($actual)->toEqual($expected);
        }
        expect(fn () => app(StatutoryTables::class)->loadGhanaPreset($tenant->id))->toThrow(DomainException::class, 'already loaded')
            ->and(fn () => customLines($tenant, 300_000, '2026-08-01', '2026-08-31'))->toThrow(DomainException::class, 'No tax table is in force');
    });
});

describe('A run under the custom pack', function (): void {
    test('the payslip carries the tables\' tax and contributions and net pay follows', function (): void {
        [, $tenant] = createPayrollContext();
        taxTable($tenant, "1000, 0\nrest, 10");
        contribution($tenant, 'PEN', 'employee', 500, ['pre_tax' => true]);
        contribution($tenant, 'PEN-ER', 'employer', 1_000);
        $group = payGroup($tenant, 'Monthly staff', 'custom');
        paidEmployee($tenant, $group, basic: 300_000);
        $run = app(PayrollRunService::class)->create($group, Carbon\Carbon::parse('2026-11-01'), Carbon\Carbon::parse('2026-11-30'), Carbon\Carbon::parse('2026-11-28'));

        $line = app(PayrollRunService::class)->calculate($run)->lines()->firstOrFail();

        // Pay 3,000: PEN 150 before tax; chargeable 2,850; 0 on 1,000 then 10% of 1,850 = 185. Net = 3,000 - 150 - 185 = 2,665.
        expect($line->gross)->toBe(300_000)->and($line->deductions)->toBe(15_000 + 18_500)->and($line->net)->toBe(266_500)->and($line->employer)->toBe(30_000);
    });
});

describe('Managing the tables', function (): void {
    test('a manager adds, switches off and removes tax tables, with mistakes explained', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage']);
        $form = ['name' => 'Income tax', 'code' => 'tax', 'period' => 'month', 'effective_from' => '2026-01-01', 'bands' => "1000, 0\nrest, 10"];

        $this->actingAs($user)->post(route('payroll.setup.tax-tables.store'), [...$form, 'bands' => "1000, 0\n2000, 10"])->assertSessionHas('error');
        $this->actingAs($user)->post(route('payroll.setup.tax-tables.store'), [...$form, 'period' => 'decade'])->assertSessionHasErrors('period');
        $this->actingAs($user)->post(route('payroll.setup.tax-tables.store'), [...$form, 'code' => 'bad code!'])->assertSessionHasErrors('code');
        $this->actingAs($user)->post(route('payroll.setup.tax-tables.store'), $form)->assertSessionHas('success');

        $table = PayrollTaxTable::query()->firstOrFail();
        expect($table->code)->toBe('TAX')->and($table->bands)->toHaveCount(2)->and($table->bands->last()->width)->toBeNull();
        $this->actingAs($user)->get(route('payroll.setup.index'))->assertOk()->assertSee('Income tax (TAX)')->assertSee('Tax and contribution tables');

        $this->actingAs($user)->post(route('payroll.setup.tax-tables.toggle', $table->uuid))->assertSessionHas('success');
        expect($table->refresh()->is_active)->toBeFalse();
        $this->actingAs($user)->delete(route('payroll.setup.tax-tables.destroy', $table->uuid))->assertSessionHas('success');
        expect(PayrollTaxTable::query()->count())->toBe(0)->and(Illuminate\Support\Facades\DB::table('payroll_tax_bands')->count())->toBe(0);
    });

    test('a manager adds, switches off and removes contribution rules', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage']);
        $form = ['name' => 'Social security', 'code' => 'ss', 'party' => 'employee', 'rate' => '6.2', 'base' => 'gross', 'ceiling' => '10000.00', 'pre_tax' => '1', 'effective_from' => '2026-01-01'];

        $this->actingAs($user)->post(route('payroll.setup.contributions.store'), [...$form, 'rate' => '0'])->assertSessionHasErrors('rate');
        $this->actingAs($user)->post(route('payroll.setup.contributions.store'), [...$form, 'effective_to' => '2025-01-01'])->assertSessionHasErrors('effective_to');
        $this->actingAs($user)->post(route('payroll.setup.contributions.store'), $form)->assertSessionHas('success');
        $this->actingAs($user)->post(route('payroll.setup.contributions.store'), [...$form, 'code' => 'er', 'party' => 'employer'])->assertSessionHas('success');

        $rule = PayrollContributionRule::query()->where('code', 'SS')->firstOrFail();
        $employer = PayrollContributionRule::query()->where('code', 'ER')->firstOrFail();
        expect($rule->rate_bp)->toBe(620)->and($rule->ceiling)->toBe(1_000_000)->and($rule->pre_tax)->toBeTrue()->and($employer->pre_tax)->toBeFalse();
        $this->actingAs($user)->get(route('payroll.setup.index'))->assertSee('Social security')->assertSee('6.2% of gross pay up to 10,000.00');

        $this->actingAs($user)->post(route('payroll.setup.contributions.toggle', $rule->uuid))->assertSessionHas('success');
        expect($rule->refresh()->is_active)->toBeFalse();
        $this->actingAs($user)->delete(route('payroll.setup.contributions.destroy', $rule->uuid))->assertSessionHas('success');
        expect(PayrollContributionRule::query()->where('code', 'SS')->count())->toBe(0);
    });

    test('the Ghana preset loads once from the setup page', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage']);

        $this->actingAs($user)->post(route('payroll.setup.ghana-preset'))->assertSessionHas('success');
        $this->actingAs($user)->post(route('payroll.setup.ghana-preset'))->assertSessionHas('error');
        expect(PayrollTaxTable::query()->where('code', 'PAYE')->count())->toBe(1)->and(PayrollContributionRule::query()->count())->toBe(2);
        $this->actingAs($user)->get(route('payroll.setup.index'))->assertSee('PAYE income tax (PAYE)')->assertSee('Employer SSNIT contribution');
    });

    test('only organisation managers can change the tables and nobody sees another organisation\'s', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage']);
        $other = Tenant::factory()->create();
        $theirs = taxTable($other, 'rest, 50');
        $rule = contribution($other, 'THEIRS', 'employee', 900);

        $this->actingAs($user)->post(route('payroll.setup.tax-tables.toggle', $theirs->uuid))->assertNotFound();
        $this->actingAs($user)->delete(route('payroll.setup.contributions.destroy', $rule->uuid))->assertNotFound();
        $this->actingAs($user)->get(route('payroll.setup.index'))->assertDontSee('THEIRS');

        $user->revokePermissionTo('payroll.manage');
        $this->actingAs($user)->post(route('payroll.setup.tax-tables.store'), [])->assertForbidden();
        $this->actingAs($user)->post(route('payroll.setup.contributions.store'), [])->assertForbidden();
        $this->actingAs($user)->post(route('payroll.setup.ghana-preset'))->assertForbidden();
        expect(PayrollTaxTable::query()->count())->toBe(0);
    });

    test('the custom pack is offered to pay groups and described', function (): void {
        $registry = app(App\Modules\Payroll\RulePacks\RulePackRegistry::class);

        expect($registry->keys())->toContain('custom')->and($registry->options()['custom'])->toBe('Custom tax and contribution tables')->and($registry->descriptions()['custom'])->toContain('rather than left untaxed');
    });
});
