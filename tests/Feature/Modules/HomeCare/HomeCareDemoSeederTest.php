<?php

declare(strict_types=1);

use App\Modules\HomeCare\Database\Seeders\HomeCareDemoSeeder;
use App\Modules\HomeCare\Models\HcCaregiver;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcVisit;

require_once __DIR__.'/HomeCareTestHelpers.php';

it('seeds a small demonstration schedule once, and only for the current organisation', function (): void {
    [, $tenant] = createHomeCareContext();

    (new HomeCareDemoSeeder)->run();
    $visits = HcVisit::query()->count();

    expect(HcClient::query()->where('tenant_id', $tenant->id)->count())->toBe(4)->and(HcCaregiver::query()->where('tenant_id', $tenant->id)->count())->toBe(3)
        ->and($visits)->toBeGreaterThan(40)->and(HcVisit::query()->where('status', HcVisit::ASSIGNED)->count())->toBeGreaterThan(0);

    (new HomeCareDemoSeeder)->run();
    expect(HcVisit::query()->count())->toBe($visits)->and(HcClient::query()->count())->toBe(4);
});
