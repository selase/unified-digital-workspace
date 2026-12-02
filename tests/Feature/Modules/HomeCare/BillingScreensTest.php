<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Modules\Finance\Models\FinInvoice;
use App\Modules\HomeCare\Models\HcClientBilling;
use App\Modules\HomeCare\Models\HcServiceRate;
use App\Modules\HomeCare\Services\ScheduleSettings;

require_once __DIR__.'/HomeCareTestHelpers.php';

describe('Billing screens', function (): void {
    test('the billing page lists ready visits by payer, blocked visits with the reason, and visits still under review', function (): void {
        [$user, $tenant, $client] = createBillingContext();
        $type = visitTypeFor($tenant);
        $employee = readyCaregiver($tenant);
        $contact = payerContact($tenant);
        HcClientBilling::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'contact_id' => $contact->id]);
        serviceRate($tenant, $type, 2_000);
        billableVisit($tenant, $client, $employee, '2026-11-10', '09:00', 60);
        billableVisit($tenant, activeHomeCareClient($tenant, 'Kofi Mensah'), $employee, '2026-11-11', '09:00', 60);
        billableVisit($tenant, $client, $employee, '2026-11-12', '09:00', 60, ['review_status' => 'needs_review']);

        $this->actingAs($user)->get(route('home-care.billing.index', ['from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk()
            ->assertSee('Ready to bill (1 visits)')->assertSee('Boateng Family')->assertSee('Esi Boateng')->assertSee('Kofi Mensah')->assertSee('No billing contact for this client')
            ->assertSee('1 visit(s) in this period are still waiting for review')->assertSee('Create draft invoices');
    });

    test('creating drafts makes the Finance invoices and links to them, and refuses an empty period', function (): void {
        [$user, $tenant, $client] = createBillingContext();
        $type = visitTypeFor($tenant);
        $contact = payerContact($tenant);
        HcClientBilling::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'contact_id' => $contact->id]);
        serviceRate($tenant, $type, 2_000);
        billableVisit($tenant, $client, readyCaregiver($tenant), '2026-11-10', '09:00', 90);

        $this->actingAs($user)->post(route('home-care.billing.drafts'), ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertSessionHas('success')->assertSessionHas('invoice_links');
        expect(FinInvoice::query()->count())->toBe(1)->and(FinInvoice::query()->firstOrFail()->total)->toBe(3_000);

        $this->actingAs($user)->post(route('home-care.billing.drafts'), ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertSessionHas('error');
        $this->actingAs($user)->post(route('home-care.billing.drafts'), ['from' => '2026-11-30', 'to' => '2026-11-01'])->assertSessionHasErrors('to');
        expect(FinInvoice::query()->count())->toBe(1);
    });

    test('rates are added in money, validated, and can be switched off', function (): void {
        [$user, $tenant, $client] = createBillingContext();
        $type = visitTypeFor($tenant);
        $form = ['visit_type_uuid' => $type->uuid, 'unit' => 'hour', 'bill_rate' => '25.50', 'effective_from' => '2026-11-01'];

        $this->actingAs($user)->post(route('home-care.billing.rates.store'), [...$form, 'bill_rate' => '0'])->assertSessionHasErrors('bill_rate');
        $this->actingAs($user)->post(route('home-care.billing.rates.store'), [...$form, 'unit' => 'week'])->assertSessionHasErrors('unit');
        $this->actingAs($user)->post(route('home-care.billing.rates.store'), $form)->assertSessionHas('success');
        $this->actingAs($user)->post(route('home-care.billing.rates.store'), [...$form, 'bill_rate' => '40', 'client_uuid' => (string) $client->uuid])->assertSessionHas('success');

        $rate = HcServiceRate::query()->whereNull('client_id')->firstOrFail();
        expect($rate->bill_rate)->toBe(2_550)->and(HcServiceRate::query()->whereNotNull('client_id')->value('bill_rate'))->toBe(4_000);
        $this->actingAs($user)->get(route('home-care.billing.rates'))->assertOk()->assertSee('25.50')->assertSee('Only Esi Boateng');

        $this->actingAs($user)->post(route('home-care.billing.rates.toggle', $rate->uuid))->assertSessionHas('success');
        expect($rate->refresh()->is_active)->toBeFalse();
    });

    test('the billing step is saved and kept sensible', function (): void {
        [$user, $tenant] = createBillingContext();

        $this->actingAs($user)->post(route('home-care.billing.settings'), ['billing_increment_minutes' => 0])->assertSessionHasErrors('billing_increment_minutes');
        $this->actingAs($user)->post(route('home-care.billing.settings'), ['billing_increment_minutes' => 15])->assertSessionHas('success');

        expect(app(ScheduleSettings::class)->for($tenant->id)->refresh()->billing_increment_minutes)->toBe(15);
    });

    test('a client\'s billing contact must be one of this organisation\'s Finance contacts', function (): void {
        [$user, $tenant, $client] = createBillingContext();
        $mine = payerContact($tenant);
        $foreignTenant = Tenant::factory()->create();
        $foreign = payerContact($foreignTenant, 'Someone Else');

        $this->actingAs($user)->post(route('home-care.clients.billing', $client->uuid), ['contact_id' => $foreign->id])->assertSessionHas('error');
        expect(HcClientBilling::query()->count())->toBe(0);

        $this->actingAs($user)->post(route('home-care.clients.billing', $client->uuid), ['contact_id' => $mine->id, 'reference' => 'AUTH-1'])->assertSessionHas('success');
        expect(HcClientBilling::query()->firstOrFail()->reference)->toBe('AUTH-1');
        $this->actingAs($user)->get(route('home-care.clients.show', $client->uuid))->assertOk()->assertSee('Boateng Family')->assertSee('Save billing contact');

        $this->actingAs($user)->post(route('home-care.clients.billing', $client->uuid), ['contact_id' => ''])->assertSessionHas('success');
        expect(HcClientBilling::query()->count())->toBe(0);
    });

    test('billing needs its own permission', function (): void {
        [$user, $tenant, $client] = createBillingContext();
        $rate = serviceRate($tenant, visitTypeFor($tenant), 2_000);
        $user->revokePermissionTo('homecare.billing');

        foreach ([route('home-care.billing.index'), route('home-care.billing.rates')] as $url) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }
        $this->actingAs($user)->post(route('home-care.billing.drafts'), ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertForbidden();
        $this->actingAs($user)->post(route('home-care.billing.rates.toggle', $rate->uuid))->assertForbidden();
        $this->actingAs($user)->post(route('home-care.billing.settings'), ['billing_increment_minutes' => 5])->assertForbidden();
        $this->actingAs($user)->post(route('home-care.clients.billing', $client->uuid), ['contact_id' => ''])->assertForbidden();
        $this->actingAs($user)->get(route('home-care.clients.show', $client->uuid))->assertOk()->assertDontSee('Save billing contact');
    });

    test('without Finance the page says so instead of failing', function (): void {
        [$user, $tenant] = createHomeCareContext();
        scheduleSetup($tenant);

        $this->actingAs($user)->get(route('home-care.billing.index'))->assertOk()->assertSee('Finance, which is not switched on');
    });
});
