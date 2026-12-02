<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\HrmsCore\Models\Salary\EmployeeAllowance;
use App\Modules\Payroll\Models\Adjustment;
use App\Modules\Payroll\Models\EmployeeItem;
use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\RulePacks\PackContext;
use App\Modules\Payroll\RulePacks\RulePack;
use App\Modules\Payroll\Support\LineItem;
use App\Modules\Payroll\Support\Money;
use App\Modules\Payroll\Support\PayInput;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Works out one employee's payslip for one run. Earnings first, then deductions and employer contributions
 * against the bases those earnings create, then whatever the country rule pack adds.
 */
final class PayslipCalculator
{
    /**
     * @param  Collection<int, PayItem>  $autoItems  Active items that apply to everyone in the pay group.
     * @param  Collection<int, EmployeeItem>  $assigned  This employee's own item assignments.
     * @param  Collection<int, Adjustment>  $adjustments  This employee's one-off adjustments in this run.
     * @param  list<PayInput>  $inputs  Earnings from outside payroll, such as timesheet hours.
     * @return array{items: list<LineItem>, gross: int, deductions: int, net: int, employer: int, warning: string|null}
     */
    public function calculate(PayrollRun $run, Employee $employee, PayProfile $profile, RulePack $pack, Collection $autoItems, Collection $assigned, Collection $adjustments, array $inputs = []): array
    {
        $items = [];
        $warnings = [];
        $basic = 0;

        if ($run->kind === PayrollRun::REGULAR) {
            $basic = $run->group->basis === 'salaried' ? ($profile->basic_override ?? Money::fromDecimal($employee->getBaseSalary())) : 0;
            if ($basic > 0) {
                $items[] = new LineItem('BASIC', 'Basic pay', PayItem::EARNING, 'basic', $basic, taxable: true, pensionable: true);
            }
            array_push($items, ...$this->allowances($employee, $run->period_start, $run->period_end));
            foreach ($inputs as $input) {
                array_push($items, ...$input->items);
                array_push($warnings, ...$input->warnings);
            }
        }

        $assignedByItem = $assigned->keyBy('item_id');
        $itemsToApply = $run->kind === PayrollRun::REGULAR
            ? $autoItems->reject(fn (PayItem $item): bool => $assignedByItem->has($item->id))->values()
            : collect();
        $assignedItems = $run->kind === PayrollRun::REGULAR ? $assigned->filter(fn (EmployeeItem $row): bool => $this->isEffective($row, $run))->values() : collect();

        foreach ($adjustments->where('kind', PayItem::EARNING) as $adjustment) {
            $items[] = new LineItem('ADJ', $adjustment->name, PayItem::EARNING, 'adjustment', $adjustment->amount, taxable: $adjustment->is_taxable);
        }
        foreach ($itemsToApply->where('kind', PayItem::EARNING) as $item) {
            $items[] = $this->fromItem($item, null, $basic, 0, 0, 0);
        }
        foreach ($assignedItems as $row) {
            if ($row->item?->kind === PayItem::EARNING && $row->item->is_active) {
                $items[] = $this->fromItem($row->item, $row->value, $basic, 0, 0, 0);
            }
        }

        $earnings = array_values(array_filter($items, fn (LineItem $line): bool => $line->kind === PayItem::EARNING));
        $gross = array_sum(array_map(fn (LineItem $line): int => $line->amount, $earnings));
        $taxable = array_sum(array_map(fn (LineItem $line): int => $line->taxable ? $line->amount : 0, $earnings));
        $pensionable = array_sum(array_map(fn (LineItem $line): int => $line->pensionable ? $line->amount : 0, $earnings));

        if ($pack->appliesDeductions()) {
            foreach ($itemsToApply->where('kind', '!=', PayItem::EARNING) as $item) {
                $items[] = $this->fromItem($item, null, $basic, $gross, $taxable, $pensionable);
            }
            foreach ($assignedItems as $row) {
                if ($row->item !== null && $row->item->is_active && $row->item->kind !== PayItem::EARNING) {
                    $items[] = $this->fromItem($row->item, $row->value, $basic, $gross, $taxable, $pensionable);
                }
            }
            foreach ($adjustments->where('kind', PayItem::DEDUCTION) as $adjustment) {
                $items[] = new LineItem('ADJ', $adjustment->name, PayItem::DEDUCTION, 'adjustment', $adjustment->amount);
            }
            if ($run->kind === PayrollRun::REGULAR) {
                array_push($items, ...$pack->lines(new PackContext($basic, $gross, $taxable, $pensionable, $run->period_start, $run->period_end, $run->currency, $run->tenant_id)));
            }
        }

        $deductions = $this->sum($items, PayItem::DEDUCTION);
        $employer = $this->sum($items, PayItem::EMPLOYER);
        $net = $gross - $deductions;

        return [
            'items' => $items, 'gross' => $gross, 'deductions' => $deductions, 'net' => $net, 'employer' => $employer,
            'warning' => $this->warning($net, $gross, $run, $warnings),
        ];
    }

    /** @param list<string> $warnings */
    private function warning(int $net, int $gross, PayrollRun $run, array $warnings): ?string
    {
        if ($net < 0) {
            array_unshift($warnings, $run->kind === PayrollRun::ADJUSTMENT ? 'Net is negative: recover this from future pay.' : 'Net pay is negative.');
        } elseif ($gross === 0) {
            array_unshift($warnings, 'No pay for this period.');
        }

        return $warnings === [] ? null : implode(' ', $warnings);
    }

    /** @return list<LineItem> */
    private function allowances(Employee $employee, CarbonInterface $start, CarbonInterface $end): array
    {
        $lines = [];
        $rows = EmployeeAllowance::query()
            ->where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)->where('is_active', true)
            ->whereDate('effective_from', '<=', $end->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $start->toDateString()))
            ->with('allowance.allowanceType')->get();

        foreach ($rows as $row) {
            $allowance = $row->allowance;
            if ($allowance === null) {
                continue;
            }
            $amount = Money::fromDecimal($row->getEffectiveAmount());
            $amount = match ($allowance->frequency) {
                'annual' => intdiv($amount + 6, 12),
                'one-time' => $row->effective_from->between($start->copy()->startOfDay(), $end->copy()->endOfDay()) ? $amount : 0,
                default => $amount,
            };
            if ($amount > 0) {
                $lines[] = new LineItem('ALW', $allowance->name, PayItem::EARNING, 'allowance', $amount, taxable: $allowance->isTaxable());
            }
        }

        return $lines;
    }

    private function fromItem(PayItem $item, ?int $override, int $basic, int $gross, int $taxable, int $pensionable): LineItem
    {
        $value = $override ?? $item->value;
        $amount = $item->calc === PayItem::CALC_PERCENT
            ? Money::percent(match ($item->base) {
                'gross' => $gross, 'taxable' => $taxable, 'pensionable' => $pensionable, default => $basic,
            }, $value)
            : $value;

        return new LineItem($item->code, $item->name, $item->kind, 'item', $amount, taxable: $item->is_taxable, pensionable: $item->is_pensionable);
    }

    private function isEffective(EmployeeItem $row, PayrollRun $run): bool
    {
        return ($row->effective_from === null || $row->effective_from->lte($run->period_end))
            && ($row->effective_to === null || $row->effective_to->gte($run->period_start));
    }

    /** @param list<LineItem> $items */
    private function sum(array $items, string $kind): int
    {
        return array_sum(array_map(fn (LineItem $line): int => $line->kind === $kind ? $line->amount : 0, $items));
    }
}
