<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\PayGroup;
use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Services\PayrollRunService;

require_once __DIR__.'/PayrollTestHelpers.php';

describe('Payroll access', function (): void {
    test('screens need the view permission', function (): void {
        [$user] = payrollUser([]);
        $this->actingAs($user)->get(route('payroll.index'))->assertForbidden();
        $this->actingAs($user)->get(route('payroll.setup.index'))->assertForbidden();

        $user->givePermissionTo('payroll.view');
        $this->actingAs($user)->get(route('payroll.index'))->assertOk()->assertSee('Payroll');
        $this->actingAs($user)->get(route('payroll.setup.index'))->assertOk()->assertSee('Payroll setup');
    });

    test('setup changes need the manage permission', function (): void {
        [$user] = payrollUser(['payroll.view']);

        $this->actingAs($user)->post(route('payroll.setup.groups.store'), ['name' => 'Staff', 'currency' => 'GHS', 'rule_pack' => 'manual', 'basis' => 'salaried'])->assertForbidden();
        expect(PayGroup::query()->count())->toBe(0);
    });

    test('run actions are split between running and approving', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.run']);
        $group = payGroup($tenant);
        paidEmployee($tenant, $group);
        $run = novemberRun($group);

        $this->actingAs($user)->post(route('payroll.runs.calculate', $run->uuid))->assertSessionHas('success');
        $this->actingAs($user)->post(route('payroll.runs.approve', $run->uuid))->assertForbidden();

        $user->givePermissionTo('payroll.approve');
        $this->actingAs($user)->post(route('payroll.runs.approve', $run->uuid))->assertSessionHas('success');
        expect($run->refresh()->status)->toBe('approved');
    });
});

describe('Payroll setup screens', function (): void {
    test('a manager sets up a group, an item and an employee', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage']);

        $this->actingAs($user)->post(route('payroll.setup.groups.store'), ['name' => 'Monthly staff', 'currency' => 'ghs', 'rule_pack' => 'manual', 'basis' => 'salaried', 'separate_approver' => 1])->assertSessionHas('success');
        $group = PayGroup::query()->firstOrFail();
        expect($group->currency)->toBe('GHS')->and($group->separate_approver)->toBeTrue();

        $this->actingAs($user)->post(route('payroll.setup.items.store'), ['code' => 'pen', 'name' => 'Pension', 'kind' => 'deduction', 'calc' => 'percent', 'base' => 'basic', 'amount' => '5.5', 'auto_apply' => 1])->assertSessionHas('success');
        expect(PayItem::query()->firstOrFail())->code->toBe('PEN')->value->toBe(550)->auto_apply->toBeTrue();

        $employee = Employee::factory()->forTenant($tenant->id)->create(['is_active' => true]);
        $this->actingAs($user)->post(route('payroll.setup.profiles.save'), ['employee_id' => $employee->id, 'pay_group_id' => $group->id, 'basic_override' => '1500.50', 'payment_method' => 'cash', 'is_payable' => 1])->assertSessionHas('success');
        expect(PayProfile::query()->firstOrFail()->basic_override)->toBe(150_050);

        $this->actingAs($user)->get(route('payroll.setup.index'))->assertSee('Monthly staff')->assertSee('Pension')->assertSee('5.5% of basic pay');
    });

    test('duplicate names and codes are refused and an unknown rule pack is rejected', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage']);
        payGroup($tenant, 'Staff');
        payItem($tenant, 'PEN', 'deduction', 'fixed', 100);

        $this->actingAs($user)->post(route('payroll.setup.groups.store'), ['name' => 'Staff', 'currency' => 'GHS', 'rule_pack' => 'manual', 'basis' => 'salaried'])->assertSessionHas('error');
        $this->actingAs($user)->post(route('payroll.setup.items.store'), ['code' => 'pen', 'name' => 'Again', 'kind' => 'deduction', 'calc' => 'fixed', 'base' => 'basic', 'amount' => 1])->assertSessionHas('error');
        $this->actingAs($user)->post(route('payroll.setup.groups.store'), ['name' => 'Other', 'currency' => 'GHS', 'rule_pack' => 'martian', 'basis' => 'salaried'])->assertSessionHasErrors('rule_pack');
        expect(PayGroup::query()->count())->toBe(1)->and(PayItem::query()->count())->toBe(1);
    });

    test('renaming a group or recoding an item to an existing one is refused with a message', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage']);
        payGroup($tenant, 'Staff');
        $casuals = payGroup($tenant, 'Casuals');
        payItem($tenant, 'PEN', 'deduction', 'fixed', 100);
        $levy = payItem($tenant, 'LEVY', 'deduction', 'fixed', 100);

        $this->actingAs($user)->put(route('payroll.setup.groups.update', $casuals->uuid), ['name' => 'Staff', 'currency' => 'GHS', 'rule_pack' => 'manual', 'basis' => 'salaried'])->assertSessionHas('error');
        $this->actingAs($user)->put(route('payroll.setup.items.update', $levy->uuid), ['code' => 'pen', 'name' => 'Levy', 'kind' => 'deduction', 'calc' => 'fixed', 'base' => 'basic', 'amount' => 1])->assertSessionHas('error');
        $this->actingAs($user)->put(route('payroll.setup.items.update', $levy->uuid), ['code' => 'levy', 'name' => 'Levy', 'kind' => 'deduction', 'calc' => 'fixed', 'base' => 'basic', 'amount' => 2])->assertSessionHas('success');
        expect($levy->refresh()->value)->toBe(200)->and($casuals->refresh()->name)->toBe('Casuals');
    });

    test('a pay item can be edited from the screen and the setup page warns beyond 50 paid employees', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage']);
        $group = payGroup($tenant);
        $item = payItem($tenant, 'PEN', 'deduction', 'percent', 500, ['name' => 'Pension']);

        $this->actingAs($user)->get(route('payroll.setup.index'))->assertSee('Save item')->assertDontSee('covers up to 50 paid employees');
        $this->actingAs($user)->put(route('payroll.setup.items.update', $item->uuid), ['code' => 'PEN', 'name' => 'Pension (employee)', 'kind' => 'deduction', 'calc' => 'percent', 'base' => 'basic', 'amount' => '5.5', 'auto_apply' => 1, 'is_active' => 1])->assertSessionHas('success');
        expect($item->refresh()->value)->toBe(550)->and($item->name)->toBe('Pension (employee)');

        foreach (range(1, 51) as $ignored) {
            paidEmployee($tenant, $group);
        }
        $this->actingAs($user)->get(route('payroll.setup.index'))->assertSee('covers up to 50 paid employees');
    });

    test('another organisation\'s pay group cannot be used', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.manage']);
        $employee = Employee::factory()->forTenant($tenant->id)->create(['is_active' => true]);
        $foreign = payGroup(Tenant::factory()->create(), 'Theirs');

        $this->actingAs($user)->post(route('payroll.setup.profiles.save'), ['employee_id' => $employee->id, 'pay_group_id' => $foreign->id, 'payment_method' => 'bank'])->assertNotFound();
        expect(PayProfile::query()->count())->toBe(0);
    });
});

describe('Payroll runs on screen', function (): void {
    test('creating a run from the screen refuses overlaps and shows the figures after calculation', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.run']);
        $group = payGroup($tenant);
        paidEmployee($tenant, $group, 1_234_500);

        $this->actingAs($user)->post(route('payroll.runs.store'), ['pay_group_id' => $group->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'pay_date' => '2026-11-28'])->assertRedirect();
        $run = PayrollRun::query()->firstOrFail();
        $this->actingAs($user)->post(route('payroll.runs.calculate', $run->uuid));
        $this->actingAs($user)->get(route('payroll.runs.show', $run->uuid))->assertOk()->assertSee('GHS 12,345.00');

        $this->actingAs($user)->post(route('payroll.runs.store'), ['pay_group_id' => $group->id, 'period_start' => '2026-11-10', 'period_end' => '2026-11-20', 'pay_date' => '2026-11-28'])->assertSessionHas('error');
        expect(PayrollRun::query()->count())->toBe(1);
    });

    test('adjustments are added from the screen in currency units', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.run']);
        $group = payGroup($tenant);
        $employee = paidEmployee($tenant, $group);
        $run = novemberRun($group);

        $this->actingAs($user)->post(route('payroll.runs.adjustments.store', $run->uuid), ['employee_id' => $employee->id, 'name' => 'Overtime', 'kind' => 'earning', 'amount' => '75.25', 'is_taxable' => 1])->assertSessionHas('success');
        $this->actingAs($user)->post(route('payroll.runs.calculate', $run->uuid));

        expect($run->lines()->firstOrFail()->gross)->toBe(500_000 + 7_525);
    });

    test('another organisation\'s run is not reachable', function (): void {
        [$user] = payrollUser(['payroll.view', 'payroll.run', 'payroll.approve']);
        $foreignGroup = payGroup(Tenant::factory()->create(), 'Theirs');
        $foreign = PayrollRun::query()->create([
            'tenant_id' => $foreignGroup->tenant_id, 'pay_group_id' => $foreignGroup->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'pay_date' => '2026-11-30', 'currency' => 'GHS', 'rule_pack' => 'manual',
        ]);

        $this->actingAs($user)->get(route('payroll.runs.show', $foreign->uuid))->assertNotFound();
        $this->actingAs($user)->post(route('payroll.runs.approve', $foreign->uuid))->assertNotFound();
    });
});

describe('Payslips', function (): void {
    test('an employee sees only their own payslip, and only once the run is approved', function (): void {
        [$user, $tenant] = payrollUser(['payroll.payslips.own']);
        $group = payGroup($tenant);
        $mine = paidEmployee($tenant, $group, 800_000);
        $mine->update(['user_id' => $user->id]);
        $colleague = paidEmployee($tenant, $group, 900_000);
        $service = app(PayrollRunService::class);
        $run = $service->calculate(novemberRun($group));
        $myLine = $run->lines()->where('employee_id', $mine->id)->firstOrFail();
        $theirLine = $run->lines()->where('employee_id', $colleague->id)->firstOrFail();

        $this->actingAs($user)->get(route('payroll.payslips.mine'))->assertOk()->assertDontSee('GHS 8,000.00');
        $this->actingAs($user)->get(route('payroll.payslips.show', [$run->uuid, $myLine->uuid]))->assertForbidden();

        $service->approve($run);
        $this->actingAs($user)->get(route('payroll.payslips.mine'))->assertSee('GHS 8,000.00');
        $this->actingAs($user)->get(route('payroll.payslips.show', [$run->uuid, $myLine->uuid]))->assertOk()->assertSee('Basic pay')->assertSee('Net pay');
        $this->actingAs($user)->get(route('payroll.payslips.show', [$run->uuid, $theirLine->uuid]))->assertForbidden();
    });

    test('payroll staff see any payslip with its earnings and deductions', function (): void {
        [$user, $tenant] = payrollUser(['payroll.view', 'payroll.run']);
        $group = payGroup($tenant);
        paidEmployee($tenant, $group, 1_000_000);
        payItem($tenant, 'PEN', 'deduction', 'percent', 550, ['name' => 'Pension (employee)']);
        payItem($tenant, 'PENR', 'employer_contribution', 'percent', 1300, ['name' => 'Pension (employer)']);
        $run = app(PayrollRunService::class)->calculate(novemberRun($group));
        $line = $run->lines()->firstOrFail();

        $this->actingAs($user)->get(route('payroll.payslips.show', [$run->uuid, $line->uuid]))->assertOk()
            ->assertSee('Pension (employee)')->assertSee('GHS 550.00')->assertSee('Employer contributions')->assertSee('GHS 9,450.00');
    });
});
