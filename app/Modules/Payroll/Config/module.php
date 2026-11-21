<?php

declare(strict_types=1);

return [
    'name' => 'Payroll',
    'slug' => 'payroll',
    'version' => '1.0.0',
    'description' => 'Pay groups, pay items, payroll runs with a maker-checker lifecycle, payslips, and country rule packs.',
    'namespace' => 'App\\Modules\\Payroll',
    'provider' => 'App\\Modules\\Payroll\\Providers\\PayrollServiceProvider',
    'tier' => 'premium',
    'is_billable' => true,
    'depends_on' => ['core', 'hrms-core'],
    'conflicts_with' => [],
    'features' => [
        'payroll.manage' => [
            'type' => 'boolean',
            'name' => 'Payroll',
            'description' => 'Run payroll for the organisation and issue payslips.',
        ],
    ],
    'permissions' => [
        'payroll.view',
        'payroll.manage',
        'payroll.run',
        'payroll.approve',
        'payroll.payslips.own',
    ],
    'routes' => [
        'web' => true,
        'api' => false,
    ],
    'author' => 'UDW Team',
    'homepage' => null,
    'support' => null,
];
