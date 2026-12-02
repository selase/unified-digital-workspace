<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Services;

use App\Modules\Payroll\Models\PayrollContributionRule;
use App\Modules\Payroll\Models\PayrollTaxBand;
use App\Modules\Payroll\Models\PayrollTaxTable;
use App\Modules\Payroll\RulePacks\GhanaRulePack;
use App\Modules\Payroll\Support\Money;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Keeps an organisation's own tax tables and contribution rules, and can start them from the Ghana figures. */
final class StatutoryTables
{
    /**
     * One band per line: an amount of pay and a rate, for example "588, 0" then "80, 5". The last line says "rest, 35" for everything above.
     *
     * @return list<array{0: int|null, 1: int}> width in minor units (null for the last band) and rate in basis points
     */
    public function parseBands(string $text): array
    {
        $lines = array_values(array_filter(array_map('mb_trim', preg_split('/\R/', $text) ?: []), fn (string $line): bool => $line !== ''));
        if ($lines === []) {
            throw new DomainException('Enter at least one band, one per line, for example "588, 0". End with a line such as "rest, 35".');
        }

        $bands = [];
        foreach ($lines as $index => $line) {
            $parts = array_map('mb_trim', preg_split('/[,;\t]+/', $line) ?: []);
            if (count($parts) !== 2) {
                throw new DomainException('Band '.($index + 1).' must look like "588, 0": an amount, a comma, then the rate.');
            }

            $isLast = $index === count($lines) - 1;
            $open = mb_strtolower($parts[0]) === 'rest';
            if ($open && ! $isLast) {
                throw new DomainException('"rest" can only be on the last line.');
            }
            if (! $open && ! is_numeric($parts[0])) {
                throw new DomainException('Band '.($index + 1).' needs an amount of pay (or "rest" on the last line).');
            }
            $rate = str_replace('%', '', $parts[1]);
            if (! is_numeric($rate) || (float) $rate < 0 || (float) $rate > 100) {
                throw new DomainException('Band '.($index + 1).' needs a rate between 0 and 100.');
            }
            $width = $open ? null : Money::fromDecimal($parts[0]);
            if ($width !== null && $width <= 0) {
                throw new DomainException('Band '.($index + 1).' needs an amount above zero.');
            }
            $bands[] = [$width, (int) round((float) $rate * 100)];
        }

        if ($bands[count($bands) - 1][0] !== null) {
            throw new DomainException('The last band must be "rest", for everything above the earlier bands.');
        }

        return $bands;
    }

    /** @param list<array{0: int|null, 1: int}> $bands */
    public function createTable(string $tenantId, string $code, string $name, string $period, string $effectiveFrom, array $bands): PayrollTaxTable
    {
        return DB::transaction(function () use ($tenantId, $code, $name, $period, $effectiveFrom, $bands): PayrollTaxTable {
            $table = PayrollTaxTable::query()->create(['tenant_id' => $tenantId, 'code' => mb_strtoupper($code), 'name' => $name, 'period' => $period, 'effective_from' => $effectiveFrom, 'is_active' => true]);
            foreach ($bands as $position => [$width, $rate]) {
                PayrollTaxBand::query()->create(['table_id' => $table->id, 'position' => $position, 'width' => $width, 'rate_bp' => $rate]);
            }

            return $table;
        });
    }

    /** Loads the Ghana PAYE table and SSNIT rules, to be edited like any other. Refuses to load twice. */
    public function loadGhanaPreset(string $tenantId): void
    {
        $from = GhanaRulePack::TABLE_EFFECTIVE_FROM;
        if (PayrollTaxTable::query()->where('tenant_id', $tenantId)->where('code', 'PAYE')->whereDate('effective_from', $from)->exists()) {
            throw new DomainException('The Ghana preset is already loaded. Edit or switch off its entries below.');
        }

        DB::transaction(function () use ($tenantId, $from): void {
            $this->createTable($tenantId, 'PAYE', 'PAYE income tax', 'month', $from, array_map(fn (array $band): array => [$band[0], $band[1]], GhanaRulePack::BANDS_FROM_2026_09));
            PayrollContributionRule::query()->create([
                'tenant_id' => $tenantId, 'code' => 'SSNIT', 'name' => 'SSNIT pension (5.5%)', 'party' => 'employee', 'rate_bp' => GhanaRulePack::SSNIT_EMPLOYEE_BP, 'base' => 'pensionable',
                'ceiling' => GhanaRulePack::MAX_INSURABLE_EARNINGS, 'pre_tax' => true, 'effective_from' => $from, 'is_active' => true,
            ]);
            PayrollContributionRule::query()->create([
                'tenant_id' => $tenantId, 'code' => 'SSNIT-ER', 'name' => 'Employer SSNIT contribution (13%)', 'party' => 'employer', 'rate_bp' => GhanaRulePack::SSNIT_EMPLOYER_BP, 'base' => 'pensionable',
                'ceiling' => GhanaRulePack::MAX_INSURABLE_EARNINGS, 'pre_tax' => false, 'effective_from' => $from, 'is_active' => true,
            ]);
        });
    }
}
