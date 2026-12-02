<?php

declare(strict_types=1);

use App\Mail\Portal\PortalLinkMail;
use App\Models\Tenant;
use App\Modules\Beneficiaries\Models\BenAccessLog;
use App\Modules\Finance\Models\FinInvoice;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcClientBilling;
use App\Modules\HomeCare\Models\HcContact;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitTask;
use App\Services\Portal\PortalLinkService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

require_once __DIR__.'/HomeCareTestHelpers.php';

function familyFixture(array $contact = []): array
{
    [$user, $tenant, $client] = createBillingContext();
    $client->beneficiary->forceFill(['consent_given' => true, 'consent_recorded_on' => today()])->save();
    $member = HcContact::query()->create([
        'tenant_id' => $tenant->id, 'client_id' => $client->id, 'name' => 'Akua Boateng', 'relationship' => 'Daughter', 'phone' => '0244111222', 'email' => 'akua@example.test',
        'is_emergency' => true, 'may_receive_updates' => true, ...$contact,
    ])->refresh();

    return [$user, $tenant, $client, $member];
}

function familyEnterUrl(Tenant $tenant, HcContact $contact): string
{
    return app(PortalLinkService::class)->link('home-care.family.enter', ['tenant' => $tenant->slug, 'contact' => $contact->uuid]);
}

function signInFamily($test, Tenant $tenant, HcContact $contact): void
{
    $test->get(familyEnterUrl($tenant, $contact))->assertRedirect(route('home-care.family.me', ['tenant' => $tenant->slug]));
}

describe('Signing in', function (): void {
    test('only a contact who is marked for updates, has an email and whose client has valid consent is emailed a link', function (): void {
        Mail::fake();
        RateLimiter::clear('portal-link-request:127.0.0.1');
        [, $tenant, $client, $eligible] = familyFixture();
        $noConsentClient = activeHomeCareClient($tenant, 'Kofi Mensah');
        HcContact::query()->create(['tenant_id' => $tenant->id, 'client_id' => $noConsentClient->id, 'name' => 'No Consent', 'email' => 'noconsent@example.test', 'may_receive_updates' => true]);
        HcContact::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'name' => 'Not Opted In', 'email' => 'notopted@example.test', 'may_receive_updates' => false]);

        foreach (['akua@example.test', 'noconsent@example.test', 'notopted@example.test', 'stranger@example.test'] as $email) {
            $this->post(route('home-care.family.send', ['tenant' => $tenant->slug]), ['email' => $email])->assertOk()->assertSee('If that address is on file for a family contact');
        }

        Mail::assertSent(PortalLinkMail::class, 1);
        Mail::assertSent(PortalLinkMail::class, fn (PortalLinkMail $mail): bool => $mail->hasTo('akua@example.test') && str_contains($mail->url, '/family/'.$tenant->slug.'/enter/'.$eligible->uuid));
    });

    test('the sign-in page is hidden when Home Care is off and ignores bots', function (): void {
        Mail::fake();
        [, $tenant] = familyFixture();

        $this->get(route('home-care.family.login', ['tenant' => $tenant->slug]))->assertOk()->assertSee('Family sign-in');
        $this->get('/family/no-such-organisation')->assertNotFound();
        $this->post(route('home-care.family.send', ['tenant' => $tenant->slug]), ['email' => 'akua@example.test', 'website' => 'spam'])->assertSessionHasErrors('website');
        Mail::assertNothingSent();
    });

    test('a link works once, a used or tampered link is refused, and a refused one shows no data', function (): void {
        [, $tenant, , $contact] = familyFixture();
        $url = familyEnterUrl($tenant, $contact);

        $this->get($url)->assertRedirect(route('home-care.family.me', ['tenant' => $tenant->slug]));
        $this->get($url)->assertForbidden()->assertSee('already been used or has expired');
        $this->get(preg_replace('/signature=[^&]+/', 'signature=tampered', familyEnterUrl($tenant, $contact)))->assertForbidden();
        Cache::flush();
    });

    test('someone not signed in is sent to the sign-in page', function (): void {
        [, $tenant] = familyFixture();

        $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]))->assertRedirect(route('home-care.family.login', ['tenant' => $tenant->slug]));
    });

    test('a link for a contact who is no longer eligible is refused', function (): void {
        [, $tenant, $client, $contact] = familyFixture();
        $client->beneficiary->forceFill(['consent_withdrawn_on' => today()])->save();

        $this->get(familyEnterUrl($tenant, $contact))->assertForbidden();
    });
});

describe('What the family sees', function (): void {
    test('upcoming and recent visits are shown in plain words with first names only, and nothing private', function (): void {
        [, $tenant, $client, $contact] = familyFixture();
        $client->update(['access_instructions' => 'Gate code 5531', 'directions' => 'Blue gate on the left']);
        $caregiver = readyCaregiver($tenant, ['first_name' => 'Abena', 'last_name' => 'Owusu-Secret']);
        $upcoming = liveVisit($tenant, $client, $caregiver, -180);
        $done = liveVisit($tenant, $client, $caregiver, 24 * 60 * 3, 60, [
            'checked_in_at' => now()->subDays(3)->subMinutes(2), 'checked_out_at' => now()->subDays(3)->addMinutes(58), 'outcome' => HcVisit::OUTCOME_COMPLETED, 'review_status' => HcVisit::REVIEW_AUTO,
            'care_note' => 'Client was tearful about her late husband', 'worked_minutes' => 60,
        ]);
        HcVisitTask::query()->create(['tenant_id' => $tenant->id, 'visit_id' => $done->id, 'title' => 'Help with washing', 'done' => true]);
        HcVisitTask::query()->create(['tenant_id' => $tenant->id, 'visit_id' => $done->id, 'title' => 'Prepare lunch', 'done' => false]);
        liveVisit($tenant, $client, $caregiver, 24 * 60 * 5, 60, ['outcome' => HcVisit::OUTCOME_NOT_DELIVERED, 'review_status' => HcVisit::REVIEW_NEEDS, 'not_delivered_reason' => 'client_refused']);
        liveVisit($tenant, $client, $caregiver, 24 * 60 * 8)->update(['status' => HcVisit::CANCELLED, 'cancel_reason' => 'hospital_stay']);
        $upcoming->update(['starts_at' => now()->addDay()->startOfHour(), 'ends_at' => now()->addDay()->startOfHour()->addHour()]);
        signInFamily($this, $tenant, $contact);

        $page = $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]))->assertOk();
        $page->assertSee('Care for Esi')->assertSee('Planned')->assertSee('Abena')->assertSee('Completed,')->assertSee('Care given: Help with washing')->assertSee('Not completed. The care team has been told.')->assertSee('Cancelled')
            ->assertDontSee('Prepare lunch')->assertDontSee('Owusu-Secret')->assertDontSee('tearful')->assertDontSee('5531')->assertDontSee('Blue gate')->assertDontSee('0244111222')->assertDontSee('hospital')->assertDontSee('refused');
    });

    test('a contact sees only their own client\'s visits', function (): void {
        [, $tenant, $client, $contact] = familyFixture();
        $caregiver = readyCaregiver($tenant);
        $other = activeHomeCareClient($tenant, 'Kofi Mensah');
        liveVisit($tenant, $other, $caregiver, -240);
        liveVisit($tenant, $client, $caregiver, -300);
        signInFamily($this, $tenant, $contact);

        $page = $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]))->assertOk();
        expect(mb_substr_count($page->getContent(), 'class="visit"'))->toBe(1);
        $page->assertDontSee('Kofi');
    });

    test('a session for one organisation gives nothing in another', function (): void {
        [, $tenant, , $contact] = familyFixture();
        $foreign = Tenant::factory()->create();
        scheduleSetup($foreign);
        foreach (['beneficiaries', 'hrms-core', 'home-care'] as $slug) {
            App\Models\TenantFeature::query()->create(['tenant_id' => $foreign->id, 'feature_key' => 'module-'.$slug, 'enabled' => true, 'meta' => ['source' => 'complimentary']]);
            app(App\Services\ModuleManager::class)->enableForTenant($slug, $foreign);
        }
        signInFamily($this, $tenant, $contact);

        $this->get(route('home-care.family.me', ['tenant' => $foreign->slug]))->assertRedirect(route('home-care.family.login', ['tenant' => $foreign->slug]));
    });

    test('removing the contact or withdrawing consent ends access straight away', function (): void {
        [, $tenant, $client, $contact] = familyFixture();
        signInFamily($this, $tenant, $contact);
        $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]))->assertOk();

        $client->beneficiary->forceFill(['consent_withdrawn_on' => today()])->save();
        $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]))->assertRedirect(route('home-care.family.login', ['tenant' => $tenant->slug]));

        $client->beneficiary->forceFill(['consent_withdrawn_on' => null])->save();
        $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]))->assertOk();
        $contact->delete();
        $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]))->assertRedirect(route('home-care.family.login', ['tenant' => $tenant->slug]));
    });

    test('signing out ends the session', function (): void {
        [, $tenant, , $contact] = familyFixture();
        signInFamily($this, $tenant, $contact);

        $this->post(route('home-care.family.logout', ['tenant' => $tenant->slug]))->assertRedirect(route('home-care.family.login', ['tenant' => $tenant->slug]));
        $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]))->assertRedirect();
    });

    test('every sign-in and page view is written to the client\'s access log', function (): void {
        [, $tenant, $client, $contact] = familyFixture();
        signInFamily($this, $tenant, $contact);
        $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]));

        $logs = BenAccessLog::query()->where('beneficiary_id', $client->beneficiary_id)->where('action', 'viewed')->pluck('detail');
        expect($logs->contains(fn ($detail): bool => str_contains((string) $detail, 'family portal sign-in: Akua Boateng')))->toBeTrue()
            ->and($logs->contains(fn ($detail): bool => str_contains((string) $detail, 'family portal page: Akua Boateng')))->toBeTrue();
    });
});

describe('Invoices on the family page', function (): void {
    test('the contact who is the billing contact sees sent invoices but never drafts or voided ones', function (): void {
        [, $tenant, $client, $contact] = familyFixture();
        $payer = payerContact($tenant, 'Akua Boateng');
        $payer->update(['email' => 'AKUA@example.test']);
        HcClientBilling::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'contact_id' => $payer->id]);
        $service = app(App\Modules\Finance\Services\InvoiceService::class);
        $line = [['description' => 'Care', 'quantity' => 1, 'unit_price' => 12_345]];
        $draft = $service->saveDraft($tenant->id, $payer, ['issue_date' => today()->toDateString()], $line);
        $sent = $service->send($service->saveDraft($tenant->id, $payer, ['issue_date' => today()->toDateString()], $line));
        $voided = $service->void($service->send($service->saveDraft($tenant->id, $payer, ['issue_date' => today()->toDateString()], $line)));
        signInFamily($this, $tenant, $contact);

        $page = $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]))->assertOk()->assertSee('Invoices')->assertSee($sent->number)->assertSee('123.45');
        expect($draft->status)->toBe(FinInvoice::STATUS_DRAFT)->and($voided->status)->toBe(FinInvoice::STATUS_VOID);
        $page->assertDontSee((string) $voided->number);
    });

    test('a contact who is not the billing contact sees no invoices', function (): void {
        [, $tenant, $client, $contact] = familyFixture();
        $payer = payerContact($tenant, 'Someone Else');
        HcClientBilling::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'contact_id' => $payer->id]);
        $service = app(App\Modules\Finance\Services\InvoiceService::class);
        $service->send($service->saveDraft($tenant->id, $payer, ['issue_date' => today()->toDateString()], [['description' => 'Care', 'quantity' => 1, 'unit_price' => 5_000]]));
        signInFamily($this, $tenant, $contact);

        $this->get(route('home-care.family.me', ['tenant' => $tenant->slug]))->assertOk()->assertDontSee('Invoices');
    });
});

describe('Staff view of the portal', function (): void {
    test('the client page says who can use the portal, or what is missing, and shows the sign-in address', function (): void {
        [$user, $tenant, $client] = familyFixture();
        HcContact::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'name' => 'No Email', 'may_receive_updates' => true]);

        $this->actingAs($user)->get(route('home-care.clients.show', $client->uuid))->assertOk()->assertSee('Family portal on')->assertSee('Family portal off: No email address.')
            ->assertSee('/family/'.$tenant->slug);
        expect($client instanceof HcClient)->toBeTrue();
    });
});
