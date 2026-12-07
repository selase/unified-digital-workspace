<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Contracts\FinancePaymentGateway;
use App\Modules\Finance\Models\FinContact;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\Finance\Support\ActivateTenant;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Services\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Mobile money prompts through the business's own Paystack account. The sale is recorded as waiting for
 * payment; stock only leaves when the payment is confirmed, by the webhook or the till's status check,
 * whichever comes first.
 */
final class MomoPromptService
{
    public const PROVIDERS = ['mtn' => 'MTN', 'vod' => 'Telecel', 'atl' => 'AirtelTigo'];

    private const NOT_CONNECTED = 'Mobile money prompts need your Paystack account connected in Finance settings.';

    public function __construct(
        private readonly FinancePaymentGateway $gateway,
        private readonly SaleService $sales,
        private readonly BasketCalculator $calculator,
        private readonly FinanceSettings $financeSettings,
    ) {}

    /**
     * @param  array{client_reference: string, lines: list<array{pos_item_id: int, quantity_thousandths: int, discount?: array{type: string, value: int}|null}>, basket_discount?: array{type: string, value: int}|null, contact_id?: int|null, approval?: array{user_id: string, pin: string}|null}  $payload
     * @return PosSale with `display_text` set as a transient attribute when the gateway sent one
     */
    public function start(PosRegister $register, User $cashier, array $payload, string $phone, string $provider): PosSale
    {
        $tenantId = (string) $register->tenant_id;
        if (! $this->gateway->isConfigured($tenantId)) {
            throw new DomainException(self::NOT_CONNECTED);
        }
        if (! array_key_exists($provider, self::PROVIDERS)) {
            throw new DomainException('Choose MTN, Telecel or AirtelTigo.');
        }
        $phone = $this->normalisePhone($phone);
        if (($existing = $this->sales->existing($tenantId, (string) $payload['client_reference'])) !== null) {
            return $existing;
        }

        $shift = $this->sales->openShift($register);
        $totals = $this->calculator->calculate($tenantId, $payload['lines'], $payload['basket_discount'] ?? null);
        $approvedBy = $this->sales->approveDiscount($tenantId, $totals, $payload['approval'] ?? null);
        $contactId = $this->sales->contact($tenantId, $payload['contact_id'] ?? null);
        $email = $this->email($tenantId, $contactId);
        $reference = 'pos_'.Str::lower((string) Str::ulid());

        [$sale, $payment] = DB::connection('tenant')->transaction(function () use ($register, $shift, $cashier, $payload, $totals, $contactId, $approvedBy, $reference, $phone, $provider): array {
            $sale = $this->sales->createSale($register, $shift, $cashier, (string) $payload['client_reference'], $totals, $contactId, $approvedBy, PosSale::STATUS_PENDING_PAYMENT, ['paid_total' => $totals->total]);
            $payment = $sale->payments()->create([
                'tenant_id' => $sale->tenant_id, 'method' => 'momo_prompt', 'amount' => $totals->total, 'status' => PosPayment::PENDING,
                'gateway_reference' => $reference, 'phone' => $phone, 'provider' => $provider, 'received_by' => (string) $cashier->uuid,
            ]);

            return [$sale, $payment];
        });

        try {
            $result = $this->gateway->chargeMobileMoney($tenantId, $email, $totals->total, $this->currency($tenantId), $phone, $provider, $reference, [
                'type' => 'pos_sale', 'tenant_id' => $tenantId, 'pos_sale_uuid' => (string) $sale->uuid,
            ]);
        } catch (Throwable $error) {
            report($error);
            $result = ['status' => 'failed', 'reference' => $reference, 'display_text' => 'The prompt could not be sent. Try again or take another payment.'];
        }

        if ($result['status'] === 'failed') {
            $payment->update(['status' => PosPayment::FAILED]);
        } elseif ($result['status'] === 'success') {
            $this->confirm($tenantId, $reference);
        }

        $sale = $sale->refresh();
        $sale->setAttribute('display_text', $result['display_text']);

        return $sale;
    }

    /** Confirms a prompt payment after checking it with the gateway. Safe to call any number of times. */
    public function confirm(string $tenantId, string $reference): ?PosSale
    {
        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant instanceof Tenant) {
            return null;
        }
        if ((string) app(TenantContext::class)->getTenant()?->id !== $tenantId) {
            ActivateTenant::for($tenant);
        }

        $payment = PosPayment::query()->where('tenant_id', $tenantId)->where('gateway_reference', $reference)->where('method', 'momo_prompt')->with('sale')->first();
        if (! $payment instanceof PosPayment || $payment->sale === null) {
            return null;
        }
        if ($payment->status === PosPayment::PAID) {
            return $payment->sale;
        }

        $result = $this->gateway->verify($tenantId, $reference);
        if (! $result['paid'] || $result['amount'] !== (int) $payment->amount || ($result['metadata']['pos_sale_uuid'] ?? null) !== (string) $payment->sale->uuid) {
            return null;
        }

        return DB::connection('tenant')->transaction(function () use ($payment): PosSale {
            $locked = PosPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $sale = PosSale::query()->whereKey($locked->sale_id)->lockForUpdate()->firstOrFail();
            if ($locked->status === PosPayment::PAID) {
                return $sale;
            }
            $locked->update(['status' => PosPayment::PAID]);

            return in_array($sale->status, [PosSale::STATUS_PENDING_PAYMENT, PosSale::STATUS_FAILED], true)
                ? $this->sales->finalize($sale, $locked->received_by, forceAllowNegative: true)
                : $sale;
        });
    }

    /** The till asks how the prompt is going: confirms it, marks it failed, or leaves it waiting. */
    public function refresh(PosSale $sale): PosSale
    {
        $payment = $sale->payments()->where('method', 'momo_prompt')->where('status', PosPayment::PENDING)->latest('id')->first();
        if ($sale->status !== PosSale::STATUS_PENDING_PAYMENT || ! $payment instanceof PosPayment) {
            return $sale->refresh();
        }

        $result = $this->gateway->verify((string) $sale->tenant_id, (string) $payment->gateway_reference);
        if ($result['paid']) {
            return $this->confirm((string) $sale->tenant_id, (string) $payment->gateway_reference) ?? $sale->refresh();
        }
        if (in_array($result['status'], ['failed', 'abandoned', 'reversed'], true)) {
            $payment->update(['status' => PosPayment::FAILED]);
        }

        return $sale->refresh();
    }

    /** Gives up on a sale nobody paid: the basket is not sold and nothing leaves stock. */
    public function cancel(PosSale $sale): PosSale
    {
        $sale = $this->refresh($sale);
        if ($sale->status !== PosSale::STATUS_PENDING_PAYMENT) {
            return $sale;
        }
        DB::connection('tenant')->transaction(function () use ($sale): void {
            $sale->payments()->where('status', PosPayment::PENDING)->update(['status' => PosPayment::FAILED]);
            $sale->update(['status' => PosSale::STATUS_FAILED]);
        });

        return $sale->refresh();
    }

    /** Ghana numbers as Paystack expects them: 10 digits starting with 0. */
    private function normalisePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '233') && mb_strlen($digits) === 12) {
            $digits = '0'.mb_substr($digits, 3);
        }
        if (preg_match('/^0\d{9}$/', $digits) !== 1) {
            throw new DomainException('Enter a 10-digit mobile money number, for example 024 412 3456.');
        }

        return $digits;
    }

    private function email(string $tenantId, ?int $contactId): string
    {
        $contactEmail = $contactId !== null ? FinContact::query()->whereKey($contactId)->value('email') : null;
        $email = $contactEmail ?: $this->financeSettings->for($tenantId)->email;
        if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Add your business email under Finance settings; Paystack needs one for mobile money prompts.');
        }

        return $email;
    }

    private function currency(string $tenantId): string
    {
        return (string) ($this->financeSettings->for($tenantId)->base_currency ?: 'GHS');
    }
}
