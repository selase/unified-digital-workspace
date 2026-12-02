<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Database\Seeders;

use App\Modules\HomeCare\Models\HcAvailability;
use App\Modules\HomeCare\Models\HcCaregiver;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcEmployeeSkill;
use App\Modules\HomeCare\Models\HcSkill;
use App\Modules\HomeCare\Models\HcVisitTemplate;
use App\Modules\HomeCare\Services\ClientService;
use App\Modules\HomeCare\Services\ScheduleGenerator;
use App\Modules\HomeCare\Services\ScheduleSetup;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Sample caregivers, clients and recurring visits for training and demonstrations. Never part of a normal seed run:
 * set the tenant context and run it by name. It does nothing if the organisation already has Home Care clients.
 */
final class HomeCareDemoSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = app()->bound(TenantContext::class) ? app(TenantContext::class)->getTenant() : null;
        if (! $tenant || HcClient::query()->where('tenant_id', $tenant->id)->exists()) {
            return;
        }

        $setup = app(ScheduleSetup::class);
        $setting = app(\App\Modules\HomeCare\Services\ScheduleSettings::class)->for($tenant->id);
        if ($setting->timezone === null) {
            $setup->saveSettings($tenant->id, ['timezone' => 'America/New_York']);
        }

        $types = collect([['Personal care', 60], ['Companionship', 90], ['Medication prompt', 20]])
            ->mapWithKeys(fn (array $row): array => [$row[0] => $setup->saveVisitType($tenant->id, ['name' => $row[0], 'default_minutes' => $row[1]])]);
        $dementia = HcSkill::query()->firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'Dementia care']);

        $caregivers = collect([['Abena', 'Owusu'], ['Kwame', 'Asare'], ['Efua', 'Mensah']])->map(function (array $name, int $index) use ($tenant, $dementia): Employee {
            $employee = Employee::factory()->forTenant($tenant->id)->create(['first_name' => $name[0], 'last_name' => $name[1], 'is_active' => true]);
            HcCaregiver::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'is_active' => true]);
            foreach ([1, 2, 3, 4, 5] as $weekday) {
                HcAvailability::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'weekday' => $weekday, 'starts_at' => '08:00', 'ends_at' => '18:00']);
            }
            if ($index === 0) {
                HcEmployeeSkill::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'skill_id' => $dementia->id]);
            }

            return $employee;
        });

        $clients = app(ClientService::class);
        $plans = [
            ['Esi Boateng', 'Osu', 'Personal care', '09:00', [1, 3, 5], 0],
            ['Kofi Mensah', 'Cantonments', 'Companionship', '14:00', [2, 4], 1],
            ['Ama Serwaa', 'Osu', 'Medication prompt', '08:00', [1, 2, 3, 4, 5], 2],
            ['Yaw Darko', 'Tema', 'Personal care', '10:30', [2, 4, 6], null],
        ];

        foreach ($plans as [$name, $area, $type, $time, $weekdays, $caregiver]) {
            $client = $clients->create($tenant->id, $name, ['phone' => '0244000000'], ['address_line1' => '12 Palm Road', 'area' => $area, 'city' => 'Accra', 'care_needs' => 'Demonstration client'], null);
            $client->update(['status' => 'active']);
            $template = HcVisitTemplate::query()->create([
                'tenant_id' => $tenant->id, 'client_id' => $client->id, 'visit_type_id' => $types[$type]->id, 'weekdays' => $weekdays, 'starts_at' => $time.':00',
                'duration_minutes' => $types[$type]->default_minutes, 'interval_weeks' => 1, 'starts_on' => today()->toDateString(),
                'default_employee_id' => $caregiver === null ? null : $caregivers[$caregiver]->id, 'is_active' => true,
            ]);
            app(ScheduleGenerator::class)->generate($template);
        }
    }
}
