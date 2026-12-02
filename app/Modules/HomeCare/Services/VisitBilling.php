<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\Finance\Models\FinContact;
use App\Modules\Finance\Models\FinInvoice;
use App\Modules\Finance\Services\InvoiceService;
use App\Modules\HomeCare\Models\HcClientBilling;
use App\Modules\HomeCare\Models\HcServiceRate;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitBilling;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns approved visits into draft Finance invoices, one per payer. A visit can be billed once; voiding its invoice frees it again.
 */
final class VisitBilling
{
    private const PAID = [HcVisit::REVIEW_AUTO, HcVisit::REVIEW_APPROVED, HcVisit::REVIEW_ADJUSTED];

    public function __construct(private readonly ScheduleSettings $settings, private readonly RateResolver $rates, private readonly InvoiceService $invoices) {}

    /**
     * What could be billed for the period, what could not and why, and how many visits are still waiting for review.
     *
     * @return array{ready: Collection<int, array{visit: HcVisit, rate: HcServiceRate, payer: HcClientBilling, quantity: int, amount: int}>, blocked: Collection<int, array{visit: HcVisit, reason: string}>, waiting: int}
     */
    public function preview(string $tenantId, CarbonInterface $from, CarbonInterface $to): array
    {
        $setting = $this->settings->for($tenantId);
        $timezone = $this->settings->timezoneOrFail($tenantId);
        $start = CarbonImmutable::parse($from->toDateString(), $timezone)->startOfDay()->utc();
        $end = CarbonImmutable::parse($to->toDateString(), $timezone)->endOfDay()->utc();

        $base = HcVisit::query()->where('tenant_id', $tenantId)->where('status', HcVisit::ASSIGNED)->whereBetween('starts_at', [$start, $end]);
        $waiting = (clone $base)->where('review_status', HcVisit::REVIEW_NEEDS)->count();
        $visits = (clone $base)->whereIn('review_status', self::PAID)->where('approved_minutes', '>', 0)->with('client.beneficiary:id,full_name', 'type:id,name')->orderBy('starts_at')->get();
        $billed = $this->billedIds($visits);
        $visits = $visits->reject(fn (HcVisit $visit): bool => $billed->contains($visit->id))->values();

        $payers = HcClientBilling::query()->where('tenant_id', $tenantId)->whereIn('client_id', $visits->pluck('client_id')->unique())->get()->keyBy('client_id');
        $contacts = FinContact::query()->where('tenant_id', $tenantId)->whereIn('id', $payers->pluck('contact_id'))->get()->keyBy('id');

        $ready = collect();
        $blocked = collect();
        foreach ($visits as $visit) {
            $payer = $payers->get($visit->client_id);
            if (! $payer instanceof HcClientBilling || ! $contacts->has($payer->contact_id)) {
                $blocked->push(['visit' => $visit, 'reason' => 'no_payer']);

                continue;
            }
            $rate = $this->rates->for($visit, $timezone);
            if (! $rate instanceof HcServiceRate) {
                $blocked->push(['visit' => $visit, 'reason' => 'no_rate']);

                continue;
            }

            $quantity = $this->quantity($visit, $rate, $setting->billing_increment_minutes);
            $ready->push(['visit' => $visit, 'rate' => $rate, 'payer' => $payer, 'quantity' => $quantity, 'amount' => (int) round($quantity * $rate->bill_rate / 1000)]);
        }

        return ['ready' => $ready, 'blocked' => $blocked, 'waiting' => $waiting];
    }

    /**
     * Creates a draft invoice per payer for everything ready in the period.
     *
     * @return Collection<int, FinInvoice>
     *
     * @throws DomainException when nothing can be billed
     */
    public function createDrafts(string $tenantId, CarbonInterface $from, CarbonInterface $to, ?string $userId = null): Collection
    {
        $ready = $this->preview($tenantId, $from, $to)['ready'];
        if ($ready->isEmpty()) {
            throw new DomainException('There is nothing ready to bill for that period.');
        }

        $period = $from->format('j M Y').' to '.$to->format('j M Y');
        $invoices = collect();

        foreach ($ready->groupBy(fn (array $row): int => $row['payer']->contact_id) as $contactId => $rows) {
            $contact = FinContact::query()->where('tenant_id', $tenantId)->findOrFail($contactId);
            $lines = $rows->groupBy(fn (array $row): string => $row['visit']->client_id.'-'.$row['rate']->id)->map(function (Collection $group): array {
                $first = $group->first();
                $thousandths = (int) $group->sum('quantity');
                $unit = $first['rate']->unit === HcServiceRate::HOUR ? ', '.mb_rtrim(mb_rtrim(number_format($thousandths / 1000, 2), '0'), '.').' h' : '';

                return [
                    'description' => $first['visit']->type->name.', '.$first['visit']->client->beneficiary->full_name.': '.$group->count().' visit'.($group->count() === 1 ? '' : 's').$unit,
                    'quantity' => $thousandths / 1000, 'unit_price' => $first['rate']->bill_rate,
                ];
            })->values()->all();

            $references = $rows->map(fn (array $row): ?string => $row['payer']->reference)->filter()->unique()->implode(', ');
            $invoice = $this->invoices->saveDraft($tenantId, $contact, [
                'issue_date' => today()->toDateString(),
                'notes' => 'Home care visits, '.$period.'.'.($references !== '' ? ' Reference: '.$references.'.' : ''),
            ], $lines, null, $userId);

            DB::transaction(fn () => HcVisitBilling::query()->insert($rows->map(fn (array $row): array => [
                'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'visit_id' => $row['visit']->id, 'invoice_id' => $invoice->id, 'rate_id' => $row['rate']->id,
                'quantity_thousandths' => $row['quantity'], 'unit_price' => $row['rate']->bill_rate, 'amount' => $row['amount'], 'created_at' => now(), 'updated_at' => now(),
            ])->all()));

            $invoices->push($invoice);
        }

        return $invoices;
    }

    /** True when the visit is on an invoice that has not been voided. */
    public function isBilled(HcVisit $visit): bool
    {
        return $this->billedIds(collect([$visit]))->contains($visit->id);
    }

    /**
     * @param  Collection<int, HcVisit>  $visits
     * @return Collection<int, int>
     */
    private function billedIds(Collection $visits): Collection
    {
        $links = HcVisitBilling::query()->whereIn('visit_id', $visits->pluck('id'))->get(['visit_id', 'invoice_id']);
        if ($links->isEmpty()) {
            return collect();
        }

        $live = FinInvoice::query()->whereIn('id', $links->pluck('invoice_id')->unique())->where('status', '!=', FinInvoice::STATUS_VOID)->pluck('id');

        return $links->filter(fn (HcVisitBilling $link): bool => $live->contains($link->invoice_id))->pluck('visit_id')->unique()->values();
    }

    private function quantity(HcVisit $visit, HcServiceRate $rate, int $incrementMinutes): int
    {
        if ($rate->unit === HcServiceRate::VISIT) {
            return 1000;
        }

        $increment = max(1, $incrementMinutes);
        $billable = (int) ceil((int) $visit->approved_minutes / $increment) * $increment;

        return (int) round($billable * 1000 / 60);
    }
}
