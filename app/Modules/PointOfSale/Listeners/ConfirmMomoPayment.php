<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Listeners;

use App\Modules\Finance\Events\GatewayChargeSucceeded;
use App\Modules\PointOfSale\Services\MomoPromptService;

/** A Paystack charge succeeded: if it was a till's mobile money prompt, complete that sale. Other charges are ignored. */
final class ConfirmMomoPayment
{
    public function __construct(private readonly MomoPromptService $prompts) {}

    public function handle(GatewayChargeSucceeded $event): void
    {
        if (str_starts_with($event->reference, 'pos_')) {
            $this->prompts->confirm($event->tenantId, $event->reference);
        }
    }
}
