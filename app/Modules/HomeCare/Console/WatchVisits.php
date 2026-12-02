<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Console;

use App\Modules\HomeCare\Services\VisitWatcher;
use Illuminate\Console\Command;

final class WatchVisits extends Command
{
    protected $signature = 'homecare:watch-visits';

    protected $description = 'Alert the office about visits that have not started, are overdue or were never checked out.';

    public function handle(VisitWatcher $watcher): int
    {
        $this->info('Raised '.$watcher->run().' alert(s).');

        return self::SUCCESS;
    }
}
