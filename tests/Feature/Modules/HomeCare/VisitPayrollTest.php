<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantFeature;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\PayGroup;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Services\PayrollRunService;
use App\Services\ModuleManager;
use Carbon\CarbonImmutable;

require_once __DIR__.'/HomeCareTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

function visitPayFixture(?int $overtimeAfterHours = null, string $basis = 'visit_hours'): array
{
    [$user, $tenant] = createHomeCareContext();
    TenantFeature::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'module-payroll', 'enabled' => true, 'meta' => ['source' => 'complimentary']]);
    app(ModuleManager::class)->enableForTenant('payroll', $tenant);
    scheduleSetup($tenant);
    $group = PayGroup::query()->create([
        'tenant_id' => $tenant->id, 'name' => 'Visit staff', 'currency' => 'GHS', 'rule_pack' => 'manual', 'basis' => $basis,
        'overtime_after_minutes' => $overtimeAfterHours === null ? null : $overtimeAfterHours * 60, 'overtime_rate' => 15000, 'separate_approver' => false, 'is_active' => true,
    ]);
    $employee = visitPayEmployee($tenant, $group);

    return [$user, $tenant, $group, $employee, activeHomeCareClient($tenant)];
}

function visitPayEmployee(Tenant $tenant, PayGroup $group, ?int $rate = 2_000): Employee
{
    $employee = readyCaregiver($tenant);
    PayProfile::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'pay_group_id' => $group->id, 'basic_override' => null, 'hourly_rate' => $rate, 'is_payable' => true]);

    return $employee;
}

function paidVisit(Tenant $tenant, HcClient $client, Employee $employee, string $date, string $time, int $minutes, string $review = HcVisit::REVIEW_AUTO): HcVisit
{
    return visitOn($tenant, $client, CarbonImmutable::parse($date), $time, $minutes, [
        'status' => HcVisit::ASSIGNED, 'employee_id' => $employee->id, 'review_status' => $review, 'approved_minutes' => $minutes, 'outcome' => HcVisit::OUTCOME_COMPLETED,
    ]);
}

function calculatedLine(PayGroup $group): App\Modules\Payroll\Models\RunLine
{
    return app(PayrollRunService::class)->calculate(novemberRun($group))->lines()->with('items')->firstOrFail();
}

describe('Paying approved visit hours', function (): void {
    test('approved minutes inside the period are paid at the hourly rate', function (): void {
        [, $tenant, $group, $employee, $client] = visitPayFixture();
        paidVisit($tenant, $client, $employee, '2026-11-03', '09:00', 60);
        paidVisit($tenant, $client, $employee, '2026-11-04', '09:00', 90, HcVisit::REVIEW_APPROVED);
        paidVisit($tenant, $client, $employee, '2026-11-05', '09:00', 45, HcVisit::REVIEW_ADJUSTED);

        $line = calculatedLine($group);

        expect($line->gross)->toBe(intdiv(195 * 2_000 + 30, 60))->and($line->items->firstWhere('code', 'HRS')->name)->toBe('Regular hours (3.25 h)')->and($line->warning)->toBeNull();
    });

    test('visits under review, rejected or cancelled are not paid, and the officer is told about those under review', function (): void {
        [, $tenant, $group, $employee, $client] = visitPayFixture();
        paidVisit($tenant, $client, $employee, '2026-11-03', '09:00', 60);
        paidVisit($tenant, $client, $employee, '2026-11-04', '09:00', 60, HcVisit::REVIEW_NEEDS);
        paidVisit($tenant, $client, $employee, '2026-11-05', '09:00', 60, HcVisit::REVIEW_REJECTED)->update(['approved_minutes' => 0]);
        paidVisit($tenant, $client, $employee, '2026-11-06', '09:00', 60)->update(['status' => HcVisit::CANCELLED]);

        $line = calculatedLine($group);

        expect($line->gross)->toBe(2_000)->and($line->warning)->toContain('1 visit(s) awaiting review are not paid yet.');
    });

    test('an employee with no hourly rate is flagged and earns nothing', function (): void {
        [, $tenant, $group, $employee, $client] = visitPayFixture();
        PayProfile::query()->where('employee_id', $employee->id)->update(['hourly_rate' => null]);
        paidVisit($tenant, $client, $employee, '2026-11-03', '09:00', 60);

        $line = calculatedLine($group);

        expect($line->gross)->toBe(0)->and($line->warning)->toContain('No hourly rate is set for this employee.');
    });

    test('hours beyond the weekly threshold are paid as overtime at the group rate', function (): void {
        [, $tenant, $group, $employee, $client] = visitPayFixture(overtimeAfterHours: 40);
        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $date) {
            paidVisit($tenant, $client, $employee, $date, '09:00', 540);
        }

        $line = calculatedLine($group);

        expect($line->items->firstWhere('code', 'HRS')->amount)->toBe(40 * 2_000)->and($line->items->firstWhere('code', 'OT')->amount)->toBe(5 * 3_000);
    });

    test('a week split across two periods counts the earlier days towards the threshold', function (): void {
        [, $tenant, $group, $employee, $client] = visitPayFixture(overtimeAfterHours: 40);
        foreach (['2026-10-26', '2026-10-27', '2026-10-28', '2026-10-29', '2026-10-30'] as $date) {
            paidVisit($tenant, $client, $employee, $date, '09:00', 480);
        }
        paidVisit($tenant, $client, $employee, '2026-11-01', '10:00', 300);

        $line = calculatedLine($group);

        expect($line->items->firstWhere('code', 'HRS'))->toBeNull()->and($line->items->firstWhere('code', 'OT')->amount)->toBe(5 * 3_000);
    });

    test('the date a visit counts on is its local start date', function (): void {
        [, $tenant, $group, $employee, $client] = visitPayFixture();
        paidVisit($tenant, $client, $employee, '2026-11-30', '23:30', 30);
        paidVisit($tenant, $client, $employee, '2026-12-01', '00:30', 60);
        paidVisit($tenant, $client, $employee, '2026-10-31', '23:30', 60);

        expect(calculatedLine($group)->gross)->toBe(intdiv(30 * 2_000 + 30, 60));
    });

    test('other groups and other people are unaffected', function (): void {
        [, $tenant, $group, $employee, $client] = visitPayFixture();
        $colleague = visitPayEmployee($tenant, $group);
        paidVisit($tenant, $client, $employee, '2026-11-03', '09:00', 60);
        paidVisit($tenant, $client, $colleague, '2026-11-03', '10:30', 120);

        $lines = app(PayrollRunService::class)->calculate(novemberRun($group))->lines()->get()->keyBy('employee_id');
        expect($lines[$employee->id]->gross)->toBe(2_000)->and($lines[$colleague->id]->gross)->toBe(4_000);

        foreach (['salaried', 'hourly'] as $basis) {
            [, $other, $otherGroup, $otherEmployee, $otherClient] = visitPayFixture(basis: $basis);
            paidVisit($other, $otherClient, $otherEmployee, '2026-11-03', '09:00', 60);
            expect(calculatedLine($otherGroup)->gross)->toBe(0);
        }
    });
});
