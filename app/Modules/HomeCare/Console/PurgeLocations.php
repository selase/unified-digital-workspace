<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Console;

use App\Modules\HomeCare\Services\LocationRetention;
use Illuminate\Console\Command;

final class PurgeLocations extends Command
{
    protected $signature = 'homecare:purge-locations';

    protected $description = 'Clear check-in and check-out coordinates older than each organisation\'s retention period.';

    public function handle(LocationRetention $retention): int
    {
        $this->info('Cleared '.$retention->purge().' record(s).');

        return self::SUCCESS;
    }
}
