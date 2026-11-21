<?php

declare(strict_types=1);

use App\Modules\HrmsCore\Models\Attendance\Timesheet;
use App\Modules\HrmsCore\Models\Attendance\TimesheetEntry;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\PayGroup;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Services\PayrollRunService;
use App\Modules\Payroll\Support\PayInput;
use App\Modules\Payroll\Support\PayInputProvider;

require_once __DIR__.'/PayrollTestHelpers.php';

function hourlyGroup(App\Models\Tenant $tenant, ?int $overtimeAfterHours = null, int $overtimeRate = 15000): PayGroup
{
    return PayGroup::query()->create([
        'tenant_id' => $tenant->id, 'name' => 'Hourly', 'currency' => 'GHS', 'rule_pack' => 'manual', 'basis' => 'hourly',
        'overtime_after_minutes' => $overtimeAfterHours === null ? null : $overtimeAfterHours * 60, 'overtime_rate' => $overtimeRate,
        'separate_approver' => false, 'is_active' => true,
    ]);
}

function hourlyEmployee(App\Models\Tenant $tenant, PayGroup $group, ?int $rate = 2_000): Employee
{
    $employee = paidEmployee($tenant, $group, basic: null);
    PayProfile::query()->where('employee_id', $employee->id)->update(['hourly_rate' => $rate]);

    return $employee;
}

/** @param array<string, int> $hoursByDate */
function timesheet(App\Models\Tenant $tenant, Employee $employee, string $weekStart, array $hoursByDate, string $status = 'approved'): Timesheet
{
    $sheet = Timesheet::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'week_start' => $weekStart, 'status' => $status, 'total_minutes' => array_sum($hoursByDate) * 60]);
    foreach ($hoursByDate as $date => $hours) {
        TimesheetEntry::query()->create(['timesheet_id' => $sheet->id, 'work_date' => $date, 'minutes' => $hours * 60]);
    }

    return $sheet;
}

describe('Hourly pay from timesheets', function (): void {
    test('approved hours inside the period are paid at the hourly rate', function (): void {
        [, $tenant] = createPayrollContext();
        $group = hourlyGroup($tenant);
        $employee = hourlyEmployee($tenant, $group, 2_000);
        timesheet($tenant, $employee, '2026-11-02', ['2026-11-02' => 8, '2026-11-03' => 8, '2026-11-04' => 4]);
        timesheet($tenant, $employee, '2026-10-26', ['2026-10-30' => 8, '2026-11-02' => 0]);

        $line = app(PayrollRunService::class)->calculate(novemberRun($group))->lines()->with('items')->firstOrFail();

        expect($line->gross)->toBe(20 * 2_000)
            ->and($line->items->firstWhere('code', 'HRS')->name)->toBe('Regular hours (20 h)')
            ->and($line->warning)->toBeNull();
    });

    test('submitted and draft timesheets are not paid and the payroll officer is told', function (): void {
        [, $tenant] = createPayrollContext();
        $group = hourlyGroup($tenant);
        $employee = hourlyEmployee($tenant, $group);
        timesheet($tenant, $employee, '2026-11-02', ['2026-11-02' => 8]);
        timesheet($tenant, $employee, '2026-11-09', ['2026-11-09' => 8], 'submitted');
        timesheet($tenant, $employee, '2026-11-16', ['2026-11-16' => 8], 'draft');

        $line = app(PayrollRunService::class)->calculate(novemberRun($group))->lines()->firstOrFail();

        expect($line->gross)->toBe(8 * 2_000)->and($line->warning)->toContain('2 timesheet(s) not yet approved');
    });

    test('hours beyond the weekly threshold are paid as overtime at the group rate', function (): void {
        [, $tenant] = createPayrollContext();
        $group = hourlyGroup($tenant, overtimeAfterHours: 40, overtimeRate: 15000);
        $employee = hourlyEmployee($tenant, $group, 2_000);
        timesheet($tenant, $employee, '2026-11-02', ['2026-11-02' => 10, '2026-11-03' => 10, '2026-11-04' => 10, '2026-11-05' => 10, '2026-11-06' => 6]);
        timesheet($tenant, $employee, '2026-11-09', ['2026-11-09' => 8]);

        $line = app(PayrollRunService::class)->calculate(novemberRun($group))->lines()->with('items')->firstOrFail();

        expect($line->items->firstWhere('code', 'HRS')->amount)->toBe(48 * 2_000)
            ->and($line->items->firstWhere('code', 'OT')->amount)->toBe(6 * 3_000)
            ->and($line->gross)->toBe(48 * 2_000 + 6 * 3_000);
    });

    test('an employee with no hourly rate is flagged and earns nothing from time', function (): void {
        [, $tenant] = createPayrollContext();
        $group = hourlyGroup($tenant);
        $employee = hourlyEmployee($tenant, $group, rate: null);
        timesheet($tenant, $employee, '2026-11-02', ['2026-11-02' => 8]);

        $line = app(PayrollRunService::class)->calculate(novemberRun($group))->lines()->firstOrFail();

        expect($line->gross)->toBe(0)->and($line->warning)->toContain('No hourly rate');
    });

    test('a salaried group ignores timesheets and an hourly group ignores the salary step', function (): void {
        [, $tenant] = createPayrollContext();
        $salaried = payGroup($tenant);
        $person = paidEmployee($tenant, $salaried, 500_000);
        timesheet($tenant, $person, '2026-11-02', ['2026-11-02' => 8]);
        $hourly = hourlyGroup($tenant);
        $worker = hourlyEmployee($tenant, $hourly);
        PayProfile::query()->where('employee_id', $worker->id)->update(['basic_override' => 900_000]);

        $service = app(PayrollRunService::class);
        expect($service->calculate(novemberRun($salaried))->lines()->firstOrFail()->gross)->toBe(500_000)
            ->and($service->calculate(novemberRun($hourly))->lines()->firstOrFail()->gross)->toBe(0);
    });

    test('approving a timesheet after calculating makes the run stale', function (): void {
        [, $tenant] = createPayrollContext();
        $group = hourlyGroup($tenant);
        $employee = hourlyEmployee($tenant, $group);
        $sheet = timesheet($tenant, $employee, '2026-11-02', ['2026-11-02' => 8], 'submitted');
        $service = app(PayrollRunService::class);
        $run = $service->calculate(novemberRun($group));
        expect($run->lines()->firstOrFail()->gross)->toBe(0);

        $sheet->update(['status' => 'approved']);
        expect(fn () => $service->approve($run))->toThrow(DomainException::class, 'Recalculate');

        $service->calculate($run->refresh());
        expect($run->lines()->firstOrFail()->gross)->toBe(8 * 2_000);
    });

    test('another provider can add earnings to a payslip through the pay input tag', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant);
        paidEmployee($tenant, $group, 500_000);
        $provider = new class implements PayInputProvider
        {
            public function inputFor(App\Modules\Payroll\Models\PayrollRun $run, Employee $employee, PayProfile $profile): PayInput
            {
                return new PayInput([new App\Modules\Payroll\Support\LineItem('VIS', 'Care visits', 'earning', 'visits', 12_345, taxable: true)], ['Check visit hours.']);
            }
        };
        app()->instance('test.provider', $provider);
        app()->tag(['test.provider'], 'payroll.pay-inputs');

        $line = app(PayrollRunService::class)->calculate(novemberRun($group))->lines()->firstOrFail();

        expect($line->gross)->toBe(512_345)->and($line->warning)->toBe('Check visit hours.');
    });
});

describe('Time settings on screen', function (): void {
    test('a manager saves an hourly group with overtime', function (): void {
        [$user] = payrollUser(['payroll.view', 'payroll.manage']);

        $this->actingAs($user)->post(route('payroll.setup.groups.store'), [
            'name' => 'Casuals', 'currency' => 'GHS', 'rule_pack' => 'manual', 'basis' => 'hourly', 'overtime_hours' => '40', 'overtime_percent' => '200',
        ])->assertSessionHas('success');
        $group = PayGroup::query()->firstOrFail();

        expect($group->basis)->toBe('hourly')->and($group->overtime_after_minutes)->toBe(2400)->and($group->overtime_rate)->toBe(20000);
        $this->actingAs($user)->post(route('payroll.setup.groups.store'), ['name' => 'Bad', 'currency' => 'GHS', 'rule_pack' => 'manual', 'basis' => 'weekly'])->assertSessionHasErrors('basis');
    });
});

describe('Overtime across a period boundary', function (): void {
    test('a week split between two periods pays overtime on the days that cross the threshold', function (): void {
        [, $tenant] = createPayrollContext();
        $group = hourlyGroup($tenant, overtimeAfterHours: 40, overtimeRate: 15000);
        $employee = hourlyEmployee($tenant, $group, 2_000);
        timesheet($tenant, $employee, '2026-11-23', ['2026-11-23' => 10, '2026-11-24' => 10, '2026-11-25' => 10, '2026-11-26' => 10, '2026-11-27' => 6, '2026-12-01' => 0]);
        timesheet($tenant, $employee, '2026-11-30', ['2026-11-30' => 8, '2026-12-01' => 8]);
        $service = app(PayrollRunService::class);

        $november = $service->calculate(novemberRun($group))->lines()->with('items')->firstOrFail();
        expect($november->items->firstWhere('code', 'HRS')->amount)->toBe(48 * 2_000)
            ->and($november->items->firstWhere('code', 'OT')->amount)->toBe(6 * 3_000);

        $december = $service->create($group, Carbon\Carbon::parse('2026-12-01'), Carbon\Carbon::parse('2026-12-31'), Carbon\Carbon::parse('2026-12-28'));
        $line = $service->calculate($december)->lines()->with('items')->firstOrFail();
        expect($line->items->firstWhere('code', 'HRS')->amount)->toBe(8 * 2_000)->and($line->items->firstWhere('code', 'OT'))->toBeNull();
    });
});
