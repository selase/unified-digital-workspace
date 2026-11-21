<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Support;

/** Payroll money is whole minor units (pesewas, cents). Rounding is half up, so results do not depend on float quirks. */
final class Money
{
    public static function fromDecimal(float|int|string $amount): int
    {
        return (int) round(((float) $amount) * 100, 0, PHP_ROUND_HALF_UP);
    }

    /** Takes basis points (550 = 5.5%) of an amount. */
    public static function percent(int $amount, int $basisPoints): int
    {
        return intdiv($amount * $basisPoints + 5000, 10000);
    }

    public static function format(int $minor, string $currency): string
    {
        return $currency.' '.number_format($minor / 100, 2);
    }
}
