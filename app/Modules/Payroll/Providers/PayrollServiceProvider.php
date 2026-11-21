<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Providers;

use App\Modules\Concerns\ModuleServiceProvider;
use App\Modules\Payroll\RulePacks\RulePackRegistry;
use App\Modules\Payroll\Services\TimesheetPayInput;

final class PayrollServiceProvider extends ModuleServiceProvider
{
    public function getModuleSlug(): string
    {
        return 'payroll';
    }

    public function getModuleName(): string
    {
        return 'Payroll';
    }

    protected function registerBindings(): void
    {
        $this->app->singleton(RulePackRegistry::class);
        $this->app->tag([TimesheetPayInput::class], 'payroll.pay-inputs');
    }

    protected function bootModule(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }
}
