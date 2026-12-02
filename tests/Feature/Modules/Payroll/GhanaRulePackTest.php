<?php

declare(strict_types=1);

use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\RulePacks\GhanaRulePack;
use App\Modules\Payroll\RulePacks\PackContext;
use App\Modules\Payroll\RulePacks\RulePackRegistry;
use App\Modules\Payroll\Services\PayrollRunService;
use Carbon\CarbonImmutable;

require_once __DIR__.'/PayrollTestHelpers.php';

function ghanaLines(int $basic, ?int $taxable = null, string $start = '2026-09-01', string $end = '2026-09-30'): array
{
    $lines = (new GhanaRulePack)->lines(new PackContext($basic, $basic, $taxable ?? $basic, $basic, CarbonImmutable::parse($start), CarbonImmutable::parse($end), 'GHS'));

    return collect($lines)->mapWithKeys(fn ($line): array => [$line->code => $line->amount])->all();
}

describe('Ghana PAYE and SSNIT', function (): void {
    test('GHS 3,000 basic: pension first, then tax on what is left, worked by hand', function (): void {
        // SSNIT 5.5% = 165.00. Chargeable 2,835.00: 0 on 588, 5% of 80 = 4.00, 10% of 100 = 10.00, 17.5% of 2,067 = 361.725; total 375.725 -> 375.73.
        expect(ghanaLines(300_000))->toBe(['SSNIT' => 16_500, 'PAYE' => 37_573, 'SSNIT-ER' => 39_000]);
    });

    test('a small salary falls partly in the 5 percent band and a very small one pays no tax', function (): void {
        // GHS 700: SSNIT 38.50, chargeable 661.50, 5% of 73.50 = 3.675 -> 3.68.
        expect(ghanaLines(70_000))->toBe(['SSNIT' => 3_850, 'PAYE' => 368, 'SSNIT-ER' => 9_100]);
        // GHS 500: SSNIT 27.50, chargeable 472.50 is inside the tax-free 588.
        expect(ghanaLines(50_000))->toBe(['SSNIT' => 2_750, 'SSNIT-ER' => 6_500]);
    });

    test('a high salary reaches the top band', function (): void {
        // GHS 60,000: SSNIT 3,300; chargeable 56,700 = 4 + 10 + 507.50 + 4,000 + 9,099.60 + 35% of 6,700 (2,345) = 15,966.10.
        expect(ghanaLines(6_000_000))->toBe(['SSNIT' => 330_000, 'PAYE' => 1_596_610, 'SSNIT-ER' => 780_000]);
    });

    test('pension is capped at the maximum insurable earnings', function (): void {
        // 69,000 x 5.5% = 3,795.00 and x 13% = 8,970.00, though pay is 80,000.
        $lines = ghanaLines(8_000_000);

        expect($lines['SSNIT'])->toBe(379_500)->and($lines['SSNIT-ER'])->toBe(897_000);
    });

    test('pay that is not taxable is left out of the tax but pensionable pay still counts for SSNIT', function (): void {
        // GHS 3,000 pensionable pay of which only 2,000 is taxable: chargeable 2,000 - 165 = 1,835 -> 4 + 10 + 17.5% of 1,067 (186.725) = 200.725 -> 200.73.
        expect(ghanaLines(300_000, taxable: 200_000))->toBe(['SSNIT' => 16_500, 'PAYE' => 20_073, 'SSNIT-ER' => 39_000]);
    });

    test('months before the verified table, and runs across more than one month, are refused', function (): void {
        expect(fn () => ghanaLines(300_000, start: '2026-08-01', end: '2026-08-31'))->toThrow(DomainException::class, 'start on 1 September 2026')
            ->and(fn () => ghanaLines(300_000, start: '2026-09-15', end: '2026-10-14'))->toThrow(DomainException::class, 'one calendar month')
            ->and(ghanaLines(300_000, start: '2026-12-01', end: '2026-12-31'))->toHaveKey('PAYE');
    });

    test('the band maths has no gaps at the edges', function (): void {
        $pack = new GhanaRulePack;

        expect($pack->paye(58_800))->toBe(0)->and($pack->paye(66_800))->toBe(400)->and($pack->paye(76_800))->toBe(1_400)->and($pack->paye(366_800))->toBe(1_400 + 50_750)
            ->and($pack->paye(5_000_000))->toBe(1_400 + 50_750 + 400_000 + 909_960)->and($pack->paye(5_000_100))->toBe(1_400 + 50_750 + 400_000 + 909_960 + 35)->and($pack->paye(0))->toBe(0);
    });

    test('the pack is available to pay groups and describes its limits', function (): void {
        $registry = app(RulePackRegistry::class);

        expect($registry->keys())->toContain('gh')->and($registry->options()['gh'])->toBe('Ghana (PAYE and SSNIT)')
            ->and($registry->descriptions()['gh'])->toContain('accountant')->toContain('1 September 2026');
    });
});

describe('A run under the Ghana pack', function (): void {
    test('the payslip carries pension, tax and the employer share, and net pay follows', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant, 'Monthly staff', 'gh');
        paidEmployee($tenant, $group, basic: 300_000);
        $run = app(PayrollRunService::class)->create($group, Carbon\Carbon::parse('2026-11-01'), Carbon\Carbon::parse('2026-11-30'), Carbon\Carbon::parse('2026-11-28'));

        $line = app(PayrollRunService::class)->calculate($run)->lines()->with('items')->firstOrFail();

        expect($line->gross)->toBe(300_000)->and($line->deductions)->toBe(16_500 + 37_573)->and($line->net)->toBe(300_000 - 16_500 - 37_573)->and($line->employer)->toBe(39_000)
            ->and($line->items->where('kind', PayItem::DEDUCTION)->pluck('amount', 'code')->all())->toBe(['SSNIT' => 16_500, 'PAYE' => 37_573]);
    });

    test('calculating a month the table does not cover is refused with a clear reason and saves nothing', function (): void {
        [, $tenant] = createPayrollContext();
        $group = payGroup($tenant, 'Monthly staff', 'gh');
        paidEmployee($tenant, $group, basic: 300_000);
        $run = app(PayrollRunService::class)->create($group, Carbon\Carbon::parse('2026-07-01'), Carbon\Carbon::parse('2026-07-31'), Carbon\Carbon::parse('2026-07-28'));

        expect(fn () => app(PayrollRunService::class)->calculate($run))->toThrow(DomainException::class, '1 September 2026');
        expect($run->refresh()->status)->toBe(PayrollRun::DRAFT)->and($run->lines()->count())->toBe(0);
    });
});
