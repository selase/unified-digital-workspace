<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Http\Requests\CompleteSaleRequest;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Services\SaleService;
use DomainException;
use Illuminate\Http\JsonResponse;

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
        ];
    }
}
