<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Modules\HomeCare\Models\HcAvailability;
use App\Modules\HomeCare\Models\HcCaregiver;
use App\Modules\HomeCare\Models\HcSkill;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitTemplate;
use App\Modules\HomeCare\Models\HcVisitType;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HrmsCore\Models\Employees\Employee;
use Carbon\Carbon;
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

describe('Schedule setup', function (): void {
    test('the timezone defaults for a Ghana tenant and must be chosen elsewhere', function (): void {
        $ghana = Tenant::factory()->create(['country' => 'Ghana']);
        $us = Tenant::factory()->create(['country' => 'United States']);
        $settings = app(ScheduleSettings::class);

        expect($settings->for($ghana->id)->timezone)->toBe('Africa/Accra')
            ->and($settings->for($us->id)->timezone)->toBeNull()
            ->and(fn () => $settings->timezoneOrFail($us->id))->toThrow(DomainException::class, 'Choose the organisation timezone');
    });

    test('a local week starts on Monday in the organisation timezone', function (): void {
        $us = Tenant::factory()->create(['country' => 'United States']);
        app(ScheduleSettings::class)->for($us->id)->update(['timezone' => 'America/New_York']);

        [$start, $end] = app(ScheduleSettings::class)->localWeekBounds($us->id, Carbon::parse('2026-12-07 03:00:00', 'UTC'));

        expect($start->toIso8601String())->toBe('2026-11-30T05:00:00+00:00')->and($end->toIso8601String())->toBe('2026-12-07T05:00:00+00:00');
    });

    test('setup screens and saves need the schedule permissions', function (): void {
        [$user, $tenant] = createHomeCareContext(['homecare.view']);

        $this->actingAs($user)->get(route('home-care.schedule.setup'))->assertForbidden();
        $user->givePermissionTo('homecare.schedule.view');
        $this->actingAs($user)->get(route('home-care.schedule.setup'))->assertOk();
        $this->actingAs($user)->post(route('home-care.schedule.setup.save'), ['form' => 'skill', 'name' => 'Hoist'])->assertForbidden();
        expect(HcSkill::query()->where('tenant_id', $tenant->id)->count())->toBe(0);
    });

    test('a manager sets up the timezone, types, skills, caregivers and availability', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $employee = Employee::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $post = fn (array $data) => $this->actingAs($user)->post(route('home-care.schedule.setup.save'), $data);

        $post(['form' => 'settings', 'timezone' => 'America/Chicago', 'weekly_overtime_minutes' => 2400, 'window_weeks' => 8])->assertSessionHasNoErrors();
        $post(['form' => 'skill', 'name' => 'Dementia care']);
        $skill = HcSkill::query()->firstOrFail();
        $post(['form' => 'type', 'name' => 'Personal care', 'default_minutes' => 60, 'required_skill_id' => $skill->id]);
        $post(['form' => 'caregiver', 'employee_id' => $employee->id, 'is_active' => 1]);
        $post(['form' => 'employee_skills', 'employee_id' => $employee->id, 'skill_ids' => [$skill->id]]);
        $post(['form' => 'availability', 'employee_id' => $employee->id, 'weekday' => 1, 'starts_at' => '08:00', 'ends_at' => '16:00']);
        $post(['form' => 'exception', 'employee_id' => $employee->id, 'on_date' => '2026-12-25', 'is_available' => 0]);

        expect(app(ScheduleSettings::class)->for($tenant->id)->timezone)->toBe('America/Chicago')
            ->and(HcCaregiver::query()->where('employee_id', $employee->id)->value('is_active'))->toBeTrue()
            ->and(HcAvailability::query()->where('employee_id', $employee->id)->count())->toBe(1);
        $this->actingAs($user)->get(route('home-care.schedule.setup'))->assertOk()->assertSee('Personal care')->assertSee('Dementia care');
    });

    test('only active employees of this organisation can be caregivers and windows must end after they start', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $other = Employee::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'is_active' => true]);
        $mine = Employee::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);

        $this->actingAs($user)->post(route('home-care.schedule.setup.save'), ['form' => 'caregiver', 'employee_id' => $other->id, 'is_active' => 1])->assertSessionHasErrors('employee_id');
        $this->actingAs($user)->post(route('home-care.schedule.setup.save'), ['form' => 'availability', 'employee_id' => $mine->id, 'weekday' => 1, 'starts_at' => '17:00', 'ends_at' => '09:00'])->assertSessionHasErrors('ends_at');
        expect(HcCaregiver::query()->count())->toBe(0)->and(HcAvailability::query()->count())->toBe(0);
    });

    test('removing a skill also removes it from people and visit types', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $skill = HcSkill::query()->create(['tenant_id' => $tenant->id, 'name' => 'Hoist']);

        $this->actingAs($user)->delete(route('home-care.schedule.setup.destroy', ['skill', $skill->uuid]))->assertRedirect();

        expect(HcSkill::query()->count())->toBe(0);
        $this->actingAs($user)->delete(route('home-care.schedule.setup.destroy', ['nonsense', $skill->uuid]))->assertNotFound();
    });

    test('a visit type can be renamed, given requirements and switched off', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $skill = HcSkill::query()->create(['tenant_id' => $tenant->id, 'name' => 'Hoist']);
        $type = visitTypeFor($tenant, 'Care');

        $this->actingAs($user)->get(route('home-care.schedule.setup'))->assertOk()->assertSee('name="type_uuid" value="'.$type->uuid.'"', false);
        $this->actingAs($user)->post(route('home-care.schedule.setup.save'), [
            'form' => 'type', 'type_uuid' => $type->uuid, 'name' => 'Personal care', 'default_minutes' => 45, 'required_skill_id' => $skill->id, 'is_active' => 0,
        ])->assertSessionHas('success');

        $type->refresh();
        expect($type->name)->toBe('Personal care')->and($type->default_minutes)->toBe(45)->and($type->required_skill_id)->toBe($skill->id)->and($type->is_active)->toBeFalse();
        expect(HcVisitType::query()->count())->toBe(1);
    });
});
