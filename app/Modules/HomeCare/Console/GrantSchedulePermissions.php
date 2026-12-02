<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Console;

use App\Models\Tenant;
use App\Services\ModuleManager;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

final class GrantSchedulePermissions extends Command
{
    protected $signature = 'homecare:grant-schedule-permissions {tenant : Tenant slug or UUID}';

    protected $description = 'Create the scheduling permissions and give them to the organisation\'s Org Superadmin and Org Admin roles.';

    public function handle(ModuleManager $modules): int
    {
        $identifier = (string) $this->argument('tenant');
        $tenant = Tenant::query()->where('slug', $identifier)->orWhere('id', preg_match('/^[0-9a-f-]{36}$/i', $identifier) === 1 ? $identifier : null)->first();
        if (! $tenant instanceof Tenant) {
            $this->error('Tenant not found: '.$identifier);

            return self::FAILURE;
        }

        foreach (config('modules.home-care.permissions', []) as $name) {
            Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['category' => 'home-care', 'uuid' => (string) Str::uuid()]);
        }
        $modules->enableForTenant('home-care', $tenant);
        $this->info('Home Care permissions granted to the admin roles of '.$tenant->name.'.');

        return self::SUCCESS;
    }
}
