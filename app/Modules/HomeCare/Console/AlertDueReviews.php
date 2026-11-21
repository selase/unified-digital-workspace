<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Console;

use App\Modules\HomeCare\Services\ReviewAlerts;
use Illuminate\Console\Command;

final class AlertDueReviews extends Command
{
    protected $signature = 'homecare:alert-reviews';

    protected $description = 'Alert tenants about client care plans and assessments that are due or overdue for review.';

    public function handle(ReviewAlerts $alerts): int
    {
        $this->info('Checked '.$alerts->run().' review(s).');

        return self::SUCCESS;
    }
}
