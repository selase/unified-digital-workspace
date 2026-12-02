<?php

declare(strict_types=1);

use App\Modules\HomeCare\Models\HcAvailability;
use App\Modules\HomeCare\Models\HcAvailabilityException;
use App\Modules\HomeCare\Models\HcCaregiver;
use App\Modules\HomeCare\Models\HcClientPreference;
use App\Modules\HomeCare\Models\HcClientScheduling;
use App\Modules\HomeCare\Models\HcEmployeeSkill;
use App\Modules\HomeCare\Models\HcSkill;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Services\ScheduleGenerator;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Services\SchedulingService;
use App\Modules\HrmsCore\Enums\LeaveStatus;
use App\Modules\HrmsCore\Models\Credentials\CredentialType;
use App\Modules\HrmsCore\Models\Credentials\EmployeeCredential;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\HrmsCore\Models\Leave\LeaveCategory;
use App\Modules\HrmsCore\Models\Leave\LeaveRequest;
use Carbon\Carbon;

require_once __DIR__.'/HomeCareTestHelpers.php';

function schedulingFixture(): array
{
    [$user, $tenant] = createHomeCareContext();
    scheduleSetup($tenant);
    $client = activeHomeCareClient($tenant);

    return [$user, $tenant, $client, schedulingMonday(), app(SchedulingService::class)];
}

describe('Blocks nobody can override', function (): void {
    test('someone who is not an active caregiver is blocked', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $visit = visitOn($tenant, $client, $monday);
        $stranger = Employee::factory()->forTenant($tenant->id)->create(['is_active' => true]);
        $off = readyCaregiver($tenant);
        HcCaregiver::query()->where('employee_id', $off->id)->update(['is_active' => false]);

        expect($rules->check($visit, $stranger)->blocks)->toContain('Not an active caregiver.')
            ->and($rules->check($visit, $off)->blocks)->toContain('Not an active caregiver.');
    });

    test('a visit type that needs a skill blocks people without it', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $skill = HcSkill::query()->create(['tenant_id' => $tenant->id, 'name' => 'Hoist']);
        $visit = visitOn($tenant, $client, $monday, overrides: ['type' => visitTypeFor($tenant, 'Hoist transfer', ['required_skill_id' => $skill->id])]);
        $without = readyCaregiver($tenant);
        $with = readyCaregiver($tenant);
        HcEmployeeSkill::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $with->id, 'skill_id' => $skill->id]);

        expect($rules->check($visit, $without)->blocks)->toContain('Missing the skill this visit type needs.')
            ->and($rules->check($visit, $with)->eligible())->toBeTrue();
    });

    test('a credential the visit type needs must be valid on the visit date', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $type = CredentialType::query()->create(['tenant_id' => $tenant->id, 'name' => 'CPR', 'category' => 'training', 'requires_expiry' => true, 'is_required' => false, 'is_active' => true]);
        $visit = visitOn($tenant, $client, $monday, overrides: ['type' => visitTypeFor($tenant, 'Clinical', ['required_credential_type_id' => $type->id])]);
        $none = readyCaregiver($tenant);
        $lapsed = readyCaregiver($tenant);
        $good = readyCaregiver($tenant);
        EmployeeCredential::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $lapsed->id, 'credential_type_id' => $type->id, 'expires_on' => $monday->subDay()->toDateString()]);
        EmployeeCredential::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $good->id, 'credential_type_id' => $type->id, 'expires_on' => $monday->toDateString()]);

        expect($rules->check($visit, $none)->blocks)->toContain('Missing a valid credential this visit type needs.')
            ->and($rules->check($visit, $lapsed)->blocks)->toContain('Missing a valid credential this visit type needs.')
            ->and($rules->check($visit, $good)->eligible())->toBeTrue();
    });

    test('a required credential that has lapsed by the visit date blocks it, though it was valid the day before', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $required = CredentialType::query()->create(['tenant_id' => $tenant->id, 'name' => 'Background check', 'category' => 'clearance', 'requires_expiry' => true, 'is_required' => true, 'is_active' => true]);
        $employee = readyCaregiver($tenant);
        EmployeeCredential::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'credential_type_id' => $required->id, 'expires_on' => $monday->subDay()->toDateString()]);
        $beforeExpiry = visitOn($tenant, $client, $monday->subDays(2));
        $afterExpiry = visitOn($tenant, $client, $monday);

        expect($rules->check($beforeExpiry, $employee)->eligible())->toBeTrue()
            ->and($rules->check($afterExpiry, $employee)->blocks)->toContain('Required credential not valid on this date: Background check.');
    });

    test('approved leave blocks the date but a rejected request does not', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $visit = visitOn($tenant, $client, $monday);
        $onLeave = readyCaregiver($tenant);
        $rejected = readyCaregiver($tenant);
        $category = LeaveCategory::factory()->forTenant($tenant->id)->create();
        LeaveRequest::factory()->forEmployee($onLeave)->forCategory($category)->approved()->create(['approved_start_date' => $monday->subDay()->toDateString(), 'approved_end_date' => $monday->addDay()->toDateString()]);
        LeaveRequest::factory()->forEmployee($rejected)->forCategory($category)->create(['status' => LeaveStatus::Rejected, 'approved_start_date' => $monday->toDateString(), 'approved_end_date' => $monday->toDateString()]);

        expect($rules->check($visit, $onLeave)->blocks)->toContain('On approved leave on this date.')
            ->and($rules->check($visit, $rejected)->eligible())->toBeTrue();
    });

    test('an overlapping visit blocks, back-to-back and cancelled visits do not', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $employee = readyCaregiver($tenant);
        $other = activeHomeCareClient($tenant, 'Kofi Mensah');
        visitOn($tenant, $other, $monday, '09:00', 60, ['status' => HcVisit::ASSIGNED, 'employee_id' => $employee->id]);
        visitOn($tenant, $other, $monday, '11:00', 60, ['status' => HcVisit::CANCELLED, 'employee_id' => $employee->id]);

        expect($rules->check(visitOn($tenant, $client, $monday, '09:30', 60), $employee)->blocks)->toContain('Already has another visit at this time.')
            ->and($rules->check(visitOn($tenant, $client, $monday, '10:00', 60), $employee)->eligible())->toBeTrue()
            ->and($rules->check(visitOn($tenant, $client, $monday, '11:00', 60), $employee)->eligible())->toBeTrue();
    });

    test('a caregiver the client asked to avoid is blocked', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $employee = readyCaregiver($tenant);
        HcClientPreference::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'employee_id' => $employee->id, 'kind' => HcClientPreference::AVOID]);

        expect($rules->check(visitOn($tenant, $client, $monday), $employee)->blocks)->toContain('The client asked not to be sent this caregiver.');
    });
});

describe('Warnings a coordinator can override', function (): void {
    test('availability comes from the weekly pattern and date exceptions', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $visit = visitOn($tenant, $client, $monday, '09:00');
        $none = readyCaregiver($tenant, available: false);
        $free = readyCaregiver($tenant, available: false);
        HcAvailability::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $free->id, 'weekday' => 1, 'starts_at' => '08:00', 'ends_at' => '17:00']);
        $off = readyCaregiver($tenant);
        HcAvailabilityException::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $off->id, 'on_date' => $monday->toDateString(), 'is_available' => false, 'reason' => 'Exam']);
        $short = readyCaregiver($tenant);
        HcAvailabilityException::query()->create(['tenant_id' => $tenant->id, 'employee_id' => $short->id, 'on_date' => $monday->toDateString(), 'is_available' => true, 'starts_at' => '12:00', 'ends_at' => '16:00']);

        expect($rules->check($visit, $none)->warnings)->toContain('No weekly availability has been set up for this caregiver.')
            ->and($rules->check($visit, $free)->warnings)->toBe([])
            ->and($rules->check(visitOn($tenant, $client, $monday, '20:00'), $free)->warnings)->toContain('Outside their weekly availability.')
            ->and($rules->check($visit, $off)->warnings)->toContain('Marked unavailable on this date (Exam).')
            ->and($rules->check($visit, $short)->warnings)->toContain('Outside the hours they are available on this date.');
    });

    test('overtime counts only the same local Monday to Sunday week', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        app(ScheduleSettings::class)->for($tenant->id)->update(['weekly_overtime_minutes' => 100]);
        $employee = readyCaregiver($tenant);
        $other = activeHomeCareClient($tenant, 'Kofi Mensah');
        visitOn($tenant, $other, $monday->subDay(), '22:00', 60, ['status' => HcVisit::ASSIGNED, 'employee_id' => $employee->id]);
        $target = visitOn($tenant, $client, $monday, '14:00', 60);

        expect($rules->check($target, $employee)->warnings)->toBe([])->and($rules->check($target, $employee)->weekMinutes)->toBe(0);

        visitOn($tenant, $other, $monday, '09:00', 60, ['status' => HcVisit::ASSIGNED, 'employee_id' => $employee->id]);
        expect($rules->check($target, $employee)->warnings)->toContain('Would take them over 1 hours this week.');

        app(ScheduleSettings::class)->for($tenant->id)->update(['weekly_overtime_minutes' => null]);
        expect($rules->check($target, $employee)->warnings)->toBe([]);
    });

    test('preferences and gender produce warnings, and a missing gender is reported as not checkable', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $visit = visitOn($tenant, $client, $monday);
        $favourite = readyCaregiver($tenant, ['gender' => 'female']);
        $newcomer = readyCaregiver($tenant, ['gender' => 'male']);
        $unknown = readyCaregiver($tenant, ['gender' => null]);
        HcClientPreference::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'employee_id' => $favourite->id, 'kind' => HcClientPreference::PREFERRED]);
        HcClientScheduling::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'preferred_caregiver_gender' => 'female']);

        $good = $rules->check($visit, $favourite);
        expect($good->warnings)->toBe([])->and($good->preferred)->toBeTrue()
            ->and($rules->check($visit, $newcomer)->warnings)->toContain('Not one of the client\'s preferred caregivers.', 'The client prefers a female caregiver.')
            ->and(implode(' ', $rules->check($visit, $unknown)->warnings))->toContain('cannot be checked');
    });
});

describe('Ranking and assignment', function (): void {
    test('suggestions put preferred first, then continuity, and blocked people last', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $preferred = readyCaregiver($tenant, ['first_name' => 'Zed']);
        $regular = readyCaregiver($tenant, ['first_name' => 'Amy']);
        $stranger = readyCaregiver($tenant, ['first_name' => 'Ben']);
        $blocked = readyCaregiver($tenant, ['first_name' => 'Aaron']);
        HcClientPreference::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'employee_id' => $preferred->id, 'kind' => HcClientPreference::PREFERRED]);
        HcClientPreference::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'employee_id' => $blocked->id, 'kind' => HcClientPreference::AVOID]);
        visitOn($tenant, $client, $monday->subDays(7), '09:00', 60, ['status' => HcVisit::ASSIGNED, 'employee_id' => $regular->id]);

        $order = $rules->suggest(visitOn($tenant, $client, $monday))->map(fn (array $row): string => $row['employee']->first_name)->all();

        expect($order)->toBe(['Zed', 'Amy', 'Ben', 'Aaron']);
    });

    test('assigning past a warning needs an explicit override with a reason, and records it', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $employee = readyCaregiver($tenant, available: false);
        $visit = visitOn($tenant, $client, $monday);

        expect(fn () => $rules->assign($visit, $employee, null))->toThrow(DomainException::class, 'Confirm the warnings and give a reason.')
            ->and(fn () => $rules->assign($visit, $employee, null, true, '  '))->toThrow(DomainException::class);

        $assigned = $rules->assign($visit, $employee, (string) Illuminate\Support\Str::uuid(), true, 'Short notice cover');

        expect($assigned->status)->toBe(HcVisit::ASSIGNED)->and($assigned->employee_id)->toBe($employee->id)
            ->and($assigned->override_reason)->toBe('Short notice cover')->and($assigned->override_warnings)->toContain('No weekly availability has been set up for this caregiver.')
            ->and($assigned->overridden_at)->not->toBeNull();
    });

    test('a block cannot be overridden by anyone', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $employee = readyCaregiver($tenant);
        HcClientPreference::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'employee_id' => $employee->id, 'kind' => HcClientPreference::AVOID]);
        $visit = visitOn($tenant, $client, $monday);

        expect(fn () => $rules->assign($visit, $employee, null, true, 'Please'))->toThrow(DomainException::class, 'asked not to be sent');
        expect($visit->refresh()->status)->toBe(HcVisit::OPEN);
    });

    test('the same caregiver cannot be put on two overlapping visits', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $employee = readyCaregiver($tenant);
        $first = visitOn($tenant, $client, $monday, '09:00', 60);
        $second = visitOn($tenant, activeHomeCareClient($tenant, 'Kofi Mensah'), $monday, '09:30', 60);

        $rules->assign($first, $employee, null);

        expect(fn () => $rules->assign($second, $employee, null))->toThrow(DomainException::class, 'Already has another visit')
            ->and(HcVisit::query()->where('employee_id', $employee->id)->count())->toBe(1);
    });

    test('past and cancelled visits cannot be assigned, and unassigning reopens the visit', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $employee = readyCaregiver($tenant);
        $past = visitOn($tenant, $client, schedulingMonday()->subWeeks(6));
        $cancelled = visitOn($tenant, $client, $monday, '15:00', 60, ['status' => HcVisit::CANCELLED]);

        expect(fn () => $rules->assign($past, $employee, null))->toThrow(DomainException::class, 'already started')
            ->and(fn () => $rules->assign($cancelled, $employee, null))->toThrow(DomainException::class, 'cancelled');

        $visit = $rules->assign(visitOn($tenant, $client, $monday, '10:00'), $employee, null);
        $reopened = $rules->unassign($visit);
        expect($reopened->status)->toBe(HcVisit::OPEN)->and($reopened->employee_id)->toBeNull();
    });

    test('the usual caregiver on a template is assigned only when nothing blocks or warns', function (): void {
        [, $tenant, $client, $monday, $rules] = schedulingFixture();
        $clean = readyCaregiver($tenant);
        $busy = readyCaregiver($tenant, available: false);

        $cleanTemplate = templateFor($tenant, $client, ['weekdays' => [1], 'starts_on' => $monday->toDateString(), 'default_employee_id' => $clean->id]);
        app(ScheduleGenerator::class)->generate($cleanTemplate, Carbon::parse($monday->toDateString()));
        $warned = templateFor($tenant, activeHomeCareClient($tenant, 'Kofi Mensah'), ['weekdays' => [2], 'starts_on' => $monday->toDateString(), 'default_employee_id' => $busy->id]);
        app(ScheduleGenerator::class)->generate($warned, Carbon::parse($monday->toDateString()));

        expect(HcVisit::query()->where('template_id', $cleanTemplate->id)->where('status', HcVisit::ASSIGNED)->count())->toBe(8)
            ->and(HcVisit::query()->where('template_id', $warned->id)->where('status', HcVisit::OPEN)->count())->toBe(8);
    });
});
