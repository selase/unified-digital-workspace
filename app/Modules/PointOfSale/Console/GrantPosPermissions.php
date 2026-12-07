<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Console;

use App\Models\Role;
use App\Models\Tenant;
use App\Services\ModuleManager;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

final class GrantPosPermissions extends Command
{
    /** What a till operator needs: see the module, sell, and open and close their own shift. */
    public const CASHIER_PERMISSIONS = ['pos.view', 'pos.sell', 'pos.shift.own'];

    protected $signature = 'pos:grant-permissions {tenant : Tenant slug or UUID}';

    protected $description = 'Create the Point of Sale permissions, give them all to the organisation\'s admin roles and create a Cashier role.';

    public function handle(ModuleManager $modules): int
    {
        $identifier = (string) $this->argument('tenant');
        $tenant = Tenant::query()->where('slug', $identifier)->orWhere('id', preg_match('/^[0-9a-f-]{36}$/i', $identifier) === 1 ? $identifier : null)->first();
        if (! $tenant instanceof Tenant) {
            $this->error('Tenant not found: '.$identifier);

            return self::FAILURE;
        }

        foreach (config('modules.point-of-sale.permissions', []) as $name) {
            Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['category' => 'point-of-sale', 'uuid' => (string) Str::uuid()]);
        }
        $modules->enableForTenant('point-of-sale', $tenant);

        setPermissionsTeamId($tenant->id);
        $cashier = Role::query()->firstOrCreate(['tenant_id' => $tenant->id, 'guard_name' => 'web', 'name' => 'Cashier'], ['slug' => 'cashier']);
        $cashier->givePermissionTo(self::CASHIER_PERMISSIONS);

        $this->info('Point of Sale permissions granted to the admin roles of '.$tenant->name.', and a Cashier role is ready.');

        return self::SUCCESS;
    }
}
