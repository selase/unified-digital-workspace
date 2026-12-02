<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Services\ClientService;
use App\Modules\HomeCare\Services\ScheduleSetup;
use App\Modules\HomeCare\Services\VisitService;
use App\Modules\HrmsCore\Models\Employees\Employee;

require_once __DIR__.'/HomeCareTestHelpers.php';

function operationsFixture(): array
{
    [$user, $tenant] = createHomeCareContext();
    scheduleSetup($tenant);

    return [$user, $tenant, activeHomeCareClient($tenant), schedulingMonday()];
}

describe('Visit operations', function (): void {
    test('a one-off visit can be added for the future, and late entries are flagged', function (): void {
        [$user, $tenant, $client, $monday] = operationsFixture();
        $type = visitTypeFor($tenant);

        $this->actingAs($user)->post(route('home-care.visits.store', $client->uuid), [
            'visit_type_uuid' => $type->uuid, 'date' => $monday->toDateString(), 'time' => '10:00', 'minutes' => 45, 'notes' => 'Shopping help',
        ])->assertSessionHas('success');
        $this->actingAs($user)->post(route('home-care.visits.store', $client->uuid), [
            'visit_type_uuid' => $type->uuid, 'date' => $monday->subWeeks(10)->toDateString(), 'time' => '10:00', 'minutes' => 45,
        ])->assertSessionHas('success');

        $future = HcVisit::query()->where('notes', 'Shopping help')->firstOrFail();
        expect($future->entered_late)->toBeFalse()->and($future->starts_at->diffInMinutes($future->ends_at))->toBe(45.0)->and($future->template_id)->toBeNull()
            ->and(HcVisit::query()->where('entered_late', true)->count())->toBe(1);
    });

    test('rescheduling re-checks an assigned visit and changes nothing when it fails', function (): void {
        [, $tenant, $client, $monday] = operationsFixture();
        $employee = readyCaregiver($tenant);
        $visits = app(VisitService::class);
        $first = app(App\Modules\HomeCare\Services\SchedulingService::class)->assign(visitOn($tenant, $client, $monday, '09:00'), $employee, null);
        visitOn($tenant, activeHomeCareClient($tenant, 'Kofi Mensah'), $monday, '13:00', 60, ['status' => HcVisit::ASSIGNED, 'employee_id' => $employee->id]);
        $originalStart = $first->starts_at->copy();

        expect(fn () => $visits->reschedule($first, $visits->localTime($tenant->id, $monday->toDateString(), '13:30'), 60, null))->toThrow(DomainException::class, 'Already has another visit');
        expect($first->refresh()->starts_at->equalTo($originalStart))->toBeTrue()->and($first->edited_by_hand)->toBeFalse();

        $moved = $visits->reschedule($first, $visits->localTime($tenant->id, $monday->toDateString(), '11:00'), 90, null);
        expect($moved->edited_by_hand)->toBeTrue()->and($moved->status)->toBe(HcVisit::ASSIGNED)->and($moved->starts_at->diffInMinutes($moved->ends_at))->toBe(90.0);
    });

    test('moving a visit through the screen changes its time and reports a clash', function (): void {
        [$user, $tenant, $client, $monday] = operationsFixture();
        $employee = readyCaregiver($tenant);
        $visit = app(App\Modules\HomeCare\Services\SchedulingService::class)->assign(visitOn($tenant, $client, $monday, '09:00'), $employee, null);
        visitOn($tenant, activeHomeCareClient($tenant, 'Kofi Mensah'), $monday, '13:00', 60, ['status' => HcVisit::ASSIGNED, 'employee_id' => $employee->id]);

        $this->actingAs($user)->post(route('home-care.visits.reschedule', $visit->uuid), ['date' => $monday->toDateString(), 'time' => '13:30', 'minutes' => 60])->assertSessionHas('error');
        $this->actingAs($user)->post(route('home-care.visits.reschedule', $visit->uuid), ['date' => $monday->toDateString(), 'time' => '11:00', 'minutes' => 60])->assertSessionHas('success');

        expect($visit->refresh()->starts_at->timezone('America/New_York')->format('H:i'))->toBe('11:00');
    });

    test('cancelling needs a listed reason, and a cancelled visit can be reopened', function (): void {
        [$user, $tenant, $client, $monday] = operationsFixture();
        $employee = readyCaregiver($tenant);
        $visit = app(App\Modules\HomeCare\Services\SchedulingService::class)->assign(visitOn($tenant, $client, $monday), $employee, null);

        $this->actingAs($user)->post(route('home-care.visits.cancel', $visit->uuid), ['reason' => 'because'])->assertSessionHas('error');
        expect($visit->refresh()->status)->toBe(HcVisit::ASSIGNED);

        $this->actingAs($user)->post(route('home-care.visits.cancel', $visit->uuid), ['reason' => 'hospital_stay'])->assertSessionHas('success');
        expect($visit->refresh()->status)->toBe(HcVisit::CANCELLED)->and($visit->cancel_reason)->toBe('hospital_stay');

        $this->actingAs($user)->post(route('home-care.visits.reopen', $visit->uuid))->assertSessionHas('success');
        expect($visit->refresh()->status)->toBe(HcVisit::OPEN)->and($visit->employee_id)->toBeNull()->and($visit->cancel_reason)->toBeNull();
    });

    test('assigning through the screen respects blocks and overrides', function (): void {
        [$user, $tenant, $client, $monday] = operationsFixture();
        $employee = readyCaregiver($tenant, available: false);
        $visit = visitOn($tenant, $client, $monday);

        $this->actingAs($user)->post(route('home-care.visits.assign', $visit->uuid), ['employee_id' => $employee->id])->assertSessionHas('error');
        expect($visit->refresh()->status)->toBe(HcVisit::OPEN);

        $this->actingAs($user)->post(route('home-care.visits.assign', $visit->uuid), ['employee_id' => $employee->id, 'override' => 1, 'override_reason' => 'Covering a sick colleague'])->assertSessionHas('success');
        expect($visit->refresh()->employee_id)->toBe($employee->id)->and($visit->override_reason)->toBe('Covering a sick colleague');

        $this->actingAs($user)->post(route('home-care.visits.unassign', $visit->uuid))->assertSessionHas('success');
        expect($visit->refresh()->status)->toBe(HcVisit::OPEN);
    });

    test('pausing a client cancels untouched future visits and flags assigned ones', function (): void {
        [, $tenant, $client, $monday] = operationsFixture();
        $employee = readyCaregiver($tenant);
        $untouched = visitOn($tenant, $client, $monday, '09:00');
        $edited = visitOn($tenant, $client, $monday, '11:00', 60, ['edited_by_hand' => true]);
        $assigned = app(App\Modules\HomeCare\Services\SchedulingService::class)->assign(visitOn($tenant, $client, $monday, '14:00'), $employee, null);

        app(ClientService::class)->setStatus($client, 'paused', null);

        expect($untouched->refresh()->status)->toBe(HcVisit::CANCELLED)->and($untouched->cancel_reason)->toBe('client_paused')
            ->and($edited->refresh()->status)->toBe(HcVisit::OPEN)
            ->and($assigned->refresh()->status)->toBe(HcVisit::ASSIGNED)->and($assigned->needs_attention)->toBe('The client is paused.');
    });

    test('switching a caregiver off, or deactivating the employee, reopens their future visits only', function (): void {
        [, $tenant, $client, $monday] = operationsFixture();
        $scheduling = app(App\Modules\HomeCare\Services\SchedulingService::class);
        $first = readyCaregiver($tenant);
        $second = readyCaregiver($tenant);
        $future = $scheduling->assign(visitOn($tenant, $client, $monday), $first, null);
        $secondVisit = $scheduling->assign(visitOn($tenant, $client, $monday, '11:00'), $second, null);
        $past = visitOn($tenant, $client, $monday->subWeeks(8), '09:00', 60, ['status' => HcVisit::ASSIGNED, 'employee_id' => $first->id]);

        app(ScheduleSetup::class)->setCaregiver($tenant->id, $first->id, false);
        Employee::query()->whereKey($second->id)->firstOrFail()->update(['is_active' => false]);

        expect($future->refresh()->status)->toBe(HcVisit::OPEN)->and($future->employee_id)->toBeNull()
            ->and($secondVisit->refresh()->status)->toBe(HcVisit::OPEN)
            ->and($past->refresh()->status)->toBe(HcVisit::ASSIGNED);
    });

    test('every visit action needs the manage permission and stays inside the organisation', function (): void {
        [$user, $tenant, $client, $monday] = operationsFixture();
        $visit = visitOn($tenant, $client, $monday);
        $foreign = Tenant::factory()->create();
        scheduleSetup($foreign);
        $foreignVisit = visitOn($foreign, activeHomeCareClient($foreign, 'Kofi Mensah'), $monday);

        $this->actingAs($user)->post(route('home-care.visits.cancel', $foreignVisit->uuid), ['reason' => 'other'])->assertNotFound();
        expect($foreignVisit->refresh()->status)->toBe(HcVisit::OPEN);

        $user->revokePermissionTo('homecare.schedule.manage');
        foreach (['cancel' => ['reason' => 'other'], 'reopen' => [], 'unassign' => [], 'assign' => ['employee_id' => 1], 'reschedule' => ['date' => $monday->toDateString(), 'time' => '09:00', 'minutes' => 60]] as $action => $data) {
            $this->actingAs($user)->post(route('home-care.visits.'.$action, $visit->uuid), $data)->assertForbidden();
        }
        $this->actingAs($user)->post(route('home-care.visits.store', $client->uuid), ['visit_type_uuid' => 'x', 'date' => $monday->toDateString(), 'time' => '09:00', 'minutes' => 60])->assertForbidden();
    });
});
