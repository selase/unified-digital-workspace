<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantFeature;
use App\Models\User;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\PayGroup;
use App\Modules\Payroll\Models\PayItem;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Services\PayrollRunService;
use App\Services\ModuleManager;
use App\Services\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/** @return array{0: User, 1: Tenant} */
function createPayrollContext(): array
{
    $user = User::factory()->create();
    $tenant = setActiveTenantForTest($user);
    Session::put('active_tenant_id', $tenant->id);
    setPermissionsTeamId($tenant->id);
    app(TenantContext::class)->setTenant($tenant);
    foreach (['hrms-core', 'payroll'] as $slug) {
        TenantFeature::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'module-'.$slug, 'enabled' => true, 'meta' => ['source' => 'complimentary']]);
        app(ModuleManager::class)->enableForTenant($slug, $tenant);
    }

    return [$user, $tenant];
}

function payGroup(Tenant $tenant, string $name = 'Monthly staff', string $pack = 'manual', bool $separate = false): PayGroup
{
    return PayGroup::query()->create(['tenant_id' => $tenant->id, 'name' => $name, 'currency' => 'GHS', 'rule_pack' => $pack, 'separate_approver' => $separate, 'is_active' => true]);
}

function paidEmployee(Tenant $tenant, PayGroup $group, ?int $basic = 500_000, bool $payable = true): Employee
{
    $employee = Employee::factory()->forTenant($tenant->id)->create(['is_active' => true]);
    PayProfile::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'pay_group_id' => $group->id, 'basic_override' => $basic, 'is_payable' => $payable]);

    return $employee;
}

function payItem(Tenant $tenant, string $code, string $kind, string $calc, int $value, array $extra = []): PayItem
{
    return PayItem::query()->create(array_merge(['tenant_id' => $tenant->id, 'code' => $code, 'name' => $code, 'kind' => $kind, 'calc' => $calc, 'base' => 'basic', 'value' => $value, 'auto_apply' => true, 'is_active' => true], $extra));
}

function novemberRun(PayGroup $group): PayrollRun
{
    return app(PayrollRunService::class)->create($group, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'), Carbon::parse('2026-11-28'));
}

/**
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Tenant}
 */
function payrollUser(array $permissions): array
{
    [$user, $tenant] = createPayrollContext();
    foreach (config('modules.payroll.permissions') as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web'], ['category' => 'payroll', 'uuid' => (string) Str::uuid()]);
    }
    $user->givePermissionTo($permissions);

    return [$user, $tenant];
}
