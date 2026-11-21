<?php

declare(strict_types=1);

namespace App\Modules\Payroll\RulePacks;

/** No statutory rules: only the deductions and contributions the organisation defines itself. Works for any country. */
final class ManualRulePack implements RulePack
{
    public function key(): string
    {
        return 'manual';
    }

    public function label(): string
    {
        return 'Manual (organisation-defined items)';
    }

    public function description(): string
    {
        return 'Uses only the pay items you define. Nothing is calculated by law, so enter any tax or pension as items.';
    }

    public function appliesDeductions(): bool
    {
        return true;
    }

    public function lines(PackContext $context): array
    {
        return [];
    }
}
