<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Console;

use App\Modules\PointOfSale\Services\PosWatcher;
use Illuminate\Console\Command;

final class WatchShiftsAndPayments extends Command
{
    protected $signature = 'pos:watch';

    protected $description = 'Alert managers about till shifts closed over or short, shifts left open, and unanswered mobile money prompts.';

    public function handle(PosWatcher $watcher): int
    {
        $this->info('Raised '.$watcher->run().' alert(s).');

        return self::SUCCESS;
    }
}
