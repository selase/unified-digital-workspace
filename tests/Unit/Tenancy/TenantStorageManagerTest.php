<?php

declare(strict_types=1);

use App\Contracts\Secrets\SecretsProvider;
use App\Models\Tenant;
use App\Services\Tenancy\TenantStorageManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

test('it configures shared storage', function () {
    $tenantSlug = 'acme-co';
    $tenant = (new Tenant)->forceFill([
        'id' => '019bb884-3060-70f0-906a-ed7cc8e994ef',
        'slug' => $tenantSlug,
        's3_mode' => 'shared',
    ]);

    Config::set('filesystems.default', 's3');
    Config::set('filesystems.disks.s3', [
        'driver' => 's3',
        'key' => 'shared_key',
        'secret' => 'shared_secret',
        'region' => 'us-east-1',
        'bucket' => 'shared_bucket',
    ]);

    $manager = app(TenantStorageManager::class);
    $manager->configure($tenant);

    $config = Config::get('filesystems.disks.tenant');
    expect($config['bucket'])->toBe('shared_bucket');
    // TenantStorageManager namespaces shared storage by tenant slug.
    expect($config['root'])->toBe("tenants/{$tenantSlug}");
});

test('it configures byo storage', function () {
    $tenant = (new Tenant)->forceFill([
        'id' => '019bb884-3060-70f0-906a-ed7cc8e994ef',
        's3_mode' => 'byo',
        's3_secret_ref' => 'tenant_s3_ref',
    ]);

    $this->mock(SecretsProvider::class, function ($mock) {
        $mock->shouldReceive('getSecret')->with('tenant_s3_ref')->andReturn([
            'type' => 's3',
            'key' => 'tenant_key',
            'secret' => 'tenant_secret',
            'region' => 'us-west-2',
            'bucket' => 'tenant_bucket',
        ]);
    });

    $manager = app(TenantStorageManager::class);
    $manager->configure($tenant);

    $config = Config::get('filesystems.disks.tenant');
    expect($config['bucket'])->toBe('tenant_bucket');
    expect($config['region'])->toBe('us-west-2');
    expect($config)->not->toHaveKey('root');
});

test('it scopes shared local storage to the active tenant when switching tenants', function (): void {
    Config::set('filesystems.default', 'local');
    Config::set('filesystems.disks.s3', []);
    $localRoot = storage_path('framework/testing/disks/shared-tenant-storage');
    Config::set('filesystems.disks.local', ['driver' => 'local', 'root' => $localRoot]);

    $manager = app(TenantStorageManager::class);

    foreach (['first-tenant', 'second-tenant'] as $slug) {
        $tenant = (new Tenant)->forceFill(['slug' => $slug, 's3_mode' => 'shared']);
        $manager->configure($tenant);

        expect(Storage::disk('tenant')->path('example.txt'))
            ->toBe("$localRoot/tenants/$slug/example.txt");
    }
});
