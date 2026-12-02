<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Modules\Beneficiaries\Models\BenAccessLog;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitEvent;

require_once __DIR__.'/HomeCareTestHelpers.php';

function caregiverFixture(array $permissions = ['homecare.visits.own']): array
{
    [$user, $tenant] = createHomeCareContext($permissions);
    scheduleSetup($tenant);
    $client = activeHomeCareClient($tenant);
    $me = readyCaregiver($tenant, ['user_id' => $user->id]);

    return [$user, $tenant, $client, $me];
}

function syncEvents(array $events): array
{
    return array_map(fn (array $e): array => ['payload' => [], 'offline' => false, ...$e], $events);
}

describe('The caregiver area', function (): void {
    test('a caregiver sees only their own visits', function (): void {
        [$user, $tenant, $client, $me] = caregiverFixture();
        $other = readyCaregiver($tenant);
        $mine = liveVisit($tenant, $client, $me, -30);
        liveVisit($tenant, activeHomeCareClient($tenant, 'Kofi Mensah'), $other, -30);

        $this->actingAs($user)->get(route('home-care.my.today'))->assertOk()->assertSee($mine->uuid)->assertSee('Esi')->assertDontSee('Kofi');
    });

    test('someone with no caregiver profile, or without the permission, is turned away', function (): void {
        [$user, $tenant] = createHomeCareContext(['homecare.visits.own']);
        $this->actingAs($user)->get(route('home-care.my.today'))->assertForbidden();

        [$other] = caregiverFixture(['homecare.view']);
        $this->actingAs($other)->get(route('home-care.my.today'))->assertForbidden();
        expect($tenant->id)->not->toBeEmpty();
    });

    test('another caregiver\'s visit and another organisation\'s visit are not found', function (): void {
        [$user, $tenant, $client, $me] = caregiverFixture();
        $theirs = liveVisit($tenant, $client, readyCaregiver($tenant), -30);
        $foreign = Tenant::factory()->create();
        scheduleSetup($foreign);
        $foreignVisit = liveVisit($foreign, activeHomeCareClient($foreign, 'Ama Serwaa'), readyCaregiver($foreign), -30);

        $this->actingAs($user)->get(route('home-care.my.visit', $theirs->uuid))->assertNotFound();
        $this->actingAs($user)->get(route('home-care.my.visit', $foreignVisit->uuid))->assertNotFound();
        expect($me->id)->not->toBeNull();
    });

    test('a caregiver cannot open the schedule or client pages', function (): void {
        [$user, , $client] = caregiverFixture();

        $this->actingAs($user)->get(route('home-care.schedule.board'))->assertForbidden();
        $this->actingAs($user)->get(route('home-care.index'))->assertForbidden();
        $this->actingAs($user)->get(route('home-care.clients.show', $client->uuid))->assertForbidden();
    });

    test('door details appear only in the window around the visit, are logged, and never travel in the page data', function (): void {
        [$user, $tenant, $client, $me] = caregiverFixture();
        $client->update(['access_instructions' => 'Gate code 4471']);
        $soon = liveVisit($tenant, $client, $me, -60);
        $later = liveVisit($tenant, $client, $me, -300);

        $inside = $this->actingAs($user)->get(route('home-care.my.visit', $soon->uuid));
        $inside->assertOk()->assertSee('Gate code 4471');
        expect(mb_substr_count($inside->getContent(), '4471'))->toBe(1)
            ->and(BenAccessLog::query()->where('beneficiary_id', $client->beneficiary_id)->where('action', 'viewed')->count())->toBe(1);

        $this->actingAs($user)->get(route('home-care.my.visit', $later->uuid))->assertOk()->assertDontSee('4471');
        $this->actingAs($user)->get(route('home-care.my.today'))->assertOk()->assertDontSee('4471');
    });

    test('history lists the last thirty days of own visits', function (): void {
        [$user, $tenant, $client, $me] = caregiverFixture();
        liveVisit($tenant, $client, $me, 24 * 60 * 3);
        liveVisit($tenant, $client, $me, 24 * 60 * 45);

        $this->actingAs($user)->get(route('home-care.my.history'))->assertOk()->assertSee('Esi')->assertSee('No check-in');
        expect(mb_substr_count($this->actingAs($user)->get(route('home-care.my.history'))->getContent(), 'No check-in'))->toBe(1);
    });
});

describe('The menu', function (): void {
    function homeCareMenuPaths(string $html): array
    {
        preg_match_all('#href="([^"]*)"#', $html, $matches);

        return collect($matches[1])->map(fn (string $url): ?string => parse_url(html_entity_decode($url), PHP_URL_PATH))->filter(fn (?string $path): bool => str_starts_with((string) $path, '/home-care'))->unique()->values()->all();
    }

    test('a caregiver sees only their own visits in the Home Care menu and a coordinator sees the review', function (): void {
        [$user, $tenant, $client, $me] = caregiverFixture();
        liveVisit($tenant, $client, $me, -30);

        $paths = homeCareMenuPaths($this->actingAs($user)->get(route('home-care.my.today'))->assertOk()->getContent());
        expect($paths)->toContain('/home-care/my-visits')->not->toContain('/home-care', '/home-care/visits/review', '/home-care/schedule', '/home-care/schedule/setup');

        $user->givePermissionTo(['homecare.view', 'homecare.visits.review']);
        $paths = homeCareMenuPaths($this->actingAs($user)->get(route('home-care.my.today'))->assertOk()->getContent());
        expect($paths)->toContain('/home-care/my-visits', '/home-care', '/home-care/visits/review');
    });
});

describe('Syncing what the phone recorded', function (): void {
    test('a batch of queued actions is applied in time order and returns the fresh visit', function (): void {
        [$user, $tenant, $client, $me] = caregiverFixture();
        $visit = liveVisit($tenant, $client, $me, 180);
        $in = $visit->starts_at->copy()->addMinutes(2)->toIso8601String();
        $out = $visit->starts_at->copy()->addMinutes(61)->toIso8601String();

        $response = $this->actingAs($user)->postJson(route('home-care.my.sync'), ['events' => syncEvents([
            ['id' => 'b-2', 'visit' => $visit->uuid, 'kind' => 'check_out', 'occurred_at' => $out, 'offline' => true],
            ['id' => 'b-1', 'visit' => $visit->uuid, 'kind' => 'check_in', 'occurred_at' => $in, 'offline' => true],
        ])]);

        $response->assertOk()->assertJsonPath('results.0.id', 'b-1')->assertJsonPath('results.0.ok', true)->assertJsonPath('results.1.ok', true)
            ->assertJsonPath('visits.'.$visit->uuid.'.state', 'done');
        $visit->refresh();
        expect($visit->outcome)->toBe(HcVisit::OUTCOME_COMPLETED)->and($visit->recorded_offline)->toBeTrue()->and($visit->review_status)->toBe(HcVisit::REVIEW_AUTO);
    });

    test('sending the same batch again changes nothing', function (): void {
        [$user, $tenant, $client, $me] = caregiverFixture();
        $visit = liveVisit($tenant, $client, $me, 180);
        $batch = ['events' => syncEvents([['id' => 'r-1', 'visit' => $visit->uuid, 'kind' => 'check_in', 'occurred_at' => $visit->starts_at->copy()->addMinutes(2)->toIso8601String()]])];

        $this->actingAs($user)->postJson(route('home-care.my.sync'), $batch)->assertOk();
        $this->actingAs($user)->postJson(route('home-care.my.sync'), $batch)->assertOk()->assertJsonPath('results.0.ok', true);

        expect(HcVisitEvent::query()->count())->toBe(1);
    });

    test('work for a visit that was reassigned is refused to the phone but kept for the office', function (): void {
        [$user, $tenant, $client] = caregiverFixture();
        $visit = liveVisit($tenant, $client, readyCaregiver($tenant), 180);

        $response = $this->actingAs($user)->postJson(route('home-care.my.sync'), ['events' => syncEvents([
            ['id' => 'x-1', 'visit' => $visit->uuid, 'kind' => 'check_in', 'occurred_at' => $visit->starts_at->copy()->addMinutes(2)->toIso8601String()],
            ['id' => 'x-2', 'visit' => (string) Illuminate\Support\Str::uuid(), 'kind' => 'check_in', 'occurred_at' => now()->toIso8601String()],
        ])]);

        $response->assertOk()->assertJsonPath('results.0.ok', false)->assertJsonPath('results.1.ok', false)->assertJsonPath('visits', []);
        expect(HcVisitEvent::query()->where('accepted', false)->count())->toBe(1)->and($visit->refresh()->checked_in_at)->toBeNull();
    });

    test('the sync endpoint validates the batch and needs the permission', function (): void {
        [$user, $tenant, $client, $me] = caregiverFixture();
        $visit = liveVisit($tenant, $client, $me, 60);

        $this->actingAs($user)->postJson(route('home-care.my.sync'), ['events' => []])->assertStatus(422);
        $this->actingAs($user)->postJson(route('home-care.my.sync'), ['events' => syncEvents([['id' => 'v-1', 'visit' => $visit->uuid, 'kind' => 'dance', 'occurred_at' => now()->toIso8601String()]])])->assertStatus(422);

        $user->revokePermissionTo('homecare.visits.own');
        $this->actingAs($user)->postJson(route('home-care.my.sync'), ['events' => syncEvents([['id' => 'v-2', 'visit' => $visit->uuid, 'kind' => 'note', 'occurred_at' => now()->toIso8601String(), 'payload' => ['note' => 'x']]])])->assertForbidden();
    });

    test('the token and service worker are served to caregivers only', function (): void {
        [$user] = caregiverFixture();

        $this->actingAs($user)->getJson(route('home-care.my.token'))->assertOk()->assertJsonStructure(['token']);
        $this->actingAs($user)->get(route('home-care.my.sw'))->assertOk()->assertHeader('Content-Type', 'application/javascript')->assertSee('hc-my-visits-v1');
    });
});
