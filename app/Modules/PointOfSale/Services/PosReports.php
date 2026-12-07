<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Finance\Services\StockService;
use App\Modules\PointOfSale\Models\PosCategory;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Models\PosSaleLine;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Till sales for a period, grouped one way. Completed sales count; refunds are negative and reduce them;
 * voided, failed and unpaid sales are left out. Days are the organisation's calendar days.
 */
final class PosReports
{
    public const GROUPS = ['day' => 'Day', 'item' => 'Item', 'category' => 'Category', 'cashier' => 'Cashier', 'register' => 'Till', 'payment_method' => 'Payment method'];

    public function __construct(private readonly StockService $stock) {}

    /** @return Collection<int, array{key: string, label: string, count: int, quantity: int, net: int, tax: int, total: int}> */
    public function sales(string $tenantId, CarbonInterface $from, CarbonInterface $to, string $groupBy): Collection
    {
        $timezone = $this->timezone($tenantId);
        $sales = PosSale::query()->where('tenant_id', $tenantId)->whereIn('status', ShiftService::COUNTED_STATUSES)
            ->whereBetween('completed_at', [
                CarbonImmutable::parse($from->format('Y-m-d'), $timezone)->startOfDay()->utc(),
                CarbonImmutable::parse($to->format('Y-m-d'), $timezone)->endOfDay()->utc(),
            ])
            ->get(['id', 'completed_at', 'register_id', 'cashier_id', 'total', 'tax_total', 'refund_of_sale_id']);

        $rows = match ($groupBy) {
            'item', 'category' => $this->byLine($sales, $groupBy),
            'payment_method' => $this->byPayment($sales),
            default => $this->bySale($sales, $groupBy, $timezone),
        };

        return $rows->sortBy($groupBy === 'day' ? 'key' : fn (array $row): int => -$row['total'])->values();
    }

    /** @return Collection<int, array{name: string, on_hand: int}> visible stocked items with nothing sold in the last `$days` days */
    public function slowSellers(string $tenantId, int $days = 30): Collection
    {
        $sold = PosSaleLine::query()->whereHas('sale', fn ($sale) => $sale->where('tenant_id', $tenantId)->whereIn('status', ShiftService::COUNTED_STATUSES)->where('completed_at', '>=', now()->subDays($days)))
            ->where('quantity_thousandths', '>', 0)->distinct()->pluck('pos_item_id');

        return PosItem::query()->where('tenant_id', $tenantId)->where('is_visible', true)->whereNotIn('id', $sold)
            ->whereHas('finItem', fn ($item) => $item->where('is_active', true)->where('track_stock', true))->with('finItem')->get()
            ->map(fn (PosItem $item): array => ['name' => (string) $item->finItem->name, 'on_hand' => $this->stock->onHand($item->finItem)])
            ->filter(fn (array $row): bool => $row['on_hand'] > 0)
            ->sortBy('name')->values();
    }

    public function timezone(string $tenantId): string
    {
        $timezone = (array) Tenant::query()->whereKey($tenantId)->value('meta');

        return is_string($timezone['timezone'] ?? null) && in_array($timezone['timezone'], timezone_identifiers_list(), true) ? $timezone['timezone'] : (string) config('app.timezone');
    }

    /** @param  Collection<int, PosSale>  $sales */
    private function bySale(Collection $sales, string $groupBy, string $timezone): Collection
    {
        $registers = PosRegister::query()->whereIn('id', $sales->pluck('register_id')->unique())->pluck('name', 'id');
        $cashiers = User::query()->whereIn('uuid', $sales->pluck('cashier_id')->unique())->get()->mapWithKeys(fn (User $user): array => [(string) $user->uuid => $user->name]);

        return $sales->groupBy(fn (PosSale $sale): string => match ($groupBy) {
            'cashier' => (string) $sale->cashier_id,
            'register' => (string) $sale->register_id,
            default => $sale->completed_at->copy()->setTimezone($timezone)->format('Y-m-d'),
        })->map(fn (Collection $group, string $key): array => [
            'key' => $key,
            'label' => match ($groupBy) {
                'cashier' => (string) ($cashiers[$key] ?? 'Unknown'),
                'register' => (string) ($registers[(int) $key] ?? 'Unknown'),
                default => $key,
            },
            'count' => $group->whereNull('refund_of_sale_id')->count() - $group->whereNotNull('refund_of_sale_id')->count(),
            'quantity' => 0,
            'net' => (int) $group->sum('total') - (int) $group->sum('tax_total'),
            'tax' => (int) $group->sum('tax_total'),
            'total' => (int) $group->sum('total'),
        ])->values();
    }

    /** @param  Collection<int, PosSale>  $sales */
    private function byLine(Collection $sales, string $groupBy): Collection
    {
        $lines = PosSaleLine::query()->whereIn('sale_id', $sales->pluck('id'))->get();
        $categories = $groupBy === 'category' ? PosItem::query()->whereIn('id', $lines->pluck('pos_item_id')->filter()->unique())->pluck('category_id', 'id') : collect();
        $categoryNames = PosCategory::query()->whereIn('id', $categories->filter()->unique())->pluck('name', 'id');

        return $lines->groupBy(fn (PosSaleLine $line): string => $groupBy === 'item' ? (string) ($line->pos_item_id ?? $line->description) : (string) ($categories[$line->pos_item_id] ?? 'none'))
            ->map(fn (Collection $group, string $key): array => [
                'key' => $key,
                'label' => $groupBy === 'item' ? (string) $group->first()->description : (string) ($categoryNames[(int) $key] ?? 'Uncategorised'),
                'count' => $group->pluck('sale_id')->unique()->count(),
                'quantity' => (int) $group->sum('quantity_thousandths'),
                'net' => (int) $group->sum('net_amount'),
                'tax' => (int) $group->sum('tax_amount'),
                'total' => (int) $group->sum('line_total'),
            ])->values();
    }

    /** @param  Collection<int, PosSale>  $sales */
    private function byPayment(Collection $sales): Collection
    {
        return PosPayment::query()->whereIn('sale_id', $sales->pluck('id'))->where('status', PosPayment::PAID)
            ->selectRaw('method, count(*) as payments, sum(amount) as total')->groupBy('method')->get()
            ->map(fn (PosPayment $row): array => [
                'key' => (string) $row->method,
                'label' => PosPayment::METHODS[$row->method] ?? (string) $row->method,
                'count' => (int) $row->getAttribute('payments'),
                'quantity' => 0,
                'net' => 0,
                'tax' => 0,
                'total' => (int) $row->getAttribute('total'),
            ])->values();
    }
}
