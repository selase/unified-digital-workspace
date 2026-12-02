<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Console;

use App\Modules\HomeCare\Services\ScheduleGenerator;
use Illuminate\Console\Command;

final class GenerateVisits extends Command
{
    protected $signature = 'homecare:generate-visits';

    protected $description = 'Create the coming weeks of visits from every active Home Care visit template.';

    public function handle(ScheduleGenerator $generator): int
    {
        $this->info('Created '.$generator->runAll().' visit(s).');

        return self::SUCCESS;
    }
}
