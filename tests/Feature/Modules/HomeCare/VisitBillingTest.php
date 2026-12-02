<?php

declare(strict_types=1);

use App\Modules\Finance\Models\FinInvoice;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\HomeCare\Models\HcClientBilling;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitBilling;
use App\Modules\HomeCare\Services\RateResolver;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Services\VisitBilling;
use App\Modules\HomeCare\Services\VisitReviewService;
use Carbon\CarbonImmutable;

require_once __DIR__.'/HomeCareTestHelpers.php';

function billingFixture(): array
{
    [$user, $tenant, $client] = createBillingContext();
    $type = visitTypeFor($tenant, 'Personal care');
    $employee = readyCaregiver($tenant);
    $contact = payerContact($tenant);
    HcClientBilling::query()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'contact_id' => $contact->id, 'reference' => 'AUTH-4471']);

    return [$user, $tenant, $client, $type, $employee, $contact];
}

$from = CarbonImmutable::parse('2026-11-01');
$to = CarbonImmutable::parse('2026-11-30');

describe('Which rate applies', function (): void {
    test('a client\'s own rate beats the standard rate, the latest effective one wins, and future or inactive rates are ignored', function (): void {
        [, $tenant, $client, $type, $employee] = billingFixture();
        $visit = billableVisit($tenant, $client, $employee, '2026-11-10', '09:00', 60);
        $resolver = app(RateResolver::class);

        expect($resolver->for($visit, 'America/New_York'))->toBeNull();

        $standard = serviceRate($tenant, $type, 2_000);
        expect($resolver->for($visit, 'America/New_York')->id)->toBe($standard->id);

        $newer = serviceRate($tenant, $type, 2_500, 'hour', ['effective_from' => '2026-11-01']);
        serviceRate($tenant, $type, 9_900, 'hour', ['effective_from' => '2026-12-01']);
        serviceRate($tenant, $type, 8_800, 'hour', ['effective_from' => '2026-11-05', 'is_active' => false]);
        expect($resolver->for($visit, 'America/New_York')->id)->toBe($newer->id);

        $own = serviceRate($tenant, $type, 3_000, 'hour', ['client_id' => $client->id, 'effective_from' => '2026-01-01']);
        expect($resolver->for($visit, 'America/New_York')->id)->toBe($own->id);

        $other = activeHomeCareClient($tenant, 'Kofi Mensah');
        expect($resolver->for(billableVisit($tenant, $other, $employee, '2026-11-11', '09:00', 60), 'America/New_York')->id)->toBe($newer->id);
    });
});

describe('Previewing and creating invoices', function () use ($from, $to): void {
    test('ready and blocked visits are told apart, with the reason', function () use ($from, $to): void {
        [, $tenant, $client, $type, $employee] = billingFixture();
        serviceRate($tenant, $type, 2_000);
        $noPayer = activeHomeCareClient($tenant, 'Kofi Mensah');
        $noRateType = visitTypeFor($tenant, 'Companionship');
        billableVisit($tenant, $client, $employee, '2026-11-10', '09:00', 60);
        billableVisit($tenant, $noPayer, $employee, '2026-11-11', '09:00', 60);
        billableVisit($tenant, $client, $employee, '2026-11-12', '09:00', 60, ['visit_type_id' => $noRateType->id]);
        billableVisit($tenant, $client, $employee, '2026-11-13', '09:00', 60, ['review_status' => HcVisit::REVIEW_NEEDS]);
        billableVisit($tenant, $client, $employee, '2026-10-30', '09:00', 60);
        billableVisit($tenant, $client, $employee, '2026-11-14', '09:00', 60, ['review_status' => HcVisit::REVIEW_REJECTED, 'approved_minutes' => 0]);

        $preview = app(VisitBilling::class)->preview($tenant->id, $from, $to);

        expect($preview['ready'])->toHaveCount(1)->and($preview['blocked']->pluck('reason')->sort()->values()->all())->toBe(['no_payer', 'no_rate'])->and($preview['waiting'])->toBe(1);
    });

    test('hourly visits are billed on approved minutes rounded up to the billing increment', function () use ($from, $to): void {
        [, $tenant, $client, $type, $employee] = billingFixture();
        serviceRate($tenant, $type, 2_000);
        billableVisit($tenant, $client, $employee, '2026-11-10', '09:00', 50);
        billableVisit($tenant, $client, $employee, '2026-11-11', '09:00', 70);
        app(ScheduleSettings::class)->for($tenant->id)->update(['billing_increment_minutes' => 15]);

        $invoice = app(VisitBilling::class)->createDrafts($tenant->id, $from, $to)->first();

        expect($invoice->lines)->toHaveCount(1)->and($invoice->lines->first()->quantity_thousandths)->toBe(2_250)->and($invoice->total)->toBe(4_500);
    });

    test('hours are summed before they are converted, so the invoice matches the exact total', function () use ($from, $to): void {
        [, $tenant, $client, $type, $employee] = billingFixture();
        serviceRate($tenant, $type, 2_550);
        foreach (['2026-11-03', '2026-11-05', '2026-11-10'] as $date) {
            billableVisit($tenant, $client, $employee, $date, '09:00', 50);
        }
        $billing = app(VisitBilling::class);

        $line = $billing->lines($billing->preview($tenant->id, $from, $to)['ready'])->first();
        $invoice = $billing->createDrafts($tenant->id, $from, $to)->first();

        expect($line['quantity'])->toBe(2_500)->and($line['amount'])->toBe(6_375)->and($invoice->total)->toBe(6_375)->and($invoice->lines->first()->quantity_thousandths)->toBe(2_500);
    });

    test('a per-visit rate bills one unit per visit whatever the length', function () use ($from, $to): void {
        [, $tenant, $client, $type, $employee] = billingFixture();
        serviceRate($tenant, $type, 7_500, 'visit');
        billableVisit($tenant, $client, $employee, '2026-11-10', '09:00', 20);
        billableVisit($tenant, $client, $employee, '2026-11-11', '09:00', 95);

        $invoice = app(VisitBilling::class)->createDrafts($tenant->id, $from, $to)->first();

        expect($invoice->lines->first()->quantity_thousandths)->toBe(2_000)->and($invoice->total)->toBe(15_000)->and($invoice->lines->first()->description)->toContain('2 visits');
    });

    test('one draft invoice per payer, a line per client, type and rate, with the payer reference in the notes', function () use ($from, $to): void {
        [, $tenant, $client, $type, $employee, $contact] = billingFixture();
        serviceRate($tenant, $type, 2_000);
        $tema = activeHomeCareClient($tenant, 'Ama Serwaa');
        $otherContact = payerContact($tenant, 'Ghana Care Fund');
        HcClientBilling::query()->create(['tenant_id' => $tenant->id, 'client_id' => $tema->id, 'contact_id' => $otherContact->id]);
        serviceRate($tenant, $type, 4_000, 'hour', ['client_id' => $tema->id]);
        billableVisit($tenant, $client, $employee, '2026-11-10', '09:00', 60);
        billableVisit($tenant, $client, $employee, '2026-11-12', '09:00', 60);
        billableVisit($tenant, $tema, $employee, '2026-11-11', '09:00', 30);

        $invoices = app(VisitBilling::class)->createDrafts($tenant->id, $from, $to, null);

        expect($invoices)->toHaveCount(2)->and($invoices->every(fn (FinInvoice $invoice): bool => $invoice->status === FinInvoice::STATUS_DRAFT))->toBeTrue();
        $family = $invoices->firstWhere('contact_id', $contact->id);
        $fund = $invoices->firstWhere('contact_id', $otherContact->id);
        expect($family->total)->toBe(4_000)->and($family->notes)->toContain('Reference: AUTH-4471')->and($family->notes)->toContain('1 Nov 2026 to 30 Nov 2026')
            ->and($fund->total)->toBe(2_000)->and($fund->lines->first()->description)->toBe('Personal care, Ama Serwaa: 1 visit, 0.5 h')
            ->and(HcVisitBilling::query()->count())->toBe(3)->and((int) HcVisitBilling::query()->where('invoice_id', $family->id)->sum('amount'))->toBe(4_000);
    });

    test('a visit is billed once, and voiding the invoice frees it', function () use ($from, $to): void {
        [, $tenant, $client, $type, $employee] = billingFixture();
        serviceRate($tenant, $type, 2_000);
        billableVisit($tenant, $client, $employee, '2026-11-10', '09:00', 60);
        $billing = app(VisitBilling::class);

        $invoice = $billing->createDrafts($tenant->id, $from, $to)->first();
        expect($billing->preview($tenant->id, $from, $to)['ready'])->toHaveCount(0)
            ->and(fn () => $billing->createDrafts($tenant->id, $from, $to))->toThrow(DomainException::class, 'nothing ready to bill');

        $sent = app(InvoiceService::class)->send($invoice);
        app(InvoiceService::class)->void($sent);

        expect($billing->preview($tenant->id, $from, $to)['ready'])->toHaveCount(1);
    });

    test('a billed visit cannot be reopened for review until its invoice is voided', function () use ($from, $to): void {
        [$user, $tenant, $client, $type, $employee] = billingFixture();
        serviceRate($tenant, $type, 2_000);
        $visit = billableVisit($tenant, $client, $employee, '2026-11-10', '09:00', 60);
        $invoice = app(VisitBilling::class)->createDrafts($tenant->id, $from, $to)->first();

        expect(fn () => app(VisitReviewService::class)->reopen($visit, $user))->toThrow(DomainException::class, 'is on an invoice');

        app(InvoiceService::class)->void(app(InvoiceService::class)->send($invoice));
        expect(app(VisitReviewService::class)->reopen($visit->refresh(), $user)->review_status)->toBe(HcVisit::REVIEW_NEEDS);
    });

    test('the date in the organisation timezone decides which period a visit belongs to', function () use ($from, $to): void {
        [, $tenant, $client, $type, $employee] = billingFixture();
        serviceRate($tenant, $type, 2_000);
        billableVisit($tenant, $client, $employee, '2026-11-30', '23:30', 30);
        billableVisit($tenant, $client, $employee, '2026-12-01', '00:30', 30);

        expect(app(VisitBilling::class)->preview($tenant->id, $from, $to)['ready'])->toHaveCount(1);
    });
});
