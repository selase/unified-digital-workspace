<?php

declare(strict_types=1);

use App\Models\AlertRule;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\HrmsCore\Models\Credentials\CredentialType;
use App\Modules\HrmsCore\Models\Credentials\EmployeeCredential;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\HrmsCore\Services\CredentialExpiryAlerts;
use App\Modules\HrmsCore\Services\CredentialService;
use App\Services\Alerts\AlertEvent;
use App\Services\ModuleManager;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/**
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Tenant, 2: Employee}
 */
function createCredentialContext(array $permissions = ['hrms.credentials.view', 'hrms.credentials.manage']): array
{
    $user = User::factory()->create();
    $tenant = setActiveTenantForTest($user);
    Session::put('active_tenant_id', $tenant->id);
    setPermissionsTeamId($tenant->id);
    app(TenantContext::class)->setTenant($tenant);

    foreach (['hrms.credentials.view', 'hrms.credentials.manage'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web'], ['category' => 'hrms-core', 'uuid' => (string) Str::uuid()]);
    }
    $user->givePermissionTo($permissions);
    app(ModuleManager::class)->enableForTenant('hrms-core', $tenant);

    return [$user, $tenant, Employee::factory()->forTenant($tenant->id)->create()];
}

function credentialType(Tenant $tenant, string $name = 'Nursing licence', bool $required = true, bool $expiry = true): CredentialType
{
    return CredentialType::query()->create(['tenant_id' => $tenant->id, 'name' => $name, 'category' => 'licence', 'requires_expiry' => $expiry, 'is_required' => $required, 'is_active' => true]);
}

function heldCredential(Tenant $tenant, Employee $employee, CredentialType $type, ?string $expires): EmployeeCredential
{
    return EmployeeCredential::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'credential_type_id' => $type->id, 'expires_on' => $expires]);
}

describe('Credential status and clearance', function (): void {
    test('a credential is valid, expiring or expired relative to its expiry date', function (): void {
        [, $tenant, $employee] = createCredentialContext();
        $type = credentialType($tenant);
        Carbon::setTestNow('2026-11-21');

        expect(heldCredential($tenant, $employee, $type, null)->statusOn())->toBe('valid')
            ->and(heldCredential($tenant, $employee, $type, '2027-03-01')->statusOn())->toBe('valid')
            ->and(heldCredential($tenant, $employee, $type, '2027-01-20')->statusOn())->toBe('expiring')
            ->and(heldCredential($tenant, $employee, $type, '2026-11-21')->statusOn())->toBe('expiring')
            ->and(heldCredential($tenant, $employee, $type, '2026-11-20')->statusOn())->toBe('expired');
    });

    test('an employee is cleared only while every required credential is held in date', function (): void {
        [, $tenant, $employee] = createCredentialContext();
        $licence = credentialType($tenant);
        $screening = credentialType($tenant, 'TB screening');
        credentialType($tenant, 'First aid', required: false);
        CredentialType::query()->create(['tenant_id' => $tenant->id, 'name' => 'Retired check', 'category' => 'clearance', 'requires_expiry' => true, 'is_required' => true, 'is_active' => false]);
        $service = app(CredentialService::class);
        Carbon::setTestNow('2026-11-21');

        expect($service->isCleared($employee))->toBeFalse()
            ->and($service->missingRequired($employee)->pluck('name')->all())->toBe(['Nursing licence', 'TB screening']);

        heldCredential($tenant, $employee, $licence, '2027-06-01');
        heldCredential($tenant, $employee, $screening, '2026-11-01');
        expect($service->missingRequired($employee)->pluck('name')->all())->toBe(['TB screening']);

        heldCredential($tenant, $employee, $screening, '2027-02-01');
        expect($service->isCleared($employee))->toBeTrue();

        Carbon::setTestNow('2027-07-01');
        expect($service->isCleared($employee))->toBeFalse();
    });

    test('credentials of another organisation never count', function (): void {
        [, $tenant, $employee] = createCredentialContext();
        $other = Tenant::factory()->create();
        credentialType($tenant);
        $otherType = CredentialType::query()->create(['tenant_id' => $other->id, 'name' => 'Nursing licence', 'category' => 'licence', 'requires_expiry' => true, 'is_required' => true, 'is_active' => true]);
        heldCredential($other, $employee, $otherType, '2030-01-01');

        expect(app(CredentialService::class)->isCleared($employee))->toBeFalse();
    });
});

describe('Credentials screen', function (): void {
    test('viewing needs the view permission', function (): void {
        [$user] = createCredentialContext([]);
        $this->actingAs($user)->get(route('hrms-core.credentials.index'))->assertForbidden();

        $user->givePermissionTo('hrms.credentials.view');
        $this->actingAs($user)->get(route('hrms-core.credentials.index'))->assertOk()->assertSee('Staff credentials');
    });

    test('a manager adds a type and records a credential with a document', function (): void {
        Storage::fake('tenant');
        [$user, $tenant, $employee] = createCredentialContext();

        $this->actingAs($user)->post(route('hrms-core.credentials.types.store'), ['name' => 'TB screening', 'category' => 'health', 'requires_expiry' => 1, 'is_required' => 1])
            ->assertSessionHas('success');
        $type = CredentialType::query()->where('name', 'TB screening')->firstOrFail();
        expect($type->is_required)->toBeTrue();

        $this->actingAs($user)->post(route('hrms-core.credentials.store'), [
            'employee_id' => $employee->id, 'credential_type_id' => $type->id, 'reference_number' => 'TB-1',
            'issued_on' => '2026-10-01', 'expires_on' => '2027-10-01',
            'document' => UploadedFile::fake()->create('tb.pdf', 100, 'application/pdf'),
        ])->assertSessionHas('success');

        $credential = EmployeeCredential::query()->firstOrFail();
        Storage::disk('tenant')->assertExists($credential->document_path);
        $this->actingAs($user)->get(route('hrms-core.credentials.index'))->assertSee('TB-1')->assertSee('TB screening');
        $this->actingAs($user)->get(route('hrms-core.credentials.document', $credential->uuid))->assertOk();
    });

    test('a type that needs an expiry date rejects a credential without one', function (): void {
        [$user, $tenant, $employee] = createCredentialContext();
        $type = credentialType($tenant);

        $this->actingAs($user)->post(route('hrms-core.credentials.store'), ['employee_id' => $employee->id, 'credential_type_id' => $type->id])
            ->assertSessionHas('error');
        expect(EmployeeCredential::query()->count())->toBe(0);
    });

    test('a duplicate type name is refused', function (): void {
        [$user, $tenant] = createCredentialContext();
        credentialType($tenant, 'TB screening');

        $this->actingAs($user)->post(route('hrms-core.credentials.types.store'), ['name' => 'TB screening', 'category' => 'health'])->assertSessionHas('error');
        expect(CredentialType::query()->where('name', 'TB screening')->count())->toBe(1);
    });

    test('verifying, renewing and removing a credential', function (): void {
        Storage::fake('tenant');
        [$user, $tenant, $employee] = createCredentialContext();
        $credential = heldCredential($tenant, $employee, credentialType($tenant), '2027-01-01');

        $this->actingAs($user)->post(route('hrms-core.credentials.verify', $credential->uuid))->assertSessionHas('success');
        expect($credential->refresh()->verified_at)->not->toBeNull();

        $this->actingAs($user)->put(route('hrms-core.credentials.update', $credential->uuid), ['employee_id' => $employee->id, 'credential_type_id' => $credential->credential_type_id, 'expires_on' => '2028-01-01'])->assertSessionHas('success');
        expect($credential->refresh()->expires_on->toDateString())->toBe('2028-01-01')->and($credential->verified_at)->toBeNull();

        $this->actingAs($user)->delete(route('hrms-core.credentials.destroy', $credential->uuid))->assertSessionHas('success');
        expect(EmployeeCredential::query()->count())->toBe(0);
    });

    test('renaming a type to an existing name is refused with a message', function (): void {
        [$user, $tenant] = createCredentialContext();
        credentialType($tenant, 'TB screening');
        $other = credentialType($tenant, 'First aid');

        $this->actingAs($user)->put(route('hrms-core.credentials.types.update', $other->uuid), ['name' => 'TB screening', 'category' => 'health'])->assertSessionHas('error');
        expect($other->refresh()->name)->toBe('First aid');
    });

    test('a viewer cannot change anything and cannot reach another organisation\'s record', function (): void {
        [$user, $tenant, $employee] = createCredentialContext(['hrms.credentials.view']);
        $credential = heldCredential($tenant, $employee, credentialType($tenant), '2027-01-01');

        $this->actingAs($user)->post(route('hrms-core.credentials.verify', $credential->uuid))->assertForbidden();
        $this->actingAs($user)->delete(route('hrms-core.credentials.destroy', $credential->uuid))->assertForbidden();

        $other = Tenant::factory()->create();
        $otherEmployee = Employee::factory()->forTenant($other->id)->create();
        $foreign = heldCredential($other, $otherEmployee, CredentialType::query()->create(['tenant_id' => $other->id, 'name' => 'X', 'category' => 'other', 'requires_expiry' => false, 'is_required' => false, 'is_active' => true]), null);
        $user->givePermissionTo('hrms.credentials.manage');
        $this->actingAs($user)->post(route('hrms-core.credentials.verify', $foreign->uuid))->assertNotFound();
    });
});

describe('Expiry alerts', function (): void {
    test('each threshold alerts once and an expiry alerts once more', function (): void {
        [$user, $tenant, $employee] = createCredentialContext();
        if (! Illuminate\Support\Facades\Schema::hasTable('alert_rules')) {
            $this->markTestSkipped('Alert tables are not available in this environment.');
        }
        AlertRule::query()->create(['tenant_id' => $tenant->id, 'name' => 'Credentials', 'event' => AlertEvent::CREDENTIAL_EXPIRING, 'is_active' => true, 'channels' => ['database'], 'recipients' => []]);
        heldCredential($tenant, $employee, credentialType($tenant), '2026-12-31');
        $alerts = app(CredentialExpiryAlerts::class);

        $alerts->run(Carbon::parse('2026-10-31'));
        expect($user->notifications()->count())->toBe(0);

        $alerts->run(Carbon::parse('2026-11-10'));
        $alerts->run(Carbon::parse('2026-11-11'));
        expect($user->notifications()->count())->toBe(1);

        $alerts->run(Carbon::parse('2026-12-05'));
        $alerts->run(Carbon::parse('2026-12-27'));
        $alerts->run(Carbon::parse('2026-12-28'));
        expect($user->notifications()->count())->toBe(3);

        $alerts->run(Carbon::parse('2027-01-02'));
        $alerts->run(Carbon::parse('2027-01-03'));
        expect($user->notifications()->count())->toBe(4);
    });

    test('an alert that failed to send is tried again on the next run', function (): void {
        [$user, $tenant, $employee] = createCredentialContext();
        if (! Illuminate\Support\Facades\Schema::hasTable('alert_rules')) {
            $this->markTestSkipped('Alert tables are not available in this environment.');
        }
        AlertRule::query()->create(['tenant_id' => $tenant->id, 'name' => 'Credentials', 'event' => AlertEvent::CREDENTIAL_EXPIRING, 'is_active' => true, 'channels' => ['database'], 'recipients' => []]);
        heldCredential($tenant, $employee, credentialType($tenant), '2026-12-31');
        $real = Illuminate\Support\Facades\Notification::getFacadeRoot();
        $failing = new ArrayObject(['on' => true]);
        Illuminate\Support\Facades\Notification::swap(new class($real, $failing)
        {
            public function __construct(private object $real, private ArrayObject $failing) {}

            public function __call(string $method, array $arguments): mixed
            {
                if ($method === 'send' && $this->failing['on']) {
                    throw new RuntimeException('mail transport down');
                }

                return $this->real->{$method}(...$arguments);
            }
        });
        $alerts = app(CredentialExpiryAlerts::class);

        $alerts->run(Carbon::parse('2026-11-10'));
        expect($user->notifications()->count())->toBe(0);

        expect(App\Models\AlertDelivery::query()->count())->toBe(0);
        $failing['on'] = false;
        Illuminate\Support\Facades\Notification::swap($real);
        $alerts->run(Carbon::parse('2026-11-11'));
        $alerts->run(Carbon::parse('2026-11-12'));
        expect($user->notifications()->count())->toBe(1);
    });

    test('the nightly command is registered', function (): void {
        expect(array_keys(Illuminate\Support\Facades\Artisan::all()))->toContain('hrms:alert-credentials');
    });
});

describe('Starter credential types', function (): void {
    test('common types are added once, never required by default, and never overwrite existing ones', function (): void {
        [$user, $tenant] = createCredentialContext();
        credentialType($tenant, 'TB screening', required: true);

        $this->actingAs($user)->post(route('hrms-core.credentials.types.starter'))->assertSessionHas('success');
        $this->actingAs($user)->post(route('hrms-core.credentials.types.starter'))->assertSessionHas('success');

        expect(CredentialType::query()->where('tenant_id', $tenant->id)->count())->toBe(count(CredentialType::STARTER_TYPES))
            ->and(CredentialType::query()->where('name', 'TB screening')->firstOrFail()->is_required)->toBeTrue()
            ->and(CredentialType::query()->where('name', 'First aid and CPR')->firstOrFail()->is_required)->toBeFalse();
    });

    test('adding the common types needs the manage permission', function (): void {
        [$user] = createCredentialContext(['hrms.credentials.view']);

        $this->actingAs($user)->post(route('hrms-core.credentials.types.starter'))->assertForbidden();
    });
});
