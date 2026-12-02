<?php

declare(strict_types=1);

use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitTemplate;
use App\Modules\HomeCare\Models\HcVisitType;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/HomeCareTestHelpers.php';

describe('Scheduling schema', function (): void {
    test('creates the scheduling tables and registers the permissions', function (): void {
        foreach (['hc_settings', 'hc_skills', 'hc_visit_types', 'hc_caregivers', 'hc_employee_skills', 'hc_availability', 'hc_availability_exceptions', 'hc_client_preferences', 'hc_client_scheduling', 'hc_visit_templates', 'hc_visits'] as $table) {
            expect(Schema::hasTable($table))->toBeTrue($table);
        }

        expect(config('modules.home-care.permissions'))->toContain('homecare.schedule.view', 'homecare.schedule.manage');
    });

    test('a template can have only one visit per original date', function (): void {
        [, $tenant] = createHomeCareContext();
        $client = homeCareClient($tenant);
        $type = HcVisitType::query()->create(['tenant_id' => $tenant->id, 'name' => 'Personal care', 'default_minutes' => 60]);
        $template = HcVisitTemplate::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'visit_type_id' => $type->id, 'weekdays' => [1], 'starts_at' => '09:00:00', 'duration_minutes' => 60, 'starts_on' => '2026-12-07']);
        $row = ['tenant_id' => $tenant->id, 'client_id' => $client->id, 'visit_type_id' => $type->id, 'template_id' => $template->id, 'original_local_date' => '2026-12-07', 'starts_at' => '2026-12-07 09:00:00', 'ends_at' => '2026-12-07 10:00:00'];

        HcVisit::query()->create($row);

        expect(fn () => HcVisit::query()->create($row))->toThrow(QueryException::class);
    });
});
