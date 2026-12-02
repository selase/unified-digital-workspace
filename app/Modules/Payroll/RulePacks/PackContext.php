<?php

declare(strict_types=1);

namespace App\Modules\Payroll\RulePacks;

use Carbon\CarbonInterface;

/** The pay bases for one employee in one run, in minor units. */
final readonly class PackContext
{
    public function __construct(
        public int $basic,
        public int $gross,
        public int $taxable,
        public int $pensionable,
        public CarbonInterface $periodStart,
        public CarbonInterface $periodEnd,
        public string $currency,
        public ?string $tenantId = null,
    ) {}
}
