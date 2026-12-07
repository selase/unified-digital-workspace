<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Models\FinTax;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\Finance\Support\Money;
use App\Modules\PointOfSale\Mail\ReceiptMail;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosSale;
use App\Services\Sms\SmsManager;
use DomainException;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/** Builds a receipt and sends it: a signed web copy, an email, or an SMS with the link. */
final class ReceiptSender
{
    public const LINK_DAYS = 90;

    public function __construct(
        private readonly FinanceSettings $financeSettings,
        private readonly PosSettings $settings,
        private readonly SmsManager $sms,
    ) {}

    /** A link anyone can open for 90 days without logging in. */
    public function url(PosSale $sale): string
    {
        return URL::temporarySignedRoute('point-of-sale.receipts.public', now()->addDays(self::LINK_DAYS), ['tenant' => $sale->tenant_id, 'sale' => $sale->uuid]);
    }

    public function email(PosSale $sale, string $email): void
    {
        $receipt = $this->data($sale);
        Mail::to($email)->queue(new ReceiptMail($receipt, $this->url($sale)));
    }

    public function sms(PosSale $sale, string $phone): void
    {
        $tenant = Tenant::query()->find($sale->tenant_id) ?? throw new DomainException('Organisation not found.');
        $receipt = $this->data($sale);
        $this->sms->send($tenant, $phone, "{$receipt['business']['name']}: receipt {$receipt['number']}, total ".Money::format($receipt['grand_total'], $receipt['currency']).'. '.$this->url($sale));
    }

    /**
     * Everything a receipt shows, in the shape the receipt views expect.
     *
     * @return array<string, mixed>
     */
    public function data(PosSale $sale): array
    {
        $sale->loadMissing(['lines', 'payments', 'register', 'refundOf']);
        $tenantId = (string) $sale->tenant_id;
        $finance = $this->financeSettings->for($tenantId);
        $settings = $this->settings->for($tenantId);
        $taxNames = FinTax::query()->where('tenant_id', $tenantId)->pluck('name', 'id');
        $taxes = [];
        foreach ($sale->lines as $line) {
            if ($line->tax_id !== null && $line->tax_amount !== 0) {
                $name = (string) ($taxNames[$line->tax_id] ?? 'Tax');
                $taxes[$name] = ($taxes[$name] ?? 0) + (int) $line->tax_amount;
            }
        }
        $when = ($sale->completed_at ?? $sale->created_at)?->copy()->setTimezone((string) config('app.timezone'));

        return [
            'business' => [
                'name' => (string) ($finance->legal_name ?: Tenant::query()->whereKey($tenantId)->value('name') ?: config('app.name')),
                'address' => $finance->address,
                'phone' => $finance->phone,
                'tax_number' => $finance->tax_number,
            ],
            'header' => $settings->receipt_header,
            'footer' => $settings->receipt_footer,
            'width' => (int) $settings->receipt_width === 58 ? 58 : 80,
            'currency' => (string) ($finance->base_currency ?: 'GHS'),
            'number' => $sale->number,
            'status' => $sale->status,
            'is_refund' => $sale->isRefund(),
            'original_number' => $sale->refundOf?->number,
            'when' => $when?->format('j M Y, H:i'),
            'register' => $sale->register?->name,
            'cashier' => User::query()->where('uuid', $sale->cashier_id)->value('first_name'),
            'lines' => $sale->lines->map(fn ($line): array => [
                'description' => $line->description,
                'quantity' => mb_rtrim(mb_rtrim(number_format(abs($line->quantity_thousandths) / 1000, 3), '0'), '.'),
                'unit_price' => (int) $line->unit_price,
                'discount' => (int) $line->discount,
                'line_total' => (int) $line->line_total,
            ])->all(),
            'subtotal' => (int) $sale->subtotal,
            'discount_total' => (int) $sale->discount_total,
            'taxes' => $taxes,
            'total' => (int) $sale->total,
            'rounding' => (int) $sale->rounding,
            'grand_total' => (int) $sale->total + (int) $sale->rounding,
            'payments' => $sale->payments->where('status', PosPayment::PAID)->map(fn (PosPayment $payment): array => [
                'method' => PosPayment::METHODS[$payment->method] ?? $payment->method,
                'amount' => (int) $payment->amount,
                'reference' => $this->mask($payment->reference ?? $payment->gateway_reference),
            ])->values()->all(),
            'change' => (int) $sale->change_given,
        ];
    }

    /** Only the last 4 characters of a payment reference are printed. */
    private function mask(?string $reference): ?string
    {
        if ($reference === null || $reference === '') {
            return null;
        }

        return '****'.mb_substr($reference, -4);
    }
}
