<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Support;

/** What a pay input provider contributes for one employee in one run: earnings, and anything the payroll officer should see. */
final readonly class PayInput
{
    /**
     * @param  list<LineItem>  $items
     * @param  list<string>  $warnings
     */
    public function __construct(public array $items = [], public array $warnings = []) {}
}
