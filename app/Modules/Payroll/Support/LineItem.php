<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Support;

/** One earning, deduction or employer contribution produced for one employee in one run. Amounts are minor units. */
final readonly class LineItem
{
    public function __construct(
        public string $code,
        public string $name,
        public string $kind,
        public string $source,
        public int $amount,
        public bool $taxable = false,
        public bool $pensionable = false,
        public ?int $minutes = null,
    ) {}
}
