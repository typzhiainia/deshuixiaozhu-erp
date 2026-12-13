<?php

namespace App\Services;

class Billing
{
    public static function line(?int $price, ?int $quantity): ?int
    {
        return $price === null || $quantity === null
            ? null
            : intdiv($price * $quantity + 50, 100);
    }

    public static function show(?int $cents): string
    {
        if ($cents === null) {
            return '待定价';
        }

        $absolute = abs($cents);
        return sprintf('%s¥%s.%02d', $cents < 0 ? '−' : '', number_format(intdiv($absolute, 100)), $absolute % 100);
    }
}
