<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Providers;

use App\Modules\Concerns\ModuleServiceProvider;
use App\Modules\HomeCare\Console\AlertDueReviews;
use App\Modules\HomeCare\Console\GenerateVisits;

final class HomeCareServiceProvider extends ModuleServiceProvider
{
    public function getModuleSlug(): string
    {
        return 'home-care';
    }

    public function getModuleName(): string
    {
        return 'HomeCare';
    }

    protected function bootModule(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }

    protected function registerCommands(): void
    {
        $this->commands([AlertDueReviews::class, GenerateVisits::class]);
    }
}
