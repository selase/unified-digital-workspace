<?php

declare(strict_types=1);

namespace App\Modules\Payroll\RulePacks;

use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Models\PayrollContributionRule;
use App\Modules\Payroll\Models\PayrollTaxBand;
use App\Modules\Payroll\Models\PayrollTaxTable;
use App\Modules\Payroll\Support\LineItem;
use Carbon\CarbonInterface;
use DomainException;

/**
 * Tax and contributions from tables the organisation maintains itself in Payroll setup, so any country's flat or progressive rules can be
 * entered without a code change. It applies whichever tax table and contribution rules are in force on the first day of the pay period.
 */
final class CustomRulePack implements RulePack
{
    public function key(): string
    {
        return 'custom';
    }

    public function label(): string
    {
        return 'Custom tax and contribution tables';
    }

    public function description(): string
    {
        return 'Uses the income tax table and contribution rules you enter in Payroll setup, each with a start date. If you have tax tables but none is in force for a pay period, the run is refused rather than left untaxed.';
    }

    public function appliesDeductions(): bool
    {
        return true;
    }

    /** @throws DomainException when the period does not fit the tax table in force, or no table covers it */
    public function lines(PackContext $context): array
    {
        $tenantId = (string) $context->tenantId;
        $on = $context->periodStart->toDateString();
        $lines = [];
        $preTax = 0;

        $rules = PayrollContributionRule::query()->where('tenant_id', $tenantId)->where('is_active', true)->whereDate('effective_from', '<=', $on)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $on))->orderBy('party')->orderBy('code')->get();

        foreach ($rules as $rule) {
            $base = min($this->base($rule->base, $context), $rule->ceiling ?? PHP_INT_MAX);
            $amount = intdiv(max(0, $base) * $rule->rate_bp + 5_000, 10_000);
            if ($amount <= 0) {
                continue;
            }
            if ($rule->party === 'employee') {
                $preTax += $rule->pre_tax ? $amount : 0;
                $lines[] = new LineItem($rule->code, $rule->name, PayItem::DEDUCTION, 'pack:custom', $amount);
            } else {
                $lines[] = new LineItem($rule->code, $rule->name, PayItem::EMPLOYER, 'pack:custom', $amount);
            }
        }

        $table = $this->table($tenantId, $on);
        if ($table instanceof PayrollTaxTable) {
            $this->assertPeriod($table, $context->periodStart, $context->periodEnd);
            $tax = $this->tax($table, max(0, $context->taxable - $preTax));
            if ($tax > 0) {
                $lines[] = new LineItem($table->code, $table->name, PayItem::DEDUCTION, 'pack:custom', $tax);
            }
        }

        return $lines;
    }

    /** Tax in minor units on chargeable pay. Each band's share is added up unrounded and rounded once, so no band loses a fraction. */
    public function tax(PayrollTaxTable $table, int $chargeable): int
    {
        $remaining = $chargeable;
        $numerator = 0;
        foreach ($table->bands as $band) {
            /** @var PayrollTaxBand $band */
            $part = $band->width === null ? $remaining : min($remaining, $band->width);
            $numerator += $part * $band->rate_bp;
            $remaining -= $part;
            if ($remaining <= 0) {
                break;
            }
        }

        return intdiv($numerator + 5_000, 10_000);
    }

    private function table(string $tenantId, string $on): ?PayrollTaxTable
    {
        $tables = PayrollTaxTable::query()->where('tenant_id', $tenantId)->where('is_active', true);
        if (! (clone $tables)->exists()) {
            return null;
        }

        return (clone $tables)->whereDate('effective_from', '<=', $on)->orderByDesc('effective_from')->orderByDesc('id')->with('bands')->first()
            ?? throw new DomainException('No tax table is in force for pay periods starting on '.$on.'. Add one in Payroll setup, or switch off the tax tables.');
    }

    private function assertPeriod(PayrollTaxTable $table, CarbonInterface $start, CarbonInterface $end): void
    {
        $days = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;
        $fits = match ($table->period) {
            'month' => $start->format('Y-m') === $end->format('Y-m'),
            'fortnight' => $days === 14,
            'week' => $days === 7,
            default => false,
        };
        if (! $fits) {
            throw new DomainException('The tax table "'.$table->name.'" works over a '.mb_strtolower(PayrollTaxTable::PERIODS[$table->period] ?? $table->period).'. This run covers '.$days.' days.');
        }
    }

    private function base(string $base, PackContext $context): int
    {
        return match ($base) {
            'basic' => $context->basic,
            'gross' => $context->gross,
            'taxable' => $context->taxable,
            default => $context->pensionable,
        };
    }
}
