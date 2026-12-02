<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Beneficiaries\Models\BenAccessLog;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitEvent;
use App\Modules\HomeCare\Models\HcVisitIncident;
use App\Modules\HomeCare\Services\ScheduleSettings;

require_once __DIR__.'/HomeCareTestHelpers.php';

function reviewFixture(array $overrides = []): array
{
    [$user, $tenant] = createHomeCareContext();
    scheduleSetup($tenant);
    $client = activeHomeCareClient($tenant);
    $employee = readyCaregiver($tenant);
    $visit = liveVisit($tenant, $client, $employee, 180, 60, [
        'checked_in_at' => now()->subMinutes(178), 'checked_out_at' => now()->subMinutes(100), 'worked_minutes' => 78, 'outcome' => HcVisit::OUTCOME_COMPLETED,
        'review_status' => HcVisit::REVIEW_NEEDS, 'review_reasons' => ['long_visit'], ...$overrides,
    ]);

    return [$user, $tenant, $client, $employee, $visit];
}

describe('Reviewing visits', function (): void {
    test('the review list shows what needs a look, why, and who delivered it', function (): void {
        [$user, , , $employee] = reviewFixture();

        $this->actingAs($user)->get(route('home-care.review.index'))->assertOk()->assertSee('Esi Boateng')->assertSee('Longer than booked')->assertSee(mb_trim($employee->first_name.' '.$employee->last_name))->assertSee('Waiting for review (1)');
    });

    test('approving pays the worked minutes and is logged against the client', function (): void {
        [$user, , $client, , $visit] = reviewFixture();

        $this->actingAs($user)->post(route('home-care.review.approve', $visit->uuid), ['note' => 'Client needed extra help'])->assertSessionHas('success');

        $visit->refresh();
        expect($visit->review_status)->toBe(HcVisit::REVIEW_APPROVED)->and($visit->approved_minutes)->toBe(78)->and($visit->review_note)->toBe('Client needed extra help')->and($visit->reviewed_by)->toBe((string) $user->uuid)
            ->and(BenAccessLog::query()->where('beneficiary_id', $client->beneficiary_id)->where('action', 'reviewed')->count())->toBe(1);
    });

    test('adjusting and rejecting need a note and set the minutes', function (): void {
        [$user, , , , $visit] = reviewFixture();

        $this->actingAs($user)->post(route('home-care.review.adjust', $visit->uuid), ['minutes' => 60])->assertSessionHasErrors('note');
        $this->actingAs($user)->post(route('home-care.review.adjust', $visit->uuid), ['minutes' => 60, 'note' => 'Booked length'])->assertSessionHas('success');
        expect($visit->refresh()->review_status)->toBe(HcVisit::REVIEW_ADJUSTED)->and($visit->approved_minutes)->toBe(60);

        $this->actingAs($user)->post(route('home-care.review.reopen', $visit->uuid))->assertSessionHas('success');
        expect($visit->refresh()->review_status)->toBe(HcVisit::REVIEW_NEEDS)->and($visit->review_reasons)->toContain('reopened');

        $this->actingAs($user)->post(route('home-care.review.reject', $visit->uuid), ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAs($user)->post(route('home-care.review.reject', $visit->uuid), ['note' => 'Not the visit that was booked'])->assertSessionHas('success');
        expect($visit->refresh()->review_status)->toBe(HcVisit::REVIEW_REJECTED)->and($visit->approved_minutes)->toBe(0);
    });

    test('a visit nobody worked cannot be approved as worked', function (): void {
        [$user, , , , $visit] = reviewFixture(['checked_in_at' => null, 'checked_out_at' => null, 'worked_minutes' => null, 'outcome' => HcVisit::OUTCOME_MISSED, 'review_reasons' => ['not_started']]);

        $this->actingAs($user)->post(route('home-care.review.approve', $visit->uuid))->assertSessionHas('error');
        expect($visit->refresh()->review_status)->toBe(HcVisit::REVIEW_NEEDS);
    });

    test('a coordinator can record a visit by hand, and it is approved with the reason kept', function (): void {
        [$user, , , , $visit] = reviewFixture(['checked_in_at' => null, 'checked_out_at' => null, 'worked_minutes' => null, 'outcome' => HcVisit::OUTCOME_MISSED, 'review_reasons' => ['not_started']]);
        $date = $visit->starts_at->copy()->timezone('America/New_York');

        $this->actingAs($user)->post(route('home-care.review.manual', $visit->uuid), ['date' => $date->toDateString(), 'in_time' => '10:00', 'out_time' => '09:00', 'reason' => 'x'])->assertSessionHas('error');
        $this->actingAs($user)->post(route('home-care.review.manual', $visit->uuid), ['date' => $date->toDateString(), 'in_time' => '10:00', 'out_time' => '11:05', 'reason' => 'Caregiver phoned in after a flat battery'])->assertSessionHas('success');

        $visit->refresh();
        expect($visit->manual_entry)->toBeTrue()->and($visit->worked_minutes)->toBe(65)->and($visit->approved_minutes)->toBe(65)->and($visit->review_status)->toBe(HcVisit::REVIEW_APPROVED)
            ->and($visit->review_note)->toBe('Caregiver phoned in after a flat battery')->and($visit->outcome)->toBe(HcVisit::OUTCOME_COMPLETED);
    });

    test('nobody can decide a visit they delivered', function (): void {
        [$user, $tenant, $client] = reviewFixture();
        $mine = readyCaregiver($tenant, ['user_id' => $user->id]);
        $own = liveVisit($tenant, $client, $mine, 120, 60, ['checked_in_at' => now()->subMinutes(118), 'checked_out_at' => now()->subMinutes(40), 'worked_minutes' => 78, 'outcome' => HcVisit::OUTCOME_COMPLETED, 'review_status' => HcVisit::REVIEW_NEEDS, 'review_reasons' => ['long_visit']]);
        $incident = HcVisitIncident::query()->create(['tenant_id' => $tenant->id, 'visit_id' => $own->id, 'kind' => 'other', 'note' => 'x', 'reported_at' => now(), 'reported_by_employee_id' => $mine->id]);

        foreach (['approve' => [], 'adjust' => ['minutes' => 60, 'note' => 'x'], 'reject' => ['note' => 'x'], 'manual' => ['date' => today()->toDateString(), 'in_time' => '09:00', 'out_time' => '10:00', 'reason' => 'x']] as $action => $data) {
            $this->actingAs($user)->post(route('home-care.review.'.$action, $own->uuid), $data)->assertSessionHas('error');
        }
        $this->actingAs($user)->post(route('home-care.incidents.acknowledge', $incident->uuid))->assertSessionHas('error');
        $this->actingAs($user)->post(route('home-care.incidents.close', $incident->uuid), ['note' => 'x'])->assertSessionHas('error');

        expect($own->refresh()->review_status)->toBe(HcVisit::REVIEW_NEEDS)->and($incident->refresh()->status)->toBe(HcVisitIncident::OPEN);
        $this->actingAs($user)->get(route('home-care.review.index'))->assertSee('needs a second reviewer');
        $this->actingAs($user)->get(route('home-care.review.show', $own->uuid))->assertOk()->assertSee('another reviewer must decide it')->assertDontSee('Approve as worked');
    });

    test('incidents can be acknowledged and closed with a resolution', function (): void {
        [$user, $tenant, , $employee, $visit] = reviewFixture();
        $incident = HcVisitIncident::query()->create(['tenant_id' => $tenant->id, 'visit_id' => $visit->id, 'kind' => 'injury_or_fall', 'note' => 'Slipped', 'reported_at' => now(), 'reported_by_employee_id' => $employee->id]);

        $this->actingAs($user)->get(route('home-care.review.index'))->assertSee('Injury or fall')->assertSee('Slipped');
        $this->actingAs($user)->post(route('home-care.incidents.acknowledge', $incident->uuid))->assertSessionHas('success');
        expect($incident->refresh()->status)->toBe(HcVisitIncident::ACKNOWLEDGED);

        $this->actingAs($user)->post(route('home-care.incidents.close', $incident->uuid), ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAs($user)->post(route('home-care.incidents.close', $incident->uuid), ['note' => 'Client checked by a nurse'])->assertSessionHas('success');
        expect($incident->refresh()->status)->toBe(HcVisitIncident::CLOSED)->and($incident->resolution_note)->toBe('Client checked by a nurse');
    });

    test('work the system refused is listed for a reviewer, with the visit and the reason', function (): void {
        [$user, $tenant, $client, $employee, $visit] = reviewFixture();
        $other = readyCaregiver($tenant);
        visitEvent($visit, $other, 'check_in', 2);

        $this->actingAs($user)->get(route('home-care.review.index'))->assertSee('Work that could not be applied (1)')->assertSee('reassigned');
        $this->actingAs($user)->get(route('home-care.review.show', $visit->uuid))->assertOk()->assertSee('refused')->assertSee('check in');
        expect(HcVisitEvent::query()->where('accepted', false)->count())->toBe(1);
    });

    test('the review pages need the review permission', function (): void {
        [$user, , , , $visit] = reviewFixture();
        $user->revokePermissionTo('homecare.visits.review');

        $this->actingAs($user)->get(route('home-care.review.index'))->assertForbidden();
        $this->actingAs($user)->get(route('home-care.review.show', $visit->uuid))->assertForbidden();
        foreach (['approve', 'adjust', 'reject', 'reopen', 'manual'] as $action) {
            $this->actingAs($user)->post(route('home-care.review.'.$action, $visit->uuid), [])->assertForbidden();
        }
    });

    test('the board shows how many visits need review and each visit\'s state', function (): void {
        [$user, $tenant, , $employee] = reviewFixture();
        $monday = schedulingMonday();
        visitOn($tenant, activeHomeCareClient($tenant, 'Ama Serwaa'), $monday, '09:00', 60, ['status' => HcVisit::ASSIGNED, 'employee_id' => $employee->id, 'outcome' => HcVisit::OUTCOME_COMPLETED, 'review_status' => HcVisit::REVIEW_NEEDS]);

        $this->actingAs($user)->get(route('home-care.schedule.board', ['week' => $monday->toDateString()]))->assertOk()->assertSee('2 visit(s) need review')->assertSee('done')->assertSee('(review)');
    });
});

describe('Visit rules and caregiver access in setup', function (): void {
    test('the visit rules save and are validated', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $form = ['form' => 'visit_settings', 'location_mode' => 'optional', 'late_after_minutes' => 10, 'missed_after_minutes' => 45, 'duration_tolerance_percent' => 25, 'early_checkin_minutes' => 20, 'checkout_grace_minutes' => 40, 'location_retention_days' => 90];

        $this->actingAs($user)->post(route('home-care.schedule.setup.save'), [...$form, 'missed_after_minutes' => 5])->assertSessionHasErrors('missed_after_minutes');
        $this->actingAs($user)->post(route('home-care.schedule.setup.save'), [...$form, 'location_mode' => 'always'])->assertSessionHasErrors('location_mode');
        $this->actingAs($user)->post(route('home-care.schedule.setup.save'), $form)->assertSessionHas('success');

        $settings = app(ScheduleSettings::class)->for($tenant->id)->refresh();
        expect($settings->location_mode)->toBe('optional')->and($settings->late_after_minutes)->toBe(10)->and($settings->duration_tolerance_percent)->toBe(25)->and($settings->location_retention_days)->toBe(90);
    });

    test('app access goes to the user linked to the caregiver and is refused when nobody is linked', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $linkedUser = User::factory()->create();
        $linked = readyCaregiver($tenant, ['user_id' => $linkedUser->id]);
        $unlinked = readyCaregiver($tenant);

        $this->actingAs($user)->post(route('home-care.schedule.setup.save'), ['form' => 'caregiver_access', 'employee_id' => $unlinked->id, 'grant' => 1])->assertSessionHasErrors('employee_id');
        $this->actingAs($user)->post(route('home-care.schedule.setup.save'), ['form' => 'caregiver_access', 'employee_id' => $linked->id, 'grant' => 1])->assertSessionHas('success');

        setPermissionsTeamId($tenant->id);
        $linkedUser = $linkedUser->fresh();
        expect($linkedUser->hasRole('Caregiver'))->toBeTrue()->and($linkedUser->can('homecare.visits.own'))->toBeTrue()->and($linkedUser->can('homecare.schedule.view'))->toBeFalse();
        $this->actingAs($user)->get(route('home-care.schedule.setup'))->assertOk()->assertSee('has access')->assertSee('no user account linked in HR');

        $this->actingAs($user)->post(route('home-care.schedule.setup.save'), ['form' => 'caregiver_access', 'employee_id' => $linked->id, 'grant' => 0])->assertSessionHas('success');
        setPermissionsTeamId($tenant->id);
        expect($linkedUser->fresh()->hasRole('Caregiver'))->toBeFalse();
    });
});
