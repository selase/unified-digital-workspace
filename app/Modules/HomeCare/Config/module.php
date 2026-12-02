<?php

declare(strict_types=1);

return [
    'name' => 'Home Care',
    'slug' => 'home-care',
    'version' => '1.0.0',
    'description' => 'Clients served at home: address and access details, contacts, assessments and care plans. Built on Beneficiaries and HR.',
    'namespace' => 'App\\Modules\\HomeCare',
    'provider' => 'App\\Modules\\HomeCare\\Providers\\HomeCareServiceProvider',
    'tier' => 'premium',
    'is_billable' => true,
    'depends_on' => ['core', 'beneficiaries', 'hrms-core'],
    'conflicts_with' => [],
    'features' => [
        'home-care.manage' => [
            'type' => 'boolean',
            'name' => 'Home Care',
            'description' => 'Client care profiles, assessments and care plans.',
        ],
    ],
    'permissions' => [
        'homecare.view',
        'homecare.manage',
        'homecare.clinical',
        'homecare.sensitive',
        'homecare.schedule.view',
        'homecare.schedule.manage',
        'homecare.visits.own',
        'homecare.visits.review',
        'homecare.billing',
    ],
    'routes' => [
        'web' => true,
        'api' => false,
    ],
    'author' => 'UDW Team',
    'homepage' => null,
    'support' => null,
];
