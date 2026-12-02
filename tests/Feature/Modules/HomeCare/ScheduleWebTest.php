<?php

declare(strict_types=1);

use App\Modules\HomeCare\Models\HcClientPreference;
use App\Modules\HomeCare\Models\HcClientScheduling;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitTemplate;
use App\Modules\HomeCare\Services\SchedulingService;
use Carbon\CarbonImmutable;

require_once __DIR__.'/HomeCareTestHelpers.php';

function boardFixture(): array
{
    [$user, $tenant] = createHomeCareContext();
    scheduleSetup($tenant);
    $client = activeHomeCareClient($tenant);

    return [$user, $tenant, $client, schedulingMonday()];
}

describe('Schedule screens', function (): void {
    test('the board shows a week by caregiver and by client with open visits listed', function (): void {
        [$user, $tenant, $client, $monday] = boardFixture();
        $employee = readyCaregiver($tenant, ['first_name' => 'Abena', 'last_name' => 'Owusu']);
        $assigned = app(SchedulingService::class)->assign(visitOn($tenant, $client, $monday, '09:00'), $employee, null);
        $open = visitOn($tenant, $client, $monday->addDay(), '10:00');

        $byCaregiver = $this->actingAs($user)->get(route('home-care.schedule.board', ['week' => $monday->toDateString()]));
        $byCaregiver->assertOk()->assertSee('Abena Owusu')->assertSee('Esi Boateng')->assertSee('09:00–10:00')->assertSee('1 open visit(s) this week')->assertSee(route('home-care.schedule.visit', $open->uuid), false);

        $byClient = $this->actingAs($user)->get(route('home-care.schedule.board', ['week' => $monday->toDateString(), 'mode' => 'clients']));
        $byClient->assertOk()->assertSee('Esi Boateng')->assertSee('Abena Owusu')->assertSee('Open');
        expect($assigned->employee_id)->toBe($employee->id);
    });

    test('the board filters by area and visit type, and warns beyond the generation window', function (): void {
        [$user, $tenant, $client, $monday] = boardFixture();
        $other = activeHomeCareClient($tenant, 'Kofi Mensah');
        $other->update(['area' => 'Tema']);
        visitOn($tenant, $client, $monday, '09:00');
        visitOn($tenant, $other, $monday, '11:00');

        $response = $this->actingAs($user)->get(route('home-care.schedule.board', ['week' => $monday->toDateString(), 'mode' => 'clients', 'area' => 'Tema']));
        $response->assertSee('Kofi Mensah')->assertSee('11:00–12:00')->assertDontSee('09:00–10:00');

        $this->actingAs($user)->get(route('home-care.schedule.board', ['week' => CarbonImmutable::now('America/New_York')->addWeeks(30)->toDateString()]))->assertSee('only generated a few weeks ahead');
    });

    test('the board asks for a timezone before anything can be scheduled', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $tenant->update(['country' => 'United States']);
        App\Modules\HomeCare\Models\HcSetting::query()->where('tenant_id', $tenant->id)->delete();

        $this->actingAs($user)->get(route('home-care.schedule.board'))->assertOk()->assertSee('Choose your timezone');
    });

    test('the visit panel explains who can go and why, and logs the access', function (): void {
        [$user, $tenant, $client, $monday] = boardFixture();
        $free = readyCaregiver($tenant, ['first_name' => 'Abena']);
        $busy = readyCaregiver($tenant, ['first_name' => 'Kwame']);
        $visit = visitOn($tenant, $client, $monday, '09:00');
        HcClientPreference::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'employee_id' => $busy->id, 'kind' => HcClientPreference::AVOID]);

        $this->actingAs($user)->get(route('home-care.schedule.visit', $visit->uuid))->assertOk()
            ->assertSeeInOrder(['Abena', 'Free and eligible', 'Kwame', 'The client asked not to be sent this caregiver.']);

        expect(App\Modules\Beneficiaries\Models\BenAccessLog::query()->where('beneficiary_id', $client->beneficiary_id)->where('action', 'viewed')->exists())->toBeTrue();
        expect($free->id)->not->toBe($busy->id);
    });

    test('the schedule never shows door codes', function (): void {
        [$user, $tenant, $client, $monday] = boardFixture();
        $client->update(['access_instructions' => 'Gate code 9981']);
        $visit = visitOn($tenant, $client, $monday);

        $this->actingAs($user)->get(route('home-care.schedule.board', ['week' => $monday->toDateString()]))->assertDontSee('9981');
        $this->actingAs($user)->get(route('home-care.schedule.visit', $visit->uuid))->assertDontSee('9981');
        $this->actingAs($user)->get(route('home-care.schedule.open'))->assertOk()->assertDontSee('9981');
    });

    test('the open visits list shows the next two weeks only', function (): void {
        [$user, $tenant, $client] = boardFixture();
        $soon = CarbonImmutable::now('America/New_York')->addDays(3)->startOfDay();
        visitOn($tenant, $client, $soon, '09:00');
        visitOn($tenant, activeHomeCareClient($tenant, 'Kofi Mensah'), $soon->addDays(30), '09:00');

        $this->actingAs($user)->get(route('home-care.schedule.open'))->assertOk()->assertSee('1 open')->assertSee('Esi Boateng')->assertDontSee('Kofi Mensah');
    });

    test('schedule pages need the schedule permission', function (): void {
        [$user, $tenant, $client, $monday] = boardFixture();
        $visit = visitOn($tenant, $client, $monday);
        $user->revokePermissionTo(['homecare.schedule.view', 'homecare.schedule.manage']);

        foreach ([route('home-care.schedule.board'), route('home-care.schedule.open'), route('home-care.schedule.visit', $visit->uuid), route('home-care.schedule.setup')] as $url) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }
        $this->actingAs($user)->get(route('home-care.clients.show', $client->uuid))->assertOk()->assertDontSee('Recurring visits');
    });

    test('the client page shows recurring and upcoming visits and saves preferences', function (): void {
        [$user, $tenant, $client, $monday] = boardFixture();
        $favourite = readyCaregiver($tenant, ['first_name' => 'Abena']);
        $avoided = readyCaregiver($tenant, ['first_name' => 'Kwame']);
        templateFor($tenant, $client, ['weekdays' => [1], 'starts_on' => $monday->toDateString()]);
        visitOn($tenant, $client, $monday, '09:00');

        $this->actingAs($user)->get(route('home-care.clients.show', $client->uuid))->assertOk()->assertSee('Recurring visits')->assertSee('Personal care')->assertSee('Upcoming visits')->assertSee('Add one-off visit')->assertSee('Save changes')->assertSee('Do not send');

        $this->actingAs($user)->post(route('home-care.clients.scheduling', $client->uuid), ['pref' => [$favourite->id => 'preferred', $avoided->id => 'avoid'], 'preferred_caregiver_gender' => 'female'])->assertSessionHas('success');
        expect(HcClientPreference::query()->where('client_id', $client->id)->pluck('kind', 'employee_id')->all())->toBe([$favourite->id => 'preferred', $avoided->id => 'avoid'])
            ->and(HcClientScheduling::query()->where('client_id', $client->id)->value('preferred_caregiver_gender'))->toBe('female')
            ->and(HcVisitTemplate::query()->count())->toBe(1)->and(HcVisit::query()->count())->toBe(1);
    });
});
