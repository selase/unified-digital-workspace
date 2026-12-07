<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Http\Requests\CompleteSaleRequest;
use App\Modules\PointOfSale\Http\Requests\PayPendingSaleRequest;
use App\Modules\PointOfSale\Http\Requests\RefundSaleRequest;
use App\Modules\PointOfSale\Http\Requests\StartMomoPromptRequest;
use App\Modules\PointOfSale\Http\Requests\VoidSaleRequest;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Models\PosShift;
use App\Modules\PointOfSale\Models\PosStaffPin;
use App\Modules\PointOfSale\Services\MomoPromptService;
use App\Modules\PointOfSale\Services\ReturnService;
use App\Modules\PointOfSale\Services\SaleService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class SaleController extends Controller
{
    use ResolvesPosTenant;

    public function index(Request $request): View
    {
        $tenantId = $this->allow($request, 'pos.view');
        $term = mb_trim((string) $request->query('q', ''));

        return view('point-of-sale::sales.index', [
            'term' => $term,
            'sales' => PosSale::query()->where('tenant_id', $tenantId)
                ->when($term !== '', fn ($query) => $query->where('number', 'ilike', '%'.addcslashes($term, '%_\\').'%'))
                ->with('register')->latest('id')->paginate(50)->withQueryString(),
        ]);
    }

    public function show(Request $request, string $sale): View
    {
        $tenantId = $this->allow($request, 'pos.view');
        $model = $this->findSale($tenantId, $sale)->load(['lines', 'payments', 'register', 'shift', 'refunds', 'refundOf']);
        $managerIds = PosStaffPin::query()->where('tenant_id', $tenantId)->pluck('user_id');

        return view('point-of-sale::sales.show', [
            'sale' => $model,
            'canVoid' => ! $model->isRefund() && $model->status === PosSale::STATUS_COMPLETED && $model->shift?->status === PosShift::STATUS_OPEN,
            'canReturn' => ! $model->isRefund() && in_array($model->status, [PosSale::STATUS_COMPLETED, PosSale::STATUS_PART_REFUNDED], true),
            'managers' => User::query()->whereIn('uuid', $managerIds)->orderBy('first_name')->get(),
        ]);
    }

    public function void(VoidSaleRequest $request, string $sale, ReturnService $returns): RedirectResponse
    {
        $model = $this->findSale($this->tenantId($request), $sale);

        try {
            $returns->void($model, $request->user(), (string) $request->validated('reason'), $this->approvalFrom($request->validated()));
        } catch (DomainException $exception) {
            return back()->withErrors(['reason' => $exception->getMessage()])->withInput();
        }

        return back()->with('success', 'Sale voided. The items are back in stock.');
    }

    public function refund(RefundSaleRequest $request, string $sale, ReturnService $returns): RedirectResponse
    {
        $model = $this->findSale($this->tenantId($request), $sale);
        $lines = [];
        foreach ((array) $request->validated('lines') as $lineId => $line) {
            $quantity = (int) round(((float) ($line['quantity'] ?? 0)) * 1000);
            if ($quantity > 0) {
                $lines[] = ['sale_line_id' => (int) $lineId, 'quantity_thousandths' => $quantity, 'restock' => (bool) ($line['restock'] ?? false)];
            }
        }

        try {
            $refund = $returns->refund($model, $request->user(), $lines, (string) $request->validated('method'), $request->validated('reference'), $this->approvalFrom($request->validated()));
        } catch (DomainException $exception) {
            return back()->withErrors(['lines' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('point-of-sale.sales.show', $refund->uuid)->with('success', 'Return recorded. Give back '.\App\Modules\Finance\Support\Money::format(-$refund->total).'.');
    }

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

    /**
     * @param  array<string, mixed>  $data
     * @return array{user_id: string, pin: string}|null
     */
    private function approvalFrom(array $data): ?array
    {
        return ! empty($data['approval_user_id']) && ! empty($data['approval_pin'])
            ? ['user_id' => (string) $data['approval_user_id'], 'pin' => (string) $data['approval_pin']]
            : null;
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
