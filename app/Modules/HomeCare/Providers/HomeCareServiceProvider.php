<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Providers;

use App\Modules\Concerns\ModuleServiceProvider;
use App\Modules\HomeCare\Console\AlertDueReviews;
use App\Modules\HomeCare\Console\GenerateVisits;
use App\Modules\HomeCare\Console\GrantSchedulePermissions;
use App\Modules\HomeCare\Console\PurgeLocations;
use App\Modules\HomeCare\Console\WatchVisits;
use App\Modules\HomeCare\Services\VisitPayInput;
use App\Modules\HomeCare\Services\VisitService;
use App\Modules\HrmsCore\Models\Employees\Employee;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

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

    protected function registerBindings(): void
    {
        $this->app->tag([VisitPayInput::class], 'payroll.pay-inputs');
    }

    protected function bootModule(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        Route::middleware('web')->group(__DIR__.'/../Routes/public.php');

        Employee::updated(function (Employee $employee): void {
            if (! $employee->wasChanged('is_active') || $employee->is_active) {
                return;
            }

            try {
                if (Schema::hasTable('hc_visits')) {
                    app(VisitService::class)->reopenFutureFor($employee);
                }
            } catch (Throwable $error) {
                report($error);
            }
        });
    }

    protected function registerCommands(): void
    {
        $this->commands([AlertDueReviews::class, GenerateVisits::class, GrantSchedulePermissions::class, WatchVisits::class, PurgeLocations::class]);
    }
}
