<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Modules\Finance\Models\FinItem;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\Finance\Services\TaxCalculator;
use App\Modules\PointOfSale\Models\PosItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** The items offered at the till. Each is a Finance item, so invoices and the till share one item and one stock figure. */
final class PosCatalog
{
    public function __construct(
        private readonly PosSettings $settings,
        private readonly FinanceSettings $financeSettings,
        private readonly TaxCalculator $taxes,
    ) {}

    /**
     * Offer a Finance item at the till. Without an explicit shelf price, the Finance price is used,
     * plus its tax when the organisation's shelf prices include tax.
     *
     * @param  array{shelf_price?: int, category_id?: int|null, is_visible?: bool, quick_key_position?: int|null, sold_by_weight?: bool, prescription_only?: bool}  $data
     */
    public function addItem(string $tenantId, FinItem $item, array $data): PosItem
    {
        $data['shelf_price'] ??= $this->shelfPriceFor($tenantId, $item);

        return PosItem::query()->updateOrCreate(['tenant_id' => $tenantId, 'fin_item_id' => $item->id], $data);
    }

    public function shelfPriceFor(string $tenantId, FinItem $item): int
    {
        $net = (int) $item->unit_price;
        if (! $this->settings->for($tenantId)->prices_include_tax) {
            return $net;
        }

        return $net + $this->taxes->resolve($tenantId, (bool) $this->financeSettings->for($tenantId)->tax_enabled, $item->tax_id, $net)['amount'];
    }

    /** The Finance (pre-tax) price for a tax-inclusive shelf price. */
    public function netPriceFor(string $tenantId, int $shelfPrice, ?int $taxId): int
    {
        if (! $this->settings->for($tenantId)->prices_include_tax) {
            return $shelfPrice;
        }
        $rate = $this->taxes->resolve($tenantId, (bool) $this->financeSettings->for($tenantId)->tax_enabled, $taxId, 10_000)['amount'];

        return (int) round($shelfPrice * 10_000 / (10_000 + $rate));
    }

    public function findByBarcode(string $tenantId, string $code): ?PosItem
    {
        return $this->sellable($tenantId)->whereHas('barcodes', fn (Builder $query) => $query->where('code', mb_trim($code)))->first();
    }

    /** @return Collection<int, PosItem> */
    public function search(string $tenantId, string $term, int $limit = 20): Collection
    {
        $term = mb_trim($term);
        $like = '%'.addcslashes($term, '%_\\').'%';

        return $this->sellable($tenantId)
            ->where(fn (Builder $query) => $query
                ->whereHas('finItem', fn (Builder $item) => $item->where('name', 'ilike', $like)->orWhere('sku', 'ilike', $term))
                ->orWhereHas('barcodes', fn (Builder $barcode) => $barcode->where('code', $term)))
            ->with('finItem')
            ->limit($limit)
            ->get()
            ->sortBy(fn (PosItem $item): string => mb_strtolower((string) $item->finItem?->name))
            ->values();
    }

    /** @return Builder<PosItem> */
    private function sellable(string $tenantId): Builder
    {
        return PosItem::query()
            ->where('tenant_id', $tenantId)
            ->where('is_visible', true)
            ->whereHas('finItem', fn (Builder $item) => $item->where('is_active', true));
    }
}
