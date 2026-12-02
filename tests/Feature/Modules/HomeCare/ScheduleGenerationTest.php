<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitTemplate;
use App\Modules\HomeCare\Services\ScheduleGenerator;
use Carbon\Carbon;

require_once __DIR__.'/HomeCareTestHelpers.php';

describe('Generating visits from templates', function (): void {
    test('a weekly template fills the window once and never reaches into the past', function (): void {
        [, $tenant] = createHomeCareContext();
        scheduleSetup($tenant);
        $template = templateFor($tenant, activeHomeCareClient($tenant));
        $generator = app(ScheduleGenerator::class);

        expect($generator->generate($template, Carbon::parse('2026-12-09')))->toBe(24);

        $dates = HcVisit::query()->orderBy('original_local_date')->pluck('original_local_date')->map->toDateString();
        expect($dates->first())->toBe('2026-12-09')->and($dates->last())->toBe('2027-02-01')
            ->and($generator->generate($template->refresh(), Carbon::parse('2026-12-09')))->toBe(0)
            ->and(HcVisit::query()->count())->toBe(24);
    });

    test('a 9am visit stays 9am local across the daylight saving change', function (): void {
        [, $tenant] = createHomeCareContext();
        scheduleSetup($tenant, 'America/New_York');
        $template = templateFor($tenant, activeHomeCareClient($tenant), ['weekdays' => [1], 'starts_on' => '2027-03-08']);

        app(ScheduleGenerator::class)->generate($template, Carbon::parse('2027-03-08'));

        $starts = HcVisit::query()->orderBy('starts_at')->get()->keyBy(fn ($visit) => $visit->original_local_date->toDateString());
        expect($starts['2027-03-08']->starts_at->utc()->format('H:i'))->toBe('14:00')
            ->and($starts['2027-03-15']->starts_at->utc()->format('H:i'))->toBe('13:00')
            ->and($starts['2027-03-15']->starts_at->diffInMinutes($starts['2027-03-15']->ends_at))->toBe(90.0);
    });

    test('an every-second-week template skips the weeks in between', function (): void {
        [, $tenant] = createHomeCareContext();
        scheduleSetup($tenant);
        $template = templateFor($tenant, activeHomeCareClient($tenant), ['weekdays' => [1], 'interval_weeks' => 2, 'starts_on' => '2026-12-07']);

        app(ScheduleGenerator::class)->generate($template, Carbon::parse('2026-12-07'));

        expect(HcVisit::query()->orderBy('original_local_date')->pluck('original_local_date')->map->toDateString()->all())
            ->toBe(['2026-12-07', '2026-12-21', '2027-01-04', '2027-01-18']);
    });

    test('a cancelled occurrence is never generated again', function (): void {
        [, $tenant] = createHomeCareContext();
        scheduleSetup($tenant);
        $template = templateFor($tenant, activeHomeCareClient($tenant), ['weekdays' => [1], 'starts_on' => '2026-12-07']);
        $generator = app(ScheduleGenerator::class);
        $generator->generate($template, Carbon::parse('2026-12-07'));
        HcVisit::query()->whereDate('original_local_date', '2026-12-14')->update(['status' => HcVisit::CANCELLED, 'cancel_reason' => 'client_declined']);

        $generator->generate($template->refresh(), Carbon::parse('2026-12-08'));

        expect(HcVisit::query()->whereDate('original_local_date', '2026-12-14')->count())->toBe(1);
    });

    test('editing a template rebuilds open visits and flags assigned or hand-edited ones', function (): void {
        [, $tenant] = createHomeCareContext();
        scheduleSetup($tenant);
        $template = templateFor($tenant, activeHomeCareClient($tenant), ['weekdays' => [1], 'starts_on' => '2026-12-07']);
        $generator = app(ScheduleGenerator::class);
        $generator->generate($template, Carbon::parse('2026-12-07'));
        $assigned = HcVisit::query()->whereDate('original_local_date', '2026-12-14')->firstOrFail();
        $assigned->update(['status' => HcVisit::ASSIGNED, 'employee_id' => caregiverFor($tenant)->id]);
        $edited = HcVisit::query()->whereDate('original_local_date', '2026-12-21')->firstOrFail();
        $edited->update(['edited_by_hand' => true, 'notes' => 'Moved by phone call']);

        $template->update(['starts_at' => '10:30:00']);
        $generator->regenerate($template->refresh(), Carbon::parse('2026-12-08'));

        expect($assigned->refresh()->differs_from_template)->toBeTrue()->and($assigned->starts_at->utc()->format('H:i'))->toBe('14:00')
            ->and($edited->refresh()->notes)->toBe('Moved by phone call')
            ->and(HcVisit::query()->whereDate('original_local_date', '2026-12-28')->firstOrFail()->starts_at->utc()->format('H:i'))->toBe('15:30')
            ->and(HcVisit::query()->whereDate('original_local_date', '2026-12-14')->count())->toBe(1);
    });

    test('ending a template cancels untouched future visits and keeps hand-edited ones', function (): void {
        [, $tenant] = createHomeCareContext();
        scheduleSetup($tenant);
        $template = templateFor($tenant, activeHomeCareClient($tenant), ['weekdays' => [1], 'starts_on' => '2026-12-07']);
        $generator = app(ScheduleGenerator::class);
        $generator->generate($template, Carbon::parse('2026-12-07'));
        HcVisit::query()->whereDate('original_local_date', '2027-01-04')->update(['edited_by_hand' => true]);

        $generator->end($template->refresh(), Carbon::parse('2026-12-14'), Carbon::parse('2026-12-08'));

        expect(HcVisit::query()->where('status', HcVisit::CANCELLED)->count())->toBe(5)
            ->and(HcVisit::query()->whereDate('original_local_date', '2027-01-04')->value('status'))->toBe(HcVisit::OPEN)
            ->and(HcVisit::query()->whereDate('original_local_date', '2026-12-14')->value('status'))->toBe(HcVisit::OPEN);
    });

    test('a client who is not active gets no visits', function (): void {
        [, $tenant] = createHomeCareContext();
        scheduleSetup($tenant);
        $client = activeHomeCareClient($tenant);
        $template = templateFor($tenant, $client);
        $client->update(['status' => 'paused']);

        expect(app(ScheduleGenerator::class)->generate($template, Carbon::parse('2026-12-09')))->toBe(0);
    });

    test('the nightly run covers organisations using Home Care and skips ones without a timezone', function (): void {
        [, $tenant] = createHomeCareContext();
        scheduleSetup($tenant);
        templateFor($tenant, activeHomeCareClient($tenant), ['weekdays' => [1], 'starts_on' => '2026-12-07']);
        [, $noZone] = createHomeCareContext();
        $noZone->update(['country' => 'United States']);
        templateFor($noZone, activeHomeCareClient($noZone, 'Kofi Mensah'), ['weekdays' => [1], 'starts_on' => '2026-12-07']);

        expect(app(ScheduleGenerator::class)->runAll(Carbon::parse('2026-12-07')))->toBe(8)
            ->and(HcVisit::query()->where('tenant_id', $noZone->id)->count())->toBe(0);
    });
});

describe('Recurring visits on the client page', function (): void {
    test('saving a recurring visit needs the organisation timezone and the permission', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $tenant->update(['country' => 'United States']);
        app(App\Modules\HomeCare\Models\HcSetting::class)::query()->where('tenant_id', $tenant->id)->delete();
        $client = activeHomeCareClient($tenant);
        $type = visitTypeFor($tenant);
        $form = ['visit_type_uuid' => $type->uuid, 'weekdays' => [1, 3], 'starts_at' => '09:00', 'duration_minutes' => 60, 'interval_weeks' => 1, 'starts_on' => '2026-12-07'];

        $this->actingAs($user)->post(route('home-care.clients.templates.store', $client->uuid), $form)->assertSessionHasErrors('timezone');
        expect(HcVisitTemplate::query()->count())->toBe(0);

        scheduleSetup($tenant);
        $this->actingAs($user)->post(route('home-care.clients.templates.store', $client->uuid), $form)->assertSessionHas('success');
        expect(HcVisitTemplate::query()->count())->toBe(1)->and(HcVisit::query()->count())->toBeGreaterThan(0);

        $user->revokePermissionTo('homecare.schedule.manage');
        $this->actingAs($user)->post(route('home-care.clients.templates.store', $client->uuid), $form)->assertForbidden();
    });

    test('a template of another organisation cannot be edited or ended', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $other = Tenant::factory()->create();
        scheduleSetup($other);
        $foreign = templateFor($other, activeHomeCareClient($other));

        $this->actingAs($user)->delete(route('home-care.templates.destroy', $foreign->uuid))->assertNotFound();
        expect($foreign->refresh()->is_active)->toBeTrue()->and($tenant->id)->not->toBe($other->id);
    });

    test('editing a recurring visit rebuilds its open visits and ending it cancels the rest', function (): void {
        [$user, $tenant] = createHomeCareContext();
        scheduleSetup($tenant);
        $client = activeHomeCareClient($tenant);
        $template = templateFor($tenant, $client, ['weekdays' => [1], 'starts_on' => schedulingMonday()->toDateString()]);
        app(ScheduleGenerator::class)->generate($template, schedulingMonday());
        $before = HcVisit::query()->where('template_id', $template->id)->count();

        $this->actingAs($user)->put(route('home-care.templates.update', $template->uuid), [
            'visit_type_uuid' => $template->type->uuid, 'weekdays' => [1], 'starts_at' => '15:00', 'duration_minutes' => 45, 'interval_weeks' => 1, 'starts_on' => $template->starts_on->toDateString(),
        ])->assertSessionHas('success');

        $visits = HcVisit::query()->where('template_id', $template->id)->get();
        expect($visits->count())->toBeGreaterThan(0)->and($before)->toBeGreaterThan(0)
            ->and($visits->every(fn (HcVisit $visit): bool => (int) $visit->starts_at->diffInMinutes($visit->ends_at) === 45))->toBeTrue();

        $this->actingAs($user)->delete(route('home-care.templates.destroy', $template->uuid))->assertSessionHas('success');
        expect($template->refresh()->is_active)->toBeFalse()->and(HcVisit::query()->where('template_id', $template->id)->where('status', HcVisit::OPEN)->where('starts_at', '>', now()->addDay())->count())->toBe(0);
    });

    test('making a client active creates their visits straight away', function (): void {
        [$user, $tenant] = createHomeCareContext();
        scheduleSetup($tenant);
        $client = homeCareClient($tenant);
        $template = templateFor($tenant, $client, ['weekdays' => [1], 'starts_on' => schedulingMonday()->toDateString()]);
        expect(HcVisit::query()->count())->toBe(0);

        $this->actingAs($user)->post(route('home-care.clients.status', $client->uuid), ['status' => 'active'])->assertSessionHas('success');

        expect(HcVisit::query()->where('template_id', $template->id)->count())->toBeGreaterThan(0);
    });
});
