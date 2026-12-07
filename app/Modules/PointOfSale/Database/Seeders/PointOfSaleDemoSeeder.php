<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Database\Seeders;

use App\Modules\Finance\Models\FinItem;
use App\Modules\Finance\Services\StockService;
use App\Modules\PointOfSale\Models\PosBarcode;
use App\Modules\PointOfSale\Models\PosCategory;
use App\Modules\PointOfSale\Models\PosItem;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Services\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * A small shop for training and demonstrations: the Shop preset, two tills, three categories and twelve items with
 * barcodes and opening stock. Never part of a normal seed run: set the tenant context and run it by name. It does
 * nothing if the organisation already has Point of Sale items.
 */
final class PointOfSaleDemoSeeder extends Seeder
{
    /** @var array<string, list<array{0: string, 1: int, 2: int}>> category => [name, shelf price in pesewas, opening stock] */
    private const ITEMS = [
        'Groceries' => [['Rice 5kg', 12_000, 40], ['Cooking oil 1L', 3_500, 30], ['Sugar 1kg', 1_800, 50], ['Tomato paste', 600, 80]],
        'Drinks' => [['Bottled water 1.5L', 500, 120], ['Malt drink', 900, 60], ['Orange juice 1L', 2_500, 24], ['Tea bags 50', 2_200, 20]],
        'Household' => [['Bar soap', 700, 90], ['Washing powder 1kg', 2_800, 30], ['Toilet roll 4 pack', 1_600, 40], ['Matches 10 pack', 300, 100]],
    ];

    public function run(): void
    {
        $tenant = app()->bound(TenantContext::class) ? app(TenantContext::class)->getTenant() : null;
        if (! $tenant || PosItem::query()->where('tenant_id', $tenant->id)->exists()) {
            return;
        }
        $tenantId = (string) $tenant->id;

        $settings = app(PosSettings::class);
        if (! $settings->exists($tenantId)) {
            $settings->applyPreset($tenantId, 'shop');
        }
        foreach ([['Front counter', 'FC'], ['Back counter', 'BC']] as [$name, $prefix]) {
            PosRegister::query()->firstOrCreate(['tenant_id' => $tenantId, 'name' => $name], ['receipt_prefix' => $prefix]);
        }

        $stock = app(StockService::class);
        $number = 0;
        $position = 0;
        foreach (self::ITEMS as $categoryName => $items) {
            $category = PosCategory::query()->firstOrCreate(['tenant_id' => $tenantId, 'name' => $categoryName], ['position' => $position++]);
            foreach ($items as [$name, $price, $opening]) {
                $number++;
                $finItem = FinItem::query()->create(['tenant_id' => $tenantId, 'name' => $name, 'unit_price' => $price, 'track_stock' => true, 'is_active' => true]);
                $stock->record($finItem, 'opening', $opening, CarbonImmutable::today());
                $item = PosItem::query()->create([
                    'tenant_id' => $tenantId, 'fin_item_id' => $finItem->id, 'shelf_price' => $price, 'category_id' => $category->id,
                    'is_visible' => true, 'quick_key_position' => $number <= 8 ? $number : null,
                ]);
                PosBarcode::query()->create(['tenant_id' => $tenantId, 'pos_item_id' => $item->id, 'code' => self::barcode($number)]);
            }
        }
    }

    /** A valid EAN-13 in the 600 1000 range, so scanning the demo labels works: 6001000000018 for the first item. */
    private static function barcode(int $number): string
    {
        $body = '600100000'.mb_str_pad((string) $number, 3, '0', STR_PAD_LEFT);
        $sum = 0;
        foreach (mb_str_split($body) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 1 : 3);
        }

        return $body.((10 - $sum % 10) % 10);
    }
}
