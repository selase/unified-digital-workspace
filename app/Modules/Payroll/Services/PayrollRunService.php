<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\Adjustment;
use App\Modules\Payroll\Models\EmployeeItem;
use App\Modules\Payroll\Models\PayGroup;
use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Models\RunEvent;
use App\Modules\Payroll\Models\RunLine;
use App\Modules\Payroll\Models\RunLineItem;
use App\Modules\Payroll\RulePacks\RulePackRegistry;
use App\Modules\Payroll\Support\LineItem;
use App\Modules\Payroll\Support\PayInputProvider;
use Carbon\CarbonInterface;
use Closure;
use DomainException;
use Illuminate\Container\Attributes\Tag;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs payroll through its lifecycle. A run is only editable while draft or calculated; once approved
 * and locked it is a record, and corrections go in an adjustment run that references it.
 */
final class PayrollRunService
{
    /** @param iterable<PayInputProvider> $inputProviders */
    public function __construct(
        private readonly PayslipCalculator $calculator,
        private readonly RulePackRegistry $packs,
        private readonly PayrollLedger $ledger,
        #[Tag('payroll.pay-inputs')] private readonly iterable $inputProviders = [],
    ) {}

    public function create(PayGroup $group, CarbonInterface $start, CarbonInterface $end, CarbonInterface $payDate, ?string $actor = null): PayrollRun
    {
        if ($end->lt($start)) {
            throw new DomainException('The period must end on or after it starts.');
        }
        $overlap = PayrollRun::query()->where('tenant_id', $group->tenant_id)->where('pay_group_id', $group->id)
            ->where('kind', PayrollRun::REGULAR)->where('status', '!=', PayrollRun::CANCELLED)
            ->whereDate('period_start', '<=', $end->toDateString())->whereDate('period_end', '>=', $start->toDateString())->exists();
        if ($overlap) {
            throw new DomainException('This pay group already has a payroll run that overlaps those dates. Cancel it first, or raise an adjustment run.');
        }

        return $this->open($group, $start, $end, $payDate, PayrollRun::REGULAR, null, $actor);
    }

    public function createAdjustmentRun(PayrollRun $original, CarbonInterface $payDate, ?string $actor = null): PayrollRun
    {
        if (! in_array($original->status, [PayrollRun::LOCKED, PayrollRun::PAID], true) || $original->kind !== PayrollRun::REGULAR) {
            throw new DomainException('Only a locked or paid regular run can be corrected with an adjustment run.');
        }

        return $this->open($original->group, $original->period_start, $original->period_end, $payDate, PayrollRun::ADJUSTMENT, $original->id, $actor);
    }

    public function calculate(PayrollRun $run, ?string $actor = null): PayrollRun
    {
        $this->assertEditable($run);

        return DB::transaction(function () use ($run, $actor): PayrollRun {
            $oldLines = RunLine::query()->where('run_id', $run->id)->pluck('id');
            RunLineItem::query()->whereIn('line_id', $oldLines)->delete();
            RunLine::query()->where('run_id', $run->id)->delete();

            $computed = $this->compute($run);
            $totals = ['gross' => 0, 'deductions' => 0, 'net' => 0, 'employer' => 0];
            foreach ($computed as $row) {
                $employee = $row['employee'];
                $result = $row['result'];
                $line = RunLine::query()->create([
                    'tenant_id' => $run->tenant_id, 'run_id' => $run->id, 'employee_id' => $employee->id,
                    'employee_name' => mb_trim($employee->first_name.' '.$employee->last_name), 'employee_staff_id' => $employee->employee_staff_id,
                    'gross' => $result['gross'], 'deductions' => $result['deductions'], 'net' => $result['net'], 'employer' => $result['employer'], 'warning' => $result['warning'],
                ]);
                foreach ($result['items'] as $item) {
                    RunLineItem::query()->create([
                        'line_id' => $line->id, 'code' => $item->code, 'name' => $item->name, 'kind' => $item->kind, 'source' => $item->source,
                        'amount' => $item->amount, 'is_taxable' => $item->taxable, 'is_pensionable' => $item->pensionable, 'minutes' => $item->minutes,
                    ]);
                }
                foreach ($totals as $key => $value) {
                    $totals[$key] = $value + $result[$key];
                }
            }

            $run->update([
                'status' => PayrollRun::CALCULATED, 'total_gross' => $totals['gross'], 'total_deductions' => $totals['deductions'],
                'total_net' => $totals['net'], 'total_employer' => $totals['employer'], 'calculated_by' => $actor, 'calculated_at' => now(),
            ]);
            $this->log($run, $actor, 'calculated', count($computed).' employee(s)');

            return $run->refresh();
        });
    }

    public function addAdjustment(PayrollRun $run, int $employeeId, string $name, string $kind, int $amount, bool $taxable, ?string $actor = null): Adjustment
    {
        $this->assertEditable($run);
        if (! in_array($kind, [PayItem::EARNING, PayItem::DEDUCTION], true) || $amount <= 0) {
            throw new DomainException('An adjustment must be an earning or a deduction with an amount above zero.');
        }
        $profile = PayProfile::query()->where('tenant_id', $run->tenant_id)->where('pay_group_id', $run->pay_group_id)->where('employee_id', $employeeId)->with('employee')->first();
        if ($profile === null) {
            throw new DomainException('That employee is not in this run\'s pay group.');
        }
        if (! $profile->is_payable || $profile->employee === null || ! $profile->employee->is_active) {
            throw new DomainException('That employee is not active and payable, so a payslip line cannot be produced for them.');
        }

        $adjustment = Adjustment::query()->create([
            'tenant_id' => $run->tenant_id, 'run_id' => $run->id, 'employee_id' => $employeeId, 'name' => $name,
            'kind' => $kind, 'amount' => $amount, 'is_taxable' => $taxable, 'created_by' => $actor,
        ]);
        $this->markStale($run, $actor, 'adjustment added: '.$name);

        return $adjustment;
    }

    public function removeAdjustment(PayrollRun $run, Adjustment $adjustment, ?string $actor = null): void
    {
        $this->assertEditable($run);
        if ($adjustment->run_id !== $run->id) {
            throw new DomainException('That adjustment belongs to another run.');
        }
        $adjustment->delete();
        $this->markStale($run, $actor, 'adjustment removed: '.$adjustment->name);
    }

    public function approve(PayrollRun $run, ?string $actor = null): PayrollRun
    {
        if ($run->status !== PayrollRun::CALCULATED) {
            throw new DomainException('Only a calculated run can be approved. Recalculate it first if you changed anything.');
        }
        if ($run->group->separate_approver && $actor !== null && $actor === $run->calculated_by) {
            throw new DomainException('This pay group needs a different person to approve the run than the one who calculated it.');
        }
        if (! $run->lines()->exists()) {
            throw new DomainException('The run has no employees to pay.');
        }
        if ($run->kind === PayrollRun::REGULAR && $run->lines()->where('net', '<', 0)->exists()) {
            throw new DomainException('Fix the employees with negative net pay before approving.');
        }
        if ($this->isStale($run)) {
            throw new DomainException('Pay data has changed since this run was calculated. Recalculate it, then approve.');
        }

        return $this->advance($run, ['status' => PayrollRun::APPROVED, 'approved_by' => $actor, 'approved_at' => now()], $actor, 'approved');
    }

    public function lock(PayrollRun $run, ?string $actor = null): PayrollRun
    {
        $this->assertStatus($run, PayrollRun::APPROVED, 'lock');

        $run = $this->advance($run, ['status' => PayrollRun::LOCKED, 'locked_at' => now()], $actor, 'locked');

        return $this->postWhenReady($run, $actor, fn (PayrollRun $row): PayrollRun => $this->ledger->postPay($row, $actor), 'ledger posted');
    }

    public function markPaid(PayrollRun $run, ?string $actor = null): PayrollRun
    {
        $this->assertStatus($run, PayrollRun::LOCKED, 'mark as paid');

        $run = $this->advance($run, ['status' => PayrollRun::PAID, 'paid_at' => now()], $actor, 'paid');
        $this->announcePayslips($run);

        return $run->journal_id === null ? $run : $this->postWhenReady($run, $actor, fn (PayrollRun $row): PayrollRun => $this->ledger->postPayment($row, $actor), 'payment posted');
    }

    public function cancel(PayrollRun $run, ?string $actor = null): PayrollRun
    {
        $this->assertEditable($run);

        return $this->advance($run, ['status' => PayrollRun::CANCELLED], $actor, 'cancelled');
    }

    /** Emails the payslips as paid. A mail problem is reported but never stops a run from being marked paid. */
    private function announcePayslips(PayrollRun $run): void
    {
        try {
            app(PayslipNotifier::class)->notifyRun($run);
        } catch (Throwable $error) {
            report($error);
        }
    }

    /**
     * Works out every payslip for the run from the pay data as it is now, without saving anything.
     *
     * @return list<array{employee: Employee, result: array{items: list<LineItem>, gross: int, deductions: int, net: int, employer: int, warning: string|null}}>
     */
    private function compute(PayrollRun $run): array
    {
        $group = $run->group;
        $pack = $this->packs->get($run->rule_pack);
        $adjustments = Adjustment::query()->where('run_id', $run->id)->get()->groupBy('employee_id');
        $autoItems = PayItem::query()->where('tenant_id', $run->tenant_id)->where('is_active', true)->where('auto_apply', true)
            ->where(fn ($query) => $query->whereNull('pay_group_id')->orWhere('pay_group_id', $group->id))->orderBy('id')->get();

        $profiles = PayProfile::query()->where('tenant_id', $run->tenant_id)->where('pay_group_id', $group->id)->where('is_payable', true)
            ->with(['employee.salaryStep.salaryLevel'])->get()
            ->filter(fn (PayProfile $profile): bool => $profile->employee !== null && $profile->employee->is_active);
        if ($run->kind === PayrollRun::ADJUSTMENT) {
            $profiles = $profiles->filter(fn (PayProfile $profile): bool => $adjustments->has($profile->employee_id));
        }
        $assigned = EmployeeItem::query()->where('tenant_id', $run->tenant_id)->whereIn('employee_id', $profiles->pluck('employee_id'))->with('item')->get()->groupBy('employee_id');

        $computed = [];
        foreach ($profiles as $profile) {
            $employee = $profile->employee;
            $inputs = [];
            foreach ($this->inputProviders as $provider) {
                $inputs[] = $provider->inputFor($run, $employee, $profile);
            }
            $computed[] = [
                'employee' => $employee,
                'result' => $this->calculator->calculate($run, $employee, $profile, $pack, $autoItems, $assigned->get($employee->id, collect()), $adjustments->get($employee->id, collect()), $inputs),
            ];
        }

        return $computed;
    }

    /** True when the saved figures no longer match what the pay data produces now. */
    private function isStale(PayrollRun $run): bool
    {
        $saved = RunLine::query()->where('run_id', $run->id)->get()->keyBy('employee_id');
        $computed = collect($this->compute($run))->keyBy(fn (array $row): int => $row['employee']->id);
        if ($saved->keys()->sort()->values()->all() !== $computed->keys()->sort()->values()->all()) {
            return true;
        }

        return $computed->contains(function (array $row, int $employeeId) use ($saved): bool {
            $line = $saved->get($employeeId);

            return $line->gross !== $row['result']['gross'] || $line->deductions !== $row['result']['deductions']
                || $line->net !== $row['result']['net'] || $line->employer !== $row['result']['employer'];
        });
    }

    /**
     * Posts to the ledger when Finance is on and every account is chosen. A ledger problem never undoes the
     * payroll step that triggered it: the run stays as it is and can be posted by hand.
     *
     * @param  Closure(PayrollRun): PayrollRun  $post
     */
    private function postWhenReady(PayrollRun $run, ?string $actor, Closure $post, string $action): PayrollRun
    {
        if (! $this->ledger->isAvailable($run->tenant_id) || ! $this->ledger->settings($run->tenant_id)->isComplete()) {
            return $run;
        }

        try {
            $posted = $post($run);
            $this->log($posted, $actor, $action);

            return $posted;
        } catch (Throwable $error) {
            report($error);
            $this->log($run, $actor, 'ledger failed', mb_substr($error->getMessage(), 0, 200));

            return $run;
        }
    }

    private function open(PayGroup $group, CarbonInterface $start, CarbonInterface $end, CarbonInterface $payDate, string $kind, ?int $adjusts, ?string $actor): PayrollRun
    {
        $run = PayrollRun::query()->create([
            'tenant_id' => $group->tenant_id, 'pay_group_id' => $group->id, 'kind' => $kind, 'adjusts_run_id' => $adjusts,
            'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(), 'pay_date' => $payDate->toDateString(),
            'status' => PayrollRun::DRAFT, 'currency' => $group->currency, 'rule_pack' => $group->rule_pack, 'created_by' => $actor,
        ]);
        $this->log($run, $actor, 'created', $kind);

        return $run;
    }

    /** Pay or rules changed, so the figures on screen are out of date and the run must be calculated again. */
    private function markStale(PayrollRun $run, ?string $actor, string $detail): void
    {
        $run->update(['status' => PayrollRun::DRAFT]);
        $this->log($run, $actor, 'edited', $detail);
    }

    /** @param array<string, mixed> $attributes */
    private function advance(PayrollRun $run, array $attributes, ?string $actor, string $action): PayrollRun
    {
        $run->update($attributes);
        $this->log($run, $actor, $action);

        return $run->refresh();
    }

    private function assertEditable(PayrollRun $run): void
    {
        if (! $run->isEditable()) {
            throw new DomainException('A '.$run->status.' run cannot be changed. Raise an adjustment run to correct it.');
        }
    }

    private function assertStatus(PayrollRun $run, string $status, string $action): void
    {
        if ($run->status !== $status) {
            throw new DomainException('Only a '.$status.' run can be used to '.$action.'.');
        }
    }

    private function log(PayrollRun $run, ?string $actor, string $action, ?string $detail = null): void
    {
        RunEvent::query()->create(['tenant_id' => $run->tenant_id, 'run_id' => $run->id, 'actor_id' => $actor, 'action' => $action, 'detail' => $detail, 'created_at' => now()]);
    }
}
