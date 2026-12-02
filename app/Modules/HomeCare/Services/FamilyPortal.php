<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\Finance\Models\FinContact;
use App\Modules\Finance\Models\FinInvoice;
use App\Modules\HomeCare\Models\HcClientBilling;
use App\Modules\HomeCare\Models\HcContact;
use App\Modules\HomeCare\Models\HcVisit;
use Illuminate\Support\Collection;

/**
 * What a family member may see. Eligibility is checked again on every request, so removing a contact or withdrawing
 * consent ends access at once. Only plain facts about visits are shown: never notes, incidents, locations or door codes.
 */
final class FamilyPortal
{
    public const UPCOMING_DAYS = 14;

    public const RECENT_DAYS = 30;

    private const SHOWN_INVOICE_STATUSES = [FinInvoice::STATUS_SENT, FinInvoice::STATUS_PARTLY_PAID, FinInvoice::STATUS_PAID];

    public function __construct(private readonly ScheduleSettings $settings) {}

    /** Why this contact cannot use the portal, or null when they can. */
    public function problem(HcContact $contact): ?string
    {
        $contact->loadMissing('client.beneficiary');
        $client = $contact->client;

        return match (true) {
            ! $contact->may_receive_updates => 'Not marked to receive updates.',
            mb_trim((string) $contact->email) === '' => 'No email address.',
            $client === null || $client->status === 'ended' => 'The client is no longer receiving care.',
            $client->beneficiary === null || ! $client->beneficiary->hasValidConsent() => 'No valid consent is recorded for the client.',
            default => null,
        };
    }

    public function isEligible(HcContact $contact): bool
    {
        return $this->problem($contact) === null;
    }

    /** @return Collection<int, HcContact> */
    public function contactsForEmail(string $tenantId, string $email): Collection
    {
        return HcContact::query()->where('tenant_id', $tenantId)->whereRaw('lower(email) = ?', [mb_strtolower(mb_trim($email))])->where('may_receive_updates', true)->get()
            ->filter(fn (HcContact $contact): bool => $this->isEligible($contact))->values();
    }

    /**
     * @return array{client: string, timezone: string, upcoming: list<array<string, mixed>>, recent: list<array<string, mixed>>, invoices: Collection<int, FinInvoice>}
     */
    public function summary(HcContact $contact): array
    {
        $contact->loadMissing('client.beneficiary');
        $timezone = $this->settings->for($contact->tenant_id)->timezone ?? 'UTC';
        $visits = HcVisit::query()->where('tenant_id', $contact->tenant_id)->where('client_id', $contact->client_id)
            ->where('starts_at', '>=', now()->subDays(self::RECENT_DAYS))->where('starts_at', '<', now()->addDays(self::UPCOMING_DAYS))
            ->with('type:id,name', 'employee:id,tenant_id,first_name', 'tasks')->orderBy('starts_at')->get();

        $cards = $visits->map(fn (HcVisit $visit): array => $this->card($visit, $timezone));

        return [
            'client' => explode(' ', mb_trim((string) $contact->client->beneficiary?->full_name))[0] ?: 'your family member',
            'timezone' => $timezone,
            'upcoming' => $cards->filter(fn (array $card): bool => $card['upcoming'])->values()->all(),
            'recent' => $cards->reject(fn (array $card): bool => $card['upcoming'])->reverse()->values()->all(),
            'invoices' => $this->invoices($contact),
        ];
    }

    /** @return array<string, mixed> */
    private function card(HcVisit $visit, string $timezone): array
    {
        $start = $visit->starts_at->copy()->timezone($timezone);
        $upcoming = $visit->ends_at->isFuture() && $visit->outcome === null;
        $cancelled = $visit->isCancelled();

        $status = match (true) {
            $cancelled => 'Cancelled',
            $visit->review_status === HcVisit::REVIEW_REJECTED || in_array($visit->outcome, [HcVisit::OUTCOME_NOT_DELIVERED, HcVisit::OUTCOME_MISSED], true) => 'Not completed. The care team has been told.',
            $visit->outcome === HcVisit::OUTCOME_COMPLETED && $visit->checked_in_at !== null => 'Completed, '.$visit->checked_in_at->copy()->timezone($timezone)->format('H:i').' to '.($visit->checked_out_at?->copy()->timezone($timezone)->format('H:i') ?? '…'),
            $visit->outcome === HcVisit::OUTCOME_IN_PROGRESS => 'In progress',
            $upcoming => 'Planned',
            default => 'Awaiting an update',
        };

        return [
            'upcoming' => $upcoming || ($cancelled && $visit->starts_at->isFuture()), 'date' => $start->format('D j M'), 'time' => $start->format('H:i').'–'.$visit->ends_at->copy()->timezone($timezone)->format('H:i'),
            'type' => $visit->type->name, 'caregiver' => $visit->employee?->first_name, 'status' => $status,
            'tasks' => $visit->outcome === HcVisit::OUTCOME_COMPLETED ? $visit->tasks->where('done', true)->pluck('title')->values()->all() : [],
        ];
    }

    /** Invoices are only shown to the contact whose email is the client's Finance billing contact. @return Collection<int, FinInvoice> */
    private function invoices(HcContact $contact): Collection
    {
        $billing = HcClientBilling::query()->where('client_id', $contact->client_id)->first();
        $payer = $billing === null ? null : FinContact::query()->where('tenant_id', $contact->tenant_id)->find($billing->contact_id);
        if ($payer === null || mb_trim((string) $payer->email) === '' || mb_strtolower(mb_trim((string) $payer->email)) !== mb_strtolower(mb_trim((string) $contact->email))) {
            return collect();
        }

        return FinInvoice::query()->where('tenant_id', $contact->tenant_id)->where('contact_id', $payer->id)->where('type', FinInvoice::TYPE_INVOICE)
            ->whereIn('status', self::SHOWN_INVOICE_STATUSES)->orderByDesc('issue_date')->limit(12)->get();
    }
}
