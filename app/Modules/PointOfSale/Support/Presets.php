<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Support;

use InvalidArgumentException;

/**
 * Business-type presets. A preset is only a starting set of feature switches;
 * the owner can switch any single feature on or off afterwards.
 */
final class Presets
{
    /** @var list<string> */
    public const TYPES = ['shop', 'supermarket', 'pharmacy', 'restaurant', 'service_counter'];

    /** @var array<string, string> */
    public const LABELS = [
        'shop' => 'Shop',
        'supermarket' => 'Supermarket',
        'pharmacy' => 'Pharmacy',
        'restaurant' => 'Restaurant or bar',
        'service_counter' => 'Service counter',
    ];

    /** @var list<string> */
    public const FEATURES = [
        'barcodes', 'weighed_items', 'quick_keys', 'batches_expiry', 'prescriptions', 'tables_kitchen',
        'modifiers', 'tips', 'services', 'customer_required', 'allow_negative_stock',
    ];

    /** @var array<string, string> */
    public const FEATURE_LABELS = [
        'barcodes' => 'Barcodes: scan field, barcodes on items and label printing',
        'weighed_items' => 'Items sold by weight',
        'quick_keys' => 'Quick keys: buttons for the most sold items',
        'batches_expiry' => 'Batches and expiry dates',
        'prescriptions' => 'Prescription-only items need a prescription record',
        'tables_kitchen' => 'Tables, tabs and kitchen tickets',
        'modifiers' => 'Item options with prices (size, extras)',
        'tips' => 'Tips and service charge',
        'services' => 'Service items with no stock, staff member on the line',
        'customer_required' => 'Every sale needs a named customer',
        'allow_negative_stock' => 'Sell even when stock shows none',
    ];

    /** @var array<string, list<string>> */
    private const ON = [
        'shop' => ['barcodes'],
        'supermarket' => ['barcodes', 'weighed_items', 'quick_keys', 'batches_expiry', 'allow_negative_stock'],
        'pharmacy' => ['barcodes', 'batches_expiry', 'prescriptions'],
        'restaurant' => ['quick_keys', 'tables_kitchen', 'modifiers', 'tips', 'allow_negative_stock'],
        'service_counter' => ['quick_keys', 'tips', 'services'],
    ];

    /** @return array<string, bool> every feature key, switched on where the preset says so */
    public static function defaults(string $type): array
    {
        $on = self::ON[$type] ?? throw new InvalidArgumentException("Unknown business type [{$type}].");

        return array_combine(self::FEATURES, array_map(fn (string $feature): bool => in_array($feature, $on, true), self::FEATURES));
    }
}
