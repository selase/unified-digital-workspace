<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Http\Requests\CompleteSaleRequest;
use App\Modules\PointOfSale\Http\Requests\PayPendingSaleRequest;
use App\Modules\PointOfSale\Http\Requests\StartMomoPromptRequest;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Services\MomoPromptService;
use App\Modules\PointOfSale\Services\SaleService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SaleController extends Controller
{
    use ResolvesPosTenant;

    public function store(CompleteSaleRequest $request, SaleService $sales): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $register = PosRegister::query()->where('tenant_id', $tenantId)->findOrFail((int) $request->validated('register_id'));

        try {
            $sale = $sales->complete($register, $request->user(), $request->safe()->except('register_id'));
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['sale' => $this->present($sale)], $sale->wasRecentlyCreated ? 201 : 200);
    }

    /** Sends a mobile money prompt to the customer's phone; the sale waits for their approval. */
    public function startMomo(StartMomoPromptRequest $request, MomoPromptService $prompts): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $register = PosRegister::query()->where('tenant_id', $tenantId)->findOrFail((int) $request->validated('register_id'));

        try {
            $sale = $prompts->start($register, $request->user(), $request->safe()->except(['register_id', 'phone', 'provider']), (string) $request->validated('phone'), (string) $request->validated('provider'));
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['sale' => $this->present($sale), 'display_text' => $sale->getAttribute('display_text')], $sale->wasRecentlyCreated ? 201 : 200);
    }

    /** The till polls this while a prompt is waiting. */
    public function status(Request $request, string $sale, MomoPromptService $prompts): JsonResponse
    {
        $model = $this->findSale($this->allow($request, 'pos.sell'), $sale);

        return response()->json(['sale' => $this->present($prompts->refresh($model))]);
    }

    /** Pays a waiting sale another way after its prompt failed. */
    public function payPending(PayPendingSaleRequest $request, string $sale, SaleService $sales): JsonResponse
    {
        $model = $this->findSale($this->tenantId($request), $sale);

        try {
            $paid = $sales->payPending($model, $request->user(), $request->validated('payments'));
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['sale' => $this->present($paid)]);
    }

    public function cancel(Request $request, string $sale, MomoPromptService $prompts): JsonResponse
    {
        $model = $this->findSale($this->allow($request, 'pos.sell'), $sale);

        return response()->json(['sale' => $this->present($prompts->cancel($model))]);
    }

    private function findSale(string $tenantId, string $uuid): PosSale
    {
        return PosSale::query()->where('tenant_id', $tenantId)->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(PosSale $sale): array
    {
        return [
            'uuid' => $sale->uuid,
            'number' => $sale->number,
            'status' => $sale->status,
            'subtotal' => $sale->subtotal,
            'discount_total' => $sale->discount_total,
            'tax_total' => $sale->tax_total,
            'total' => $sale->total,
            'rounding' => $sale->rounding,
            'paid_total' => $sale->paid_total,
            'change_given' => $sale->change_given,
            'payments' => $sale->payments()->get(['method', 'amount', 'status'])->toArray(),
        ];
    }
}
