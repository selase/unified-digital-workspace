<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\TenantModule;
use App\Modules\Finance\Models\FinContact;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\Finance\Support\Money;
use App\Modules\HomeCare\Http\Requests\Visits\ManageBillingRequest;
use App\Modules\HomeCare\Models\HcClientBilling;
use App\Modules\HomeCare\Models\HcServiceRate;
use App\Modules\HomeCare\Models\HcVisitType;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Services\VisitBilling;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Rates, who pays for each client, and turning approved visits into draft invoices. */
final class BillingController extends Controller
{
    use ResolvesHomeCareTenant;

    public function index(Request $request, VisitBilling $billing, ScheduleSettings $settings, FinanceSettings $finance): View
    {
        $tenantId = $this->allow($request, 'homecare.billing');
        $timezone = $settings->for($tenantId)->timezone;
        $enabled = $this->financeEnabled($tenantId);
        $last = CarbonImmutable::now($timezone ?? 'UTC')->subMonthNoOverflow();
        $from = $request->filled('from') ? CarbonImmutable::parse((string) $request->query('from')) : $last->startOfMonth();
        $to = $request->filled('to') ? CarbonImmutable::parse((string) $request->query('to')) : $last->endOfMonth();

        $preview = $enabled && $timezone !== null ? $billing->preview($tenantId, $from, $to) : null;

        return view('home-care::billing.index', [
            'enabled' => $enabled, 'timezone' => $timezone, 'from' => $from, 'to' => $to, 'preview' => $preview,
            'currency' => $enabled ? $finance->for($tenantId)->base_currency : 'GHS', 'lines' => $preview === null ? collect() : $preview['ready']->groupBy(fn (array $row): int => $row['payer']->contact_id)->map(fn ($rows) => $billing->lines($rows)),
            'contacts' => $enabled ? FinContact::query()->where('tenant_id', $tenantId)->whereIn('id', HcClientBilling::query()->where('tenant_id', $tenantId)->pluck('contact_id'))->get()->keyBy('id') : collect(),
        ]);
    }

    public function drafts(ManageBillingRequest $request, VisitBilling $billing): RedirectResponse
    {
        $tenantId = $this->tenantId($request);

        try {
            $invoices = $billing->createDrafts($tenantId, CarbonImmutable::parse($request->validated('from')), CarbonImmutable::parse($request->validated('to')), $this->actorId($request));
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', $invoices->count().' draft invoice(s) created in Finance. Review and send them from Finance.')
            ->with('invoice_links', $invoices->map(fn ($invoice): array => ['url' => route('finance.invoices.show', $invoice->uuid), 'label' => $invoice->contact?->name ?? 'Invoice'])->all());
    }

    public function rates(Request $request, ScheduleSettings $settings, FinanceSettings $finance): View
    {
        $tenantId = $this->allow($request, 'homecare.billing');
        $enabled = $this->financeEnabled($tenantId);

        return view('home-care::billing.rates', [
            'rates' => HcServiceRate::query()->where('tenant_id', $tenantId)->orderBy('visit_type_id')->orderByDesc('effective_from')->get(),
            'types' => HcVisitType::query()->where('tenant_id', $tenantId)->orderBy('name')->get()->keyBy('id'),
            'clients' => \App\Modules\HomeCare\Models\HcClient::query()->where('tenant_id', $tenantId)->with('beneficiary:id,full_name')->get()->sortBy(fn ($client): string => (string) $client->beneficiary?->full_name)->keyBy('id'),
            'currency' => $enabled ? $finance->for($tenantId)->base_currency : 'GHS', 'increment' => $settings->for($tenantId)->billing_increment_minutes, 'enabled' => $enabled,
        ]);
    }

    public function storeRate(ManageBillingRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $type = HcVisitType::query()->where('tenant_id', $tenantId)->where('uuid', $request->validated('visit_type_uuid'))->firstOrFail();
        $client = $request->filled('client_uuid') ? $this->clientFor($tenantId, (string) $request->validated('client_uuid')) : null;

        HcServiceRate::query()->create([
            'tenant_id' => $tenantId, 'visit_type_id' => $type->id, 'client_id' => $client?->id, 'unit' => $request->validated('unit'),
            'bill_rate' => Money::toMinor($request->validated('bill_rate')), 'effective_from' => $request->validated('effective_from'), 'is_active' => true,
        ]);

        return back()->with('success', 'Rate saved.');
    }

    public function toggleRate(Request $request, string $rate): RedirectResponse
    {
        $model = HcServiceRate::query()->where('tenant_id', $this->allow($request, 'homecare.billing'))->where('uuid', $rate)->firstOrFail();
        $model->update(['is_active' => ! $model->is_active]);

        return back()->with('success', $model->is_active ? 'Rate switched on.' : 'Rate switched off. Visits it covered will need another rate before they can be billed.');
    }

    public function saveSettings(ManageBillingRequest $request, ScheduleSettings $settings): RedirectResponse
    {
        $settings->for($this->tenantId($request))->update(['billing_increment_minutes' => (int) $request->validated('billing_increment_minutes')]);

        return back()->with('success', 'Billing step saved.');
    }

    public function savePayer(ManageBillingRequest $request, string $client): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $model = $this->clientFor($tenantId, $client);
        $contactId = $request->validated('contact_id');

        if ($contactId === null || $contactId === '') {
            HcClientBilling::query()->where('client_id', $model->id)->delete();

            return back()->with('success', 'Billing contact removed.');
        }

        $contact = FinContact::query()->where('tenant_id', $tenantId)->where('is_active', true)->find((int) $contactId);
        if (! $contact instanceof FinContact) {
            return back()->with('error', 'Choose a contact from this organisation\'s Finance contacts.');
        }

        HcClientBilling::query()->updateOrCreate(['tenant_id' => $tenantId, 'client_id' => $model->id], ['contact_id' => $contact->id, 'reference' => $request->validated('reference')]);

        return back()->with('success', 'Billing contact saved.');
    }

    private function financeEnabled(string $tenantId): bool
    {
        return TenantModule::query()->where('tenant_id', $tenantId)->where('module_slug', 'finance')->where('is_enabled', true)->exists();
    }
}
