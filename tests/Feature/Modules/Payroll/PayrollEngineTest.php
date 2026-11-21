<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantFeature;
use App\Models\User;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\HrmsCore\Models\Salary\Allowance;
use App\Modules\HrmsCore\Models\Salary\AllowanceType;
use App\Modules\HrmsCore\Models\Salary\EmployeeAllowance;
use App\Modules\HrmsCore\Models\Salary\SalaryLevel;
use App\Modules\HrmsCore\Models\Salary\SalaryStep;
use App\Modules\Payroll\Models\Adjustment;
use App\Modules\Payroll\Models\EmployeeItem;
use App\Modules\Payroll\Models\PayGroup;
use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Services\PayrollRunService;
use App\Modules\Payroll\Support\Money;
use App\Services\ModuleManager;
use App\Services\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

/** @return array{0: User, 1: Tenant} */
function createPayrollContext(): array
{
    $user = User::factory()->create();
    $tenant = setActiveTenantForTest($user);
    Session::put('active_tenant_id', $tenant->id);
    setPermissionsTeamId($tenant->id);
    app(TenantContext::class)->setTenant($tenant);
    foreach (['hrms-core', 'payroll'] as $slug) {
        TenantFeature::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'module-'.$slug, 'enabled' => true, 'meta' => ['source' => 'complimentary']]);
        app(ModuleManager::class)->enableForTenant($slug, $tenant);
    }

    return [$user, $tenant];
}

function payGroup(Tenant $tenant, string $name = 'Monthly staff', string $pack = 'manual', bool $separate = false): PayGroup
{
    return PayGroup::query()->create(['tenant_id' => $tenant->id, 'name' => $name, 'currency' => 'GHS', 'rule_pack' => $pack, 'separate_approver' => $separate, 'is_active' => true]);
}

function paidEmployee(Tenant $tenant, PayGroup $group, ?int $basic = 500_000, bool $payable = true): Employee
{
    $employee = Employee::factory()->forTenant($tenant->id)->create(['is_active' => true]);
    PayProfile::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'pay_group_id' => $group->id, 'basic_override' => $basic, 'is_payable' => $payable]);

    return $employee;
}

function payItem(Tenant $tenant, string $code, string $kind, string $calc, int $value, array $extra = []): PayItem
{
    return PayItem::query()->create(array_merge(['tenant_id' => $tenant->id, 'code' => $code, 'name' => $code, 'kind' => $kind, 'calc' => $calc, 'base' => 'basic', 'value' => $value, 'auto_apply' => true, 'is_active' => true], $extra));
}

function novemberRun(PayGroup $group): PayrollRun
{
    return app(PayrollRunService::class)->create($group, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'), Carbon::parse('2026-11-28'));
}

describe('Pay calculation', function (): void {
    test('basic comes from the salary step, with monthly, annual and non-taxable allowances', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $level = SalaryLevel::create(['name' => 'Level 5', 'base_salary' => 5000.00]);
        $step = SalaryStep::create(['name' => 'Step 2', 'salary_level_id' => $level->id, 'step_number' => 2, 'step_increment' => 500.00]);
        $employee = paidEmployee($tenant, $group, basic: null);
        $employee->update(['salary_step_id' => $step->id]);

        $taxable = AllowanceType::create(['name' => 'Responsibility', 'is_taxable' => true]);
        $exempt = AllowanceType::create(['name' => 'Transport', 'is_taxable' => false]);
        $monthly = Allowance::create(['name' => 'Responsibility allowance', 'allowance_type_id' => $taxable->id, 'amount' => 200, 'frequency' => 'monthly']);
        $annual = Allowance::create(['name' => 'Annual book allowance', 'allowance_type_id' => $exempt->id, 'amount' => 1200, 'frequency' => 'annual']);
        foreach ([$monthly, $annual] as $allowance) {
            EmployeeAllowance::create(['employee_id' => $employee->id, 'allowance_id' => $allowance->id, 'effective_from' => '2026-01-01', 'is_active' => true]);
        }

        $run = app(PayrollRunService::class)->calculate(novemberRun($group));
        $line = $run->lines()->with('items')->firstOrFail();

        expect($line->gross)->toBe(550_000 + 20_000 + 10_000)
            ->and($line->items->pluck('amount', 'name')->all())->toMatchArray(['Basic pay' => 550_000, 'Responsibility allowance' => 20_000, 'Annual book allowance' => 10_000])
            ->and($line->items->firstWhere('name', 'Annual book allowance')->is_taxable)->toBeFalse();
    });

    test('percent items use the base they name and employer contributions stay out of net pay', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        paidEmployee($tenant, $group, 1_000_000);
        payItem($tenant, 'PEN', PayItem::DEDUCTION, 'percent', 550, ['name' => 'Pension (employee)', 'is_taxable' => false]);
        payItem($tenant, 'PENR', PayItem::EMPLOYER, 'percent', 1300, ['name' => 'Pension (employer)']);
        payItem($tenant, 'UNION', PayItem::DEDUCTION, 'fixed', 5_000);
        payItem($tenant, 'BONUS', PayItem::EARNING, 'percent', 1000, ['name' => 'Performance bonus', 'is_taxable' => true]);
        payItem($tenant, 'LEVY', PayItem::DEDUCTION, 'percent', 200, ['base' => 'gross']);

        $line = app(PayrollRunService::class)->calculate(novemberRun($group))->lines()->firstOrFail();

        expect($line->gross)->toBe(1_100_000)
            ->and($line->deductions)->toBe(55_000 + 5_000 + 22_000)
            ->and($line->employer)->toBe(130_000)
            ->and($line->net)->toBe(1_100_000 - 82_000);
    });

    test('an item assigned to an employee replaces the auto-applied one and may override its value', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $employee = paidEmployee($tenant, $group, 1_000_000);
        $other = paidEmployee($tenant, $group, 1_000_000);
        $item = payItem($tenant, 'PEN', PayItem::DEDUCTION, 'percent', 500);
        EmployeeItem::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'item_id' => $item->id, 'value' => 1000]);

        $run = app(PayrollRunService::class)->calculate(novemberRun($group));

        expect($run->lines()->where('employee_id', $employee->id)->value('deductions'))->toBe(100_000)
            ->and($run->lines()->where('employee_id', $other->id)->value('deductions'))->toBe(50_000);
    });

    test('an item limited to one pay group, inactive items and other organisations\' items are ignored', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $otherGroup = payGroup($tenant, 'Casuals');
        paidEmployee($tenant, $group, 1_000_000);
        payItem($tenant, 'ONLY', PayItem::DEDUCTION, 'fixed', 10_000, ['pay_group_id' => $otherGroup->id]);
        payItem($tenant, 'OFF', PayItem::DEDUCTION, 'fixed', 10_000, ['is_active' => false]);
        $stranger = Tenant::factory()->create();
        PayItem::query()->create(['tenant_id' => $stranger->id, 'code' => 'THEIRS', 'name' => 'Theirs', 'kind' => 'deduction', 'calc' => 'fixed', 'base' => 'basic', 'value' => 99_999, 'auto_apply' => true, 'is_active' => true]);

        $line = app(PayrollRunService::class)->calculate(novemberRun($group))->lines()->firstOrFail();

        expect($line->deductions)->toBe(0)->and($line->net)->toBe(1_000_000);
    });

    test('the export-only pack reports gross pay and skips every deduction', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant, pack: 'export_only');
        paidEmployee($tenant, $group, 800_000);
        payItem($tenant, 'PEN', PayItem::DEDUCTION, 'percent', 550);

        $line = app(PayrollRunService::class)->calculate(novemberRun($group))->lines()->firstOrFail();

        expect($line->gross)->toBe(800_000)->and($line->deductions)->toBe(0)->and($line->net)->toBe(800_000);
    });

    test('only active, payable employees in the pay group are paid', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $paid = paidEmployee($tenant, $group);
        paidEmployee($tenant, $group, payable: false);
        paidEmployee($tenant, payGroup($tenant, 'Casuals'));
        paidEmployee($tenant, $group)->update(['is_active' => false]);

        $run = app(PayrollRunService::class)->calculate(novemberRun($group));

        expect($run->lines()->pluck('employee_id')->all())->toBe([$paid->id])->and($run->total_net)->toBe(500_000);
    });

    test('money rounds half up on whole minor units', function (): void {
        expect(Money::percent(1, 5000))->toBe(1)
            ->and(Money::percent(3, 5000))->toBe(2)
            ->and(Money::percent(10_001, 550))->toBe(550)
            ->and(Money::fromDecimal(19.995))->toBe(2000)
            ->and(Money::format(123_456, 'GHS'))->toBe('GHS 1,234.56');
    });
});

describe('Run lifecycle', function (): void {
    test('a run goes draft, calculated, approved, locked, paid and every step is logged', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        paidEmployee($tenant, $group);
        $service = app(PayrollRunService::class);
        $actorA = (string) Str::uuid();
        $run = novemberRun($group);

        expect($run->status)->toBe('draft')
            ->and(fn () => $service->approve($run))->toThrow(DomainException::class, 'calculated');

        $service->calculate($run, $actorA);
        $service->approve($run->refresh(), $actorA);
        $service->lock($run->refresh(), $actorA);
        $service->markPaid($run->refresh(), $actorA);

        expect($run->refresh()->status)->toBe('paid')
            ->and($run->events()->orderBy('id')->pluck('action')->all())->toBe(['created', 'calculated', 'approved', 'locked', 'paid']);
    });

    test('when the pay group asks for it, the calculator cannot also approve', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant, separate: true);
        paidEmployee($tenant, $group);
        $service = app(PayrollRunService::class);
        [$actorA, $actorB] = [(string) Str::uuid(), (string) Str::uuid()];
        $run = $service->calculate(novemberRun($group), $actorA);

        expect(fn () => $service->approve($run, $actorA))->toThrow(DomainException::class, 'different person');
        expect($service->approve($run, $actorB)->status)->toBe('approved');
    });

    test('a locked run cannot be recalculated, adjusted or cancelled', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $employee = paidEmployee($tenant, $group);
        $service = app(PayrollRunService::class);
        $run = $service->calculate(novemberRun($group));
        $service->lock($service->approve($run));
        $run->refresh();

        expect(fn () => $service->calculate($run))->toThrow(DomainException::class, 'cannot be changed')
            ->and(fn () => $service->addAdjustment($run, $employee->id, 'Bonus', 'earning', 1000, true))->toThrow(DomainException::class)
            ->and(fn () => $service->cancel($run))->toThrow(DomainException::class);
    });

    test('negative net pay blocks approval', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $employee = paidEmployee($tenant, $group, 100_000);
        $service = app(PayrollRunService::class);
        $run = novemberRun($group);
        $service->addAdjustment($run, $employee->id, 'Salary advance recovery', 'deduction', 150_000, false);
        $run = $service->calculate($run);

        expect($run->lines()->firstOrFail()->warning)->toBe('Net pay is negative.')
            ->and(fn () => $service->approve($run))->toThrow(DomainException::class, 'negative net pay');
    });

    test('adjustments change the figures after a recalculation and send the run back to draft', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $employee = paidEmployee($tenant, $group, 500_000);
        $service = app(PayrollRunService::class);
        $run = $service->calculate(novemberRun($group));

        $bonus = $service->addAdjustment($run, $employee->id, 'Overtime', 'earning', 40_000, true);
        $service->addAdjustment($run, $employee->id, 'Loan repayment', 'deduction', 10_000, false);
        expect($run->refresh()->status)->toBe('draft');

        $service->calculate($run);
        expect($run->lines()->firstOrFail()->net)->toBe(530_000);

        $service->removeAdjustment($run->refresh(), $bonus);
        $service->calculate($run->refresh());
        expect($run->lines()->firstOrFail()->net)->toBe(490_000);
    });

    test('overlapping regular runs are refused, a cancelled one does not count, and dates must be in order', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $service = app(PayrollRunService::class);
        $first = novemberRun($group);

        expect(fn () => $service->create($group, Carbon::parse('2026-11-15'), Carbon::parse('2026-12-15'), Carbon::parse('2026-12-20')))->toThrow(DomainException::class, 'overlaps')
            ->and(fn () => $service->create($group, Carbon::parse('2026-12-31'), Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')))->toThrow(DomainException::class, 'end on or after');

        $service->cancel($first);
        expect(novemberRun($group)->status)->toBe('draft');
    });

    test('an adjustment run corrects a locked run for only the employees adjusted', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $corrected = paidEmployee($tenant, $group, 500_000);
        paidEmployee($tenant, $group, 700_000);
        payItem($tenant, 'PEN', PayItem::DEDUCTION, 'percent', 500);
        $service = app(PayrollRunService::class);
        $original = $service->calculate(novemberRun($group));
        $service->lock($service->approve($original));

        expect(fn () => $service->createAdjustmentRun($service->create($group, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'), Carbon::parse('2026-12-28')), Carbon::parse('2026-12-05')))->toThrow(DomainException::class);

        $fix = $service->createAdjustmentRun($original->refresh(), Carbon::parse('2026-12-05'));
        $service->addAdjustment($fix, $corrected->id, 'Missed overtime', 'earning', 25_000, true);
        $fix = $service->calculate($fix);

        expect($fix->kind)->toBe('adjustment')->and($fix->adjusts_run_id)->toBe($original->id)
            ->and($fix->lines()->count())->toBe(1)
            ->and($fix->total_gross)->toBe(25_000)->and($fix->total_net)->toBe(25_000);
    });

    test('an adjustment for someone outside the pay group is refused', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $outsider = paidEmployee($tenant, payGroup($tenant, 'Casuals'));
        $service = app(PayrollRunService::class);

        expect(fn () => $service->addAdjustment(novemberRun($group), $outsider->id, 'Bonus', 'earning', 1000, true))->toThrow(DomainException::class, 'not in this run');
        expect(Adjustment::query()->count())->toBe(0);
    });
});

describe('Review fixes', function (): void {
    test('a run cannot be approved after pay data changed since it was calculated', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $employee = paidEmployee($tenant, $group, 500_000);
        $service = app(PayrollRunService::class);
        $run = $service->calculate(novemberRun($group));

        PayProfile::query()->where('employee_id', $employee->id)->update(['basic_override' => 600_000]);
        expect(fn () => $service->approve($run))->toThrow(DomainException::class, 'Recalculate');

        $service->calculate($run->refresh());
        expect($service->approve($run->refresh())->status)->toBe('approved')
            ->and($run->lines()->firstOrFail()->gross)->toBe(600_000);
    });

    test('a changed pay item or a new employee also makes a calculated run stale', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        paidEmployee($tenant, $group, 500_000);
        $pension = payItem($tenant, 'PEN', PayItem::DEDUCTION, 'percent', 500);
        $service = app(PayrollRunService::class);
        $run = $service->calculate(novemberRun($group));

        $pension->update(['value' => 600]);
        expect(fn () => $service->approve($run))->toThrow(DomainException::class, 'Recalculate');

        $service->calculate($run->refresh());
        paidEmployee($tenant, $group, 400_000);
        expect(fn () => $service->approve($run->refresh()))->toThrow(DomainException::class, 'Recalculate');
    });

    test('an adjustment run that recovers an overpayment can be approved with a negative net', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $employee = paidEmployee($tenant, $group, 500_000);
        $service = app(PayrollRunService::class);
        $original = $service->calculate(novemberRun($group));
        $service->lock($service->approve($original));

        $fix = $service->createAdjustmentRun($original->refresh(), Carbon::parse('2026-12-05'));
        $service->addAdjustment($fix, $employee->id, 'Overpayment recovery', 'deduction', 50_000, false);
        $fix = $service->calculate($fix);

        expect($fix->lines()->firstOrFail()->warning)->toContain('recover')
            ->and($service->approve($fix)->status)->toBe('approved')
            ->and($fix->total_net)->toBe(-50_000);
    });

    test('an adjustment for an inactive or non-payable employee is refused instead of dropped', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        $gone = paidEmployee($tenant, $group);
        $gone->update(['is_active' => false]);
        $held = paidEmployee($tenant, $group, payable: false);
        $service = app(PayrollRunService::class);
        $run = novemberRun($group);

        expect(fn () => $service->addAdjustment($run, $gone->id, 'Bonus', 'earning', 1000, true))->toThrow(DomainException::class, 'not active and payable')
            ->and(fn () => $service->addAdjustment($run, $held->id, 'Bonus', 'earning', 1000, true))->toThrow(DomainException::class, 'not active and payable');
        expect(Adjustment::query()->count())->toBe(0);
    });
});
