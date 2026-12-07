<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Providers;

use App\Modules\Concerns\ModuleServiceProvider;
use App\Modules\Finance\Events\GatewayChargeSucceeded;
use App\Modules\PointOfSale\Console\GrantPosPermissions;
use App\Modules\PointOfSale\Console\WatchShiftsAndPayments;
use App\Modules\PointOfSale\Listeners\ConfirmMomoPayment;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

final class PointOfSaleServiceProvider extends ModuleServiceProvider
{
    public function getModuleSlug(): string
    {
        return 'point-of-sale';
    }

    public function getModuleName(): string
    {
        return 'PointOfSale';
    }

    protected function bootModule(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        Route::middleware('web')->group(__DIR__.'/../Routes/public.php');
        Event::listen(GatewayChargeSucceeded::class, ConfirmMomoPayment::class);
    }

    protected function registerCommands(): void
    {
        $this->commands([WatchShiftsAndPayments::class, GrantPosPermissions::class]);
    }
}
