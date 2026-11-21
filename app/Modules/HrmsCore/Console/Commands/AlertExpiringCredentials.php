<?php

declare(strict_types=1);

namespace App\Modules\HrmsCore\Console\Commands;

use App\Modules\HrmsCore\Services\CredentialExpiryAlerts;
use Illuminate\Console\Command;

final class AlertExpiringCredentials extends Command
{
    protected $signature = 'hrms:alert-credentials';

    protected $description = 'Alert tenants about staff credentials that are close to expiry or have expired.';

    public function handle(CredentialExpiryAlerts $alerts): int
    {
        $this->info('Checked '.$alerts->run().' credential(s).');

        return self::SUCCESS;
    }
}
