<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\FinItem;
use App\Modules\Finance\Models\FinTax;
use App\Modules\Finance\Services\StockService;
use App\Modules\Finance\Support\Money;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Http\Requests\SaveItemRequest;
use App\Modules\PointOfSale\Models\PosBarcode;
use App\Modules\PointOfSale\Models\PosCategory;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Services\PosCatalog;
use App\Modules\PointOfSale\Services\PosSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Items at the till. Saving one here creates or updates the Finance item behind it. */
final class ItemController extends Controller
{
    use ResolvesPosTenant;

    public function __construct(private readonly PosCatalog $catalog, private readonly PosSettings $settings) {}

    public function index(Request $request, StockService $stock): View
    {
        $tenantId = $this->allow($request, 'pos.items.manage');
        $term = mb_trim((string) $request->query('q', ''));

        $items = PosItem::query()->where('tenant_id', $tenantId)->with(['finItem', 'category', 'barcodes'])
            ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereHas('finItem', fn (Builder $item) => $item->where('name', 'ilike', '%'.addcslashes($term, '%_\\').'%')->orWhere('sku', 'ilike', $term))
                ->orWhereHas('barcodes', fn (Builder $barcode) => $barcode->where('code', $term))))
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        return view('point-of-sale::items.index', [
            'items' => $items,
            'term' => $term,
            'onHand' => $items->getCollection()->mapWithKeys(fn (PosItem $item): array => [$item->id => $item->finItem?->track_stock ? $stock->onHand($item->finItem) : null]),
            'categories' => PosCategory::query()->where('tenant_id', $tenantId)->orderBy('position')->orderBy('name')->get(),
        ]);
    }

    public function create(Request $request): View
    {
        $tenantId = $this->allow($request, 'pos.items.manage');

        return view('point-of-sale::items.form', $this->formData($tenantId, null));
    }

    public function store(SaveItemRequest $request, StockService $stock): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $taxId = $this->taxId($tenantId, $request);
        if (($error = $this->barcodeTaken($tenantId, $request, null)) !== null) {
            return back()->withErrors(['barcode' => $error])->withInput();
        }

        DB::connection('tenant')->transaction(function () use ($request, $tenantId, $taxId, $stock): void {
            $shelfPrice = Money::toMinor($request->validated('price'));
            $tracked = $request->boolean('track_stock');
            $finItem = FinItem::query()->create([
                'tenant_id' => $tenantId,
                'name' => $request->validated('name'),
                'sku' => $request->validated('sku'),
                'unit_price' => $this->catalog->netPriceFor($tenantId, $shelfPrice, $taxId),
                'tax_id' => $taxId,
                'track_stock' => $tracked,
                'is_active' => true,
            ]);
            $posItem = $this->catalog->addItem($tenantId, $finItem, ['shelf_price' => $shelfPrice, ...$this->posFields($tenantId, $request)]);
            $this->syncBarcode($tenantId, $posItem, $request);

            if ($tracked && (float) $request->validated('opening_quantity') > 0) {
                $stock->record($finItem, 'opening', (float) $request->validated('opening_quantity'), today(), null, 'Opening stock', $this->actorId($request));
            }
        });

        return redirect()->route('point-of-sale.items.index')->with('success', 'Item added.');
    }

    public function edit(Request $request, string $item): View
    {
        $tenantId = $this->allow($request, 'pos.items.manage');

        return view('point-of-sale::items.form', $this->formData($tenantId, $this->find($tenantId, $item)));
    }

    public function update(SaveItemRequest $request, string $item): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $posItem = $this->find($tenantId, $item);
        $taxId = $this->taxId($tenantId, $request);
        if (($error = $this->barcodeTaken($tenantId, $request, $posItem)) !== null) {
            return back()->withErrors(['barcode' => $error])->withInput();
        }

        DB::connection('tenant')->transaction(function () use ($request, $tenantId, $taxId, $posItem): void {
            $shelfPrice = Money::toMinor($request->validated('price'));
            $posItem->finItem->update([
                'name' => $request->validated('name'),
                'sku' => $request->validated('sku'),
                'unit_price' => $this->catalog->netPriceFor($tenantId, $shelfPrice, $taxId),
                'tax_id' => $taxId,
                'track_stock' => $posItem->finItem->track_stock || $request->boolean('track_stock'),
            ]);
            $posItem->update(['shelf_price' => $shelfPrice, ...$this->posFields($tenantId, $request)]);
            $this->syncBarcode($tenantId, $posItem, $request);
        });

        return redirect()->route('point-of-sale.items.index')->with('success', 'Item saved.');
    }

    private function find(string $tenantId, string $uuid): PosItem
    {
        return PosItem::query()->where('tenant_id', $tenantId)->where('uuid', $uuid)->with(['finItem', 'barcodes'])->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function formData(string $tenantId, ?PosItem $item): array
    {
        return [
            'item' => $item,
            'settings' => $this->settings->for($tenantId),
            'categories' => PosCategory::query()->where('tenant_id', $tenantId)->orderBy('position')->orderBy('name')->get(),
            'taxes' => FinTax::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(),
        ];
    }

    /** @return array<string, mixed> */
    private function posFields(string $tenantId, SaveItemRequest $request): array
    {
        $categoryId = $request->validated('category_id');
        $fields = [
            'category_id' => $categoryId !== null && PosCategory::query()->where('tenant_id', $tenantId)->whereKey($categoryId)->exists() ? (int) $categoryId : null,
            'is_visible' => $request->has('is_visible') ? $request->boolean('is_visible') : true,
        ];
        foreach (['quick_keys' => 'quick_key_position', 'weighed_items' => 'sold_by_weight', 'prescriptions' => 'prescription_only'] as $feature => $field) {
            if ($this->settings->enabled($tenantId, $feature)) {
                $fields[$field] = $field === 'quick_key_position' ? $request->validated($field) : $request->boolean($field);
            }
        }

        return $fields;
    }

    private function taxId(string $tenantId, SaveItemRequest $request): ?int
    {
        $taxId = $request->validated('tax_id');

        return $taxId !== null && FinTax::query()->where('tenant_id', $tenantId)->whereKey($taxId)->exists() ? (int) $taxId : null;
    }

    private function barcodeTaken(string $tenantId, SaveItemRequest $request, ?PosItem $item): ?string
    {
        $code = mb_trim((string) $request->validated('barcode'));
        if ($code === '' || ! $this->settings->enabled($tenantId, 'barcodes')) {
            return null;
        }
        $owner = PosBarcode::query()->where('tenant_id', $tenantId)->where('code', $code)->with('item.finItem')->first();

        return $owner !== null && $owner->pos_item_id !== $item?->id ? 'This barcode is already on '.($owner->item?->finItem?->name ?? 'another item').'.' : null;
    }

    /** The form edits the item's first barcode; other barcodes on the item are left alone. Hidden while barcodes are off. */
    private function syncBarcode(string $tenantId, PosItem $item, SaveItemRequest $request): void
    {
        if (! $this->settings->enabled($tenantId, 'barcodes') || ! $request->has('barcode')) {
            return;
        }
        $code = mb_trim((string) $request->validated('barcode'));
        $first = $item->barcodes()->orderBy('id')->first();

        if ($code === '') {
            $first?->delete();
        } elseif ($first === null) {
            $item->barcodes()->create(['tenant_id' => $tenantId, 'code' => $code]);
        } elseif ($first->code !== $code) {
            $first->update(['code' => $code]);
        }
    }
}
