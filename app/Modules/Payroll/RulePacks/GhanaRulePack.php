<?php

declare(strict_types=1);

namespace App\Modules\Payroll\RulePacks;

use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Support\LineItem;
use DomainException;

/**
 * Ghana: pay-as-you-earn (PAYE) for resident employees and SSNIT pension contributions. Every rate is data below, with where it
 * came from, so a change in the law is a change to this table and not to the engine.
 *
 * Sources checked on 2 December 2026:
 *  - PAYE bands: Ghana Revenue Authority, https://gra.gov.gh/domestic-tax/tax-types/paye/ (monthly table for the 2026 year of assessment,
 *    effective 1 September 2026, Income Tax (Amendment) Act, 2026 (Act 1178)). Read from the GRA page itself.
 *  - Employee SSNIT 5.5% of basic salary deducted before PAYE: stated on the same GRA page.
 *  - Employer 13%, and the split of the 18.5% total into 13.5% Tier 1 and 5% Tier 2: from payroll guides only, not from SSNIT, whose
 *    site could not be read. To be confirmed by an accountant.
 *  - Maximum insurable earnings GHS 69,000 a month from 1 January 2026: an SSNIT communiqué quoted by a news report.
 *
 * Not covered, and taxed as ordinary pay instead: the 5% and 10% overtime concession for junior staff, the 5% bonus concession, non-resident
 * employees (20%), casual workers (5%), voluntary Tier 3 relief and the SSNIT minimum insurable earnings.
 */
final class GhanaRulePack implements RulePack
{
    /** Monthly band widths in pesewas with the rate in basis points, from the GRA table effective 1 September 2026. The last band has no upper limit. */
    public const BANDS_FROM_2026_09 = [[58_800, 0], [8_000, 500], [10_000, 1_000], [290_000, 1_750], [1_600_000, 2_500], [3_033_200, 3_000], [null, 3_500]];

    public const TABLE_EFFECTIVE_FROM = '2026-09-01';

    /** Employee and employer SSNIT rates in basis points, and the monthly maximum insurable earnings in pesewas (from 1 January 2026). */
    public const SSNIT_EMPLOYEE_BP = 550;

    public const SSNIT_EMPLOYER_BP = 1_300;

    public const MAX_INSURABLE_EARNINGS = 6_900_000;

    public function key(): string
    {
        return 'gh';
    }

    public function label(): string
    {
        return 'Ghana (PAYE and SSNIT)';
    }

    public function description(): string
    {
        return 'Calculates resident PAYE from the Ghana Revenue Authority monthly table effective 1 September 2026, and SSNIT pension (5.5% employee, 13% employer, on pensionable pay up to GHS 69,000 a month). '
            .'Runs for earlier months are refused. Overtime and bonus concessions, non-residents and casual workers are not applied. Have your accountant confirm the rates before relying on them.';
    }

    public function appliesDeductions(): bool
    {
        return true;
    }

    /** @throws DomainException when the period is outside the rates this pack holds */
    public function lines(PackContext $context): array
    {
        if ($context->periodStart->format('Y-m') !== $context->periodEnd->format('Y-m')) {
            throw new DomainException('The Ghana tax tables are monthly. Run payroll for one calendar month at a time.');
        }
        if ($context->periodStart->toDateString() < self::TABLE_EFFECTIVE_FROM) {
            throw new DomainException('The Ghana tax tables held here start on 1 September 2026. Pay for earlier months must be calculated another way.');
        }

        $insurable = min(max(0, $context->pensionable), self::MAX_INSURABLE_EARNINGS);
        $employee = $this->share($insurable, self::SSNIT_EMPLOYEE_BP);
        $employer = $this->share($insurable, self::SSNIT_EMPLOYER_BP);
        $paye = $this->paye(max(0, $context->taxable - $employee));

        $lines = [];
        if ($employee > 0) {
            $lines[] = new LineItem('SSNIT', 'SSNIT pension (5.5%)', PayItem::DEDUCTION, 'pack:gh', $employee);
        }
        if ($paye > 0) {
            $lines[] = new LineItem('PAYE', 'PAYE income tax', PayItem::DEDUCTION, 'pack:gh', $paye);
        }
        if ($employer > 0) {
            $lines[] = new LineItem('SSNIT-ER', 'Employer SSNIT contribution (13%)', PayItem::EMPLOYER, 'pack:gh', $employer);
        }

        return $lines;
    }

    /** Monthly PAYE in pesewas on chargeable income, with the rounding done once at the end so band fractions are not rounded separately. */
    public function paye(int $chargeable): int
    {
        $remaining = $chargeable;
        $numerator = 0;
        foreach (self::BANDS_FROM_2026_09 as [$width, $rate]) {
            $part = $width === null ? $remaining : min($remaining, $width);
            $numerator += $part * $rate;
            $remaining -= $part;
            if ($remaining <= 0) {
                break;
            }
        }

        return intdiv($numerator + 5_000, 10_000);
    }

    private function share(int $amount, int $basisPoints): int
    {
        return intdiv($amount * $basisPoints + 5_000, 10_000);
    }
}
