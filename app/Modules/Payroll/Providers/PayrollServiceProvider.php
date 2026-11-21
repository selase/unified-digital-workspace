<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Providers;

use App\Modules\Concerns\ModuleServiceProvider;
use App\Modules\Payroll\RulePacks\RulePackRegistry;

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
    }

    protected function bootModule(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }
}
