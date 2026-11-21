<?php

declare(strict_types=1);

namespace App\Modules\Payroll\RulePacks;

/** Reports gross pay and hours for an outside payroll provider. No deductions or contributions are calculated here. */
final class ExportOnlyRulePack implements RulePack
{
    public function key(): string
    {
        return 'export_only';
    }

    public function label(): string
    {
        return 'Export only (outside payroll provider)';
    }

    public function description(): string
    {
        return 'Calculates gross pay only. Tax and deductions are left to your payroll provider, which receives the export.';
    }

    public function appliesDeductions(): bool
    {
        return false;
    }

    public function lines(PackContext $context): array
    {
        return [];
    }
}
