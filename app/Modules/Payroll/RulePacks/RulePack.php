<?php

declare(strict_types=1);

namespace App\Modules\Payroll\RulePacks;

use App\Modules\Payroll\Support\LineItem;

/**
 * A country's statutory rules, kept apart from the engine so tax law is data, not code woven through payroll.
 * The engine hands a pack the pay bases for one employee and receives any extra lines (tax, social security).
 */
interface RulePack
{
    public function key(): string;

    public function label(): string;

    public function description(): string;

    /** False when the pack only reports gross pay, so deductions and contributions are skipped. */
    public function appliesDeductions(): bool;

    /** @return list<LineItem> */
    public function lines(PackContext $context): array;
}
