<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Modules\HrmsCore\Models\Attendance\Timesheet;
use App\Modules\HrmsCore\Models\Attendance\TimesheetEntry;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Mail\PayslipReadyMail;
use App\Modules\Payroll\Models\PayGroup;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Models\PayrollSettings;
use App\Modules\Payroll\Models\RunLine;
use App\Modules\Payroll\Models\RunLineItem;
use App\Modules\Payroll\Services\PayrollRunService;
use App\Modules\Payroll\Services\PayslipNotifier;
use Illuminate\Support\Facades\Mail;

require_once __DIR__.'/PayrollTestHelpers.php';

const FULL_PAYROLL = ['payroll.view', 'payroll.manage', 'payroll.run', 'payroll.approve', 'payroll.payslips.own'];

function providerHourlyGroup(Tenant $tenant): PayGroup
{
    return PayGroup::query()->create([
        'tenant_id' => $tenant->id, 'name' => 'Hourly staff', 'currency' => 'GHS', 'rule_pack' => 'export_only', 'basis' => 'hourly',
        'overtime_after_minutes' => 40 * 60, 'overtime_rate' => 15000, 'separate_approver' => false, 'is_active' => true,
    ]);
}

function providerHourlyEmployee(Tenant $tenant, PayGroup $group, string $first = 'Abena', ?string $email = 'abena@example.test'): Employee
{
    $employee = paidEmployee($tenant, $group, basic: null);
    $employee->update(['first_name' => $first, 'last_name' => 'Owusu', 'email' => $email]);
    PayProfile::query()->where('employee_id', $employee->id)->update(['hourly_rate' => 2_000]);

    return $employee;
}

function providerWeek(Tenant $tenant, Employee $employee, string $weekStart, array $hours): void
{
    $sheet = Timesheet::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'week_start' => $weekStart, 'status' => 'approved', 'total_minutes' => array_sum($hours) * 60]);
    foreach ($hours as $date => $h) {
        TimesheetEntry::query()->create(['timesheet_id' => $sheet->id, 'work_date' => $date, 'minutes' => $h * 60]);
    }
}

function paidRun(PayGroup $group): PayrollRun
{
    $service = app(PayrollRunService::class);
    $run = $service->calculate(novemberRun($group));

    return $service->markPaid($service->lock($service->approve($run)));
}

describe('The export for an outside payroll provider', function (): void {
    test('it lists hours and each earning with gross pay, and leaves tax to the provider', function (): void {
        [$user, $tenant] = payrollUser(FULL_PAYROLL);
        $group = providerHourlyGroup($tenant);
        $employee = providerHourlyEmployee($tenant, $group, '=SUM(1)');
        providerWeek($tenant, $employee, '2026-11-02', ['2026-11-02' => 10, '2026-11-03' => 10, '2026-11-04' => 10, '2026-11-05' => 10, '2026-11-06' => 5]);
        $run = app(PayrollRunService::class)->calculate(novemberRun($group));
        app(PayrollRunService::class)->approve($run);

        $response = $this->actingAs($user)->get(route('payroll.runs.export.provider', $run->uuid))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $rows = array_map('str_getcsv', array_filter(explode("\n", $response->getContent())));

        expect($rows[0])->toBe(['Staff ID', 'Employee', 'Pay group', 'Period start', 'Period end', 'Pay date', 'Regular hours', 'Overtime hours', 'Regular hours (HRS)', 'Overtime (OT)', 'Gross pay', 'Currency'])
            ->and($rows[1][1])->toBe("'=SUM(1) Owusu")->and($rows[1][2])->toBe('Hourly staff')->and($rows[1][3])->toBe('2026-11-01')->and($rows[1][4])->toBe('2026-11-30')
            ->and($rows[1][6])->toBe('40.00')->and($rows[1][7])->toBe('5.00')->and($rows[1][8])->toBe('800.00')->and($rows[1][9])->toBe('150.00')->and($rows[1][10])->toBe('950.00')->and($rows[1][11])->toBe('GHS');
    });

    test('the hours behind hourly pay are kept on the payslip lines', function (): void {
        [, $tenant] = payrollUser(FULL_PAYROLL);
        $group = providerHourlyGroup($tenant);
        $employee = providerHourlyEmployee($tenant, $group);
        providerWeek($tenant, $employee, '2026-11-02', ['2026-11-02' => 10, '2026-11-03' => 10, '2026-11-04' => 10, '2026-11-05' => 10, '2026-11-06' => 5]);

        app(PayrollRunService::class)->calculate(novemberRun($group));

        expect(RunLineItem::query()->where('code', 'HRS')->value('minutes'))->toBe(2_400)->and(RunLineItem::query()->where('code', 'OT')->value('minutes'))->toBe(300);
    });

    test('a salaried run exports gross pay with no hours', function (): void {
        [$user, $tenant] = payrollUser(FULL_PAYROLL);
        $group = payGroup($tenant, 'Monthly staff', 'export_only');
        paidEmployee($tenant, $group, basic: 500_000);
        $run = app(PayrollRunService::class)->calculate(novemberRun($group));
        app(PayrollRunService::class)->approve($run);

        $rows = array_map('str_getcsv', array_filter(explode("\n", $this->actingAs($user)->get(route('payroll.runs.export.provider', $run->uuid))->getContent())));

        expect($rows[1][6])->toBe('0.00')->and($rows[1][7])->toBe('0.00')->and(end($rows[1]))->toBe('GHS')->and($rows[1][count($rows[1]) - 2])->toBe('5000.00');
    });

    test('it waits for approval and needs the approval permission', function (): void {
        [$user, $tenant] = payrollUser(FULL_PAYROLL);
        $group = payGroup($tenant, 'Monthly staff', 'export_only');
        paidEmployee($tenant, $group);
        $run = app(PayrollRunService::class)->calculate(novemberRun($group));

        $this->actingAs($user)->get(route('payroll.runs.export.provider', $run->uuid))->assertStatus(409);

        app(PayrollRunService::class)->approve($run);
        $user->revokePermissionTo('payroll.approve');
        $this->actingAs($user)->get(route('payroll.runs.export.provider', $run->uuid))->assertForbidden();
    });
});

describe('Payslip emails', function (): void {
    test('marking a run paid emails each employee once, with no amounts, and skips people with no email address', function (): void {
        Mail::fake();
        [, $tenant] = payrollUser(FULL_PAYROLL);
        $group = payGroup($tenant);
        $with = paidEmployee($tenant, $group);
        $with->update(['first_name' => 'Abena', 'email' => 'abena@example.test']);
        $without = paidEmployee($tenant, $group);
        $without->update(['email' => null]);

        $run = paidRun($group);

        Mail::assertSent(PayslipReadyMail::class, 1);
        Mail::assertSent(PayslipReadyMail::class, function (PayslipReadyMail $mail): bool {
            $html = $mail->render();

            return $mail->hasTo('abena@example.test') && str_contains($html, 'Nov') && str_contains($html, 'My payslips') && ! str_contains($html, '5,000') && ! str_contains($html, '5000');
        });
        expect(RunLine::query()->where('employee_id', $with->id)->value('payslip_emailed_at'))->not->toBeNull()
            ->and(RunLine::query()->where('employee_id', $without->id)->value('payslip_emailed_at'))->toBeNull()
            ->and(app(PayslipNotifier::class)->notifyRun($run))->toBe(0);
        Mail::assertSent(PayslipReadyMail::class, 1);
    });

    test('a mail problem never stops a run being marked paid, and the email can be sent again later', function (): void {
        [$user, $tenant] = payrollUser(FULL_PAYROLL);
        $group = payGroup($tenant);
        $employee = paidEmployee($tenant, $group);
        $employee->update(['email' => 'abena@example.test']);
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp is down'));

        $run = paidRun($group);

        expect($run->status)->toBe(PayrollRun::PAID)->and(RunLine::query()->value('payslip_emailed_at'))->toBeNull();

        Mail::swap(new Illuminate\Mail\MailManager(app()));
        Mail::fake();
        $this->actingAs($user)->post(route('payroll.runs.payslip-emails', $run->uuid))->assertSessionHas('success');
        Mail::assertSent(PayslipReadyMail::class, 1);
        $this->actingAs($user)->post(route('payroll.runs.payslip-emails', $run->uuid))->assertSessionHas('success');
        Mail::assertSent(PayslipReadyMail::class, 1);
    });

    test('they can be switched off, and the resend button refuses until a run is paid', function (): void {
        Mail::fake();
        [$user, $tenant] = payrollUser(FULL_PAYROLL);
        $group = payGroup($tenant);
        paidEmployee($tenant, $group)->update(['email' => 'abena@example.test']);

        $this->actingAs($user)->post(route('payroll.setup.payslip-emails'), ['email_payslips' => '0'])->assertSessionHas('success');
        expect(PayrollSettings::query()->where('tenant_id', $tenant->id)->value('email_payslips'))->toBeFalse();

        $run = paidRun($group);
        Mail::assertNothingSent();
        $this->actingAs($user)->post(route('payroll.runs.payslip-emails', $run->uuid))->assertSessionHas('error');

        $this->actingAs($user)->post(route('payroll.setup.payslip-emails'), ['email_payslips' => '1']);
        $this->actingAs($user)->post(route('payroll.runs.payslip-emails', $run->uuid))->assertSessionHas('success');
        Mail::assertSent(PayslipReadyMail::class, 1);

        $draft = novemberRun(payGroup($tenant, 'Other staff'));
        $this->actingAs($user)->post(route('payroll.runs.payslip-emails', $draft->uuid))->assertSessionHas('error');
    });

    test('the setup page shows the switch and the run page the resend button', function (): void {
        Mail::fake();
        [$user, $tenant] = payrollUser(FULL_PAYROLL);
        $group = payGroup($tenant);
        paidEmployee($tenant, $group)->update(['email' => null]);
        $run = paidRun($group);

        $this->actingAs($user)->get(route('payroll.setup.index'))->assertOk()->assertSee('Payslip emails')->assertSee('Email employees when their payslip is ready');
        $this->actingAs($user)->get(route('payroll.runs.show', $run->uuid))->assertOk()->assertSee('Send payslip emails')->assertSee('Download for an outside payroll provider');
    });
});

describe('Payslip PDF', function (): void {
    test('an employee can download their own payslip as a PDF, but not anyone else\'s', function (): void {
        Mail::fake();
        [$user, $tenant] = payrollUser(['payroll.payslips.own']);
        $group = payGroup($tenant);
        $mine = paidEmployee($tenant, $group);
        $mine->update(['user_id' => $user->id]);
        $theirs = paidEmployee($tenant, $group);
        $run = paidRun($group);
        $myLine = RunLine::query()->where('employee_id', $mine->id)->firstOrFail();
        $theirLine = RunLine::query()->where('employee_id', $theirs->id)->firstOrFail();

        $response = $this->actingAs($user)->get(route('payroll.payslips.pdf', [$run->uuid, $myLine->uuid]))->assertOk();
        expect($response->headers->get('Content-Type'))->toBe('application/pdf')->and($response->headers->get('Content-Disposition'))->toContain('Payslip-')->and(str_starts_with($response->getContent(), '%PDF'))->toBeTrue();
        $this->actingAs($user)->get(route('payroll.payslips.pdf', [$run->uuid, $theirLine->uuid]))->assertForbidden();
    });

    test('a payroll manager can download any payslip and the page links to it', function (): void {
        Mail::fake();
        [$user, $tenant] = payrollUser(FULL_PAYROLL);
        $group = payGroup($tenant);
        paidEmployee($tenant, $group);
        $run = paidRun($group);
        $line = RunLine::query()->firstOrFail();

        $this->actingAs($user)->get(route('payroll.payslips.pdf', [$run->uuid, $line->uuid]))->assertOk();
        $this->actingAs($user)->get(route('payroll.payslips.show', [$run->uuid, $line->uuid]))->assertOk()->assertSee('Download PDF');
    });

    test('an employee cannot download a payslip before the run is approved', function (): void {
        [$user, $tenant] = payrollUser(['payroll.payslips.own']);
        $group = payGroup($tenant);
        $mine = paidEmployee($tenant, $group);
        $mine->update(['user_id' => $user->id]);
        $run = app(PayrollRunService::class)->calculate(novemberRun($group));
        $line = RunLine::query()->where('employee_id', $mine->id)->firstOrFail();

        $this->actingAs($user)->get(route('payroll.payslips.pdf', [$run->uuid, $line->uuid]))->assertForbidden();
    });
});
