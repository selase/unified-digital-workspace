<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Finance\Contracts\FinancePaymentGateway;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Http\Requests\HoldBasketRequest;
use App\Modules\PointOfSale\Http\Requests\QuoteBasketRequest;
use App\Modules\PointOfSale\Models\PosCategory;
use App\Modules\PointOfSale\Models\PosHeldBasket;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosShift;
use App\Modules\PointOfSale\Models\PosStaffPin;
use App\Modules\PointOfSale\Services\BasketCalculator;
use App\Modules\PointOfSale\Services\HeldBaskets;
use App\Modules\PointOfSale\Services\MomoPromptService;
use App\Modules\PointOfSale\Services\PosCatalog;
use App\Modules\PointOfSale\Services\PosSettings;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The till screen and the small JSON calls it makes. Completing and prompting go through SaleController. */
final class SellController extends Controller
{
    use ResolvesPosTenant;

    public function __construct(private readonly PosSettings $settings, private readonly PosCatalog $catalog) {}

    public function index(Request $request, FinancePaymentGateway $gateway, FinanceSettings $finance): View
    {
        $tenantId = $this->allow($request, 'pos.sell');
        $registers = PosRegister::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get();
        $register = $registers->firstWhere('id', (int) $request->query('register')) ?? ($registers->count() === 1 ? $registers->first() : null);
        $shift = $register instanceof PosRegister ? PosShift::openFor($register) : null;
        $settings = $this->settings->for($tenantId);

        if (! $register instanceof PosRegister || ! $shift instanceof PosShift) {
            return view('point-of-sale::sell-start', ['registers' => $registers, 'register' => $register]);
        }

        $features = (array) $settings->features;
        $methods = ['cash' => 'Cash', 'card' => 'Card', 'momo_manual' => 'MoMo transfer'];
        if ($gateway->isConfigured($tenantId)) {
            $methods = ['cash' => 'Cash', 'momo_prompt' => 'MoMo prompt', 'card' => 'Card', 'momo_manual' => 'MoMo transfer'];
        }

        return view('point-of-sale::sell', [
            'register' => $register,
            'shift' => $shift,
            'config' => [
                'registerId' => $register->id,
                'currency' => (string) ($finance->for($tenantId)->base_currency ?: 'GHS'),
                'cashRounding' => (string) $settings->cash_rounding,
                'autoPrint' => (bool) $settings->auto_print,
                'features' => $features,
                'methods' => $methods,
                'providers' => MomoPromptService::PROVIDERS,
                'categories' => PosCategory::query()->where('tenant_id', $tenantId)->orderBy('position')->orderBy('name')->get(['id', 'name', 'colour']),
                'quickKeys' => ($features['quick_keys'] ?? false) ? $this->quickKeys($tenantId) : [],
                'managers' => User::query()->whereIn('uuid', PosStaffPin::query()->where('tenant_id', $tenantId)->pluck('user_id'))->orderBy('first_name')->get()
                    ->map(fn (User $user): array => ['id' => (string) $user->uuid, 'name' => $user->name])->values(),
                'urls' => [
                    'search' => route('point-of-sale.sell.search'),
                    'barcode' => route('point-of-sale.sell.barcode', ['code' => '__CODE__']),
                    'quote' => route('point-of-sale.sell.quote'),
                    'complete' => route('point-of-sale.sell.complete'),
                    'momo' => route('point-of-sale.sell.momo'),
                    'momoStatus' => route('point-of-sale.sell.momo.status', ['sale' => '__SALE__']),
                    'pay' => route('point-of-sale.sales.pay', ['sale' => '__SALE__']),
                    'cancel' => route('point-of-sale.sales.cancel', ['sale' => '__SALE__']),
                    'held' => route('point-of-sale.sell.held'),
                    'receipt' => route('point-of-sale.sales.show', ['sale' => '__SALE__']),
                    'print' => route('point-of-sale.receipts.print', ['sale' => '__SALE__']),
                ],
            ],
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $tenantId = $this->allow($request, 'pos.sell');
        $term = mb_substr((string) $request->query('q', ''), 0, 100);

        return response()->json(['items' => mb_trim($term) === '' ? [] : $this->catalog->search($tenantId, $term)->map(fn (PosItem $item): array => $this->present($item))->values()]);
    }

    public function barcode(Request $request, string $code): JsonResponse
    {
        $tenantId = $this->allow($request, 'pos.sell');
        $item = $this->catalog->findByBarcode($tenantId, mb_substr($code, 0, 64));

        return $item instanceof PosItem
            ? response()->json(['item' => $this->present($item->loadMissing('finItem'))])
            : response()->json(['message' => 'No item has barcode '.$code.'.'], 404);
    }

    public function quote(QuoteBasketRequest $request, BasketCalculator $calculator): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $settings = $this->settings->for($tenantId);

        try {
            $totals = $calculator->calculate($tenantId, $request->validated('lines'), $request->validated('basket_discount'));
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['totals' => [
            'lines' => $totals->lines,
            'subtotal' => $totals->subtotal,
            'discount_total' => $totals->discount_total,
            'tax_total' => $totals->tax_total,
            'total' => $totals->total,
            'cash_rounding' => $totals->cashRounding((string) $settings->cash_rounding),
            'max_discount_bp' => $totals->maxDiscountBp,
            'needs_approval' => $totals->maxDiscountBp > (int) $settings->discount_limit_bp,
        ]]);
    }

    public function heldIndex(Request $request, HeldBaskets $held): JsonResponse
    {
        $register = $this->register($this->allow($request, 'pos.sell'), (int) $request->query('register_id'));

        return response()->json(['held' => $held->list($register)->map(fn (PosHeldBasket $basket): array => [
            'uuid' => $basket->uuid, 'label' => $basket->label, 'lines' => count((array) ($basket->payload['lines'] ?? [])), 'held_at' => $basket->created_at?->format('H:i'),
        ])->values()]);
    }

    public function hold(HoldBasketRequest $request, HeldBaskets $held): JsonResponse
    {
        $register = $this->register($this->tenantId($request), (int) $request->validated('register_id'));

        try {
            $basket = $held->hold($register, $request->user(), (string) $request->validated('label'), (array) $request->validated('payload'));
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['held' => ['uuid' => $basket->uuid, 'label' => $basket->label]], 201);
    }

    public function take(Request $request, string $held, HeldBaskets $baskets): JsonResponse
    {
        $register = $this->register($this->allow($request, 'pos.sell'), (int) $request->query('register_id'));
        $basket = $baskets->take($register, $held);
        abort_unless($basket instanceof PosHeldBasket, 404);

        return response()->json(['payload' => $basket->payload, 'label' => $basket->label]);
    }

    /** @return list<array<string, mixed>> */
    private function quickKeys(string $tenantId): array
    {
        return PosItem::query()->where('tenant_id', $tenantId)->where('is_visible', true)->whereNotNull('quick_key_position')
            ->whereHas('finItem', fn ($item) => $item->where('is_active', true))
            ->with('finItem')->orderBy('quick_key_position')->limit(60)->get()
            ->map(fn (PosItem $item): array => $this->present($item))->values()->all();
    }

    /** @return array<string, mixed> */
    private function present(PosItem $item): array
    {
        return [
            'id' => $item->id,
            'name' => (string) $item->finItem?->name,
            'sku' => $item->finItem?->sku,
            'price' => (int) $item->shelf_price,
            'category_id' => $item->category_id,
            'sold_by_weight' => (bool) $item->sold_by_weight,
        ];
    }

    private function register(string $tenantId, int $registerId): PosRegister
    {
        return PosRegister::query()->where('tenant_id', $tenantId)->where('is_active', true)->findOrFail($registerId);
    }
}
