<?php

declare(strict_types=1);

return [
    'name' => 'Point of Sale',
    'slug' => 'point-of-sale',
    'version' => '1.0.0',
    'description' => 'A browser till for shops, supermarkets, pharmacies, restaurants and service counters: shifts, cash and mobile money, receipts, returns and stock, posted to Finance.',
    'namespace' => 'App\\Modules\\PointOfSale',
    'provider' => 'App\\Modules\\PointOfSale\\Providers\\PointOfSaleServiceProvider',
    'tier' => 'premium',
    'is_billable' => true,
    'depends_on' => ['core', 'finance'],
    'conflicts_with' => [],
    'features' => [
        'point-of-sale.manage' => [
            'type' => 'boolean',
            'name' => 'Point of Sale',
            'description' => 'Sell over the counter with registers, shifts and receipts.',
        ],
    ],
    'permissions' => [
        'pos.view',
        'pos.sell',
        'pos.shift.own',
        'pos.approve',
        'pos.items.manage',
        'pos.manage',
        'pos.reports',
    ],
    'routes' => [
        'web' => true,
        'api' => false,
    ],
    'author' => 'UDW Team',
    'homepage' => null,
    'support' => null,
];
