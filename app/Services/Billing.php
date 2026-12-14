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

    /**
     * Split tax-inclusive amount (cents) into [net_cents, tax_cents] given tax_rate_bp (e.g. 1300 for 13%).
     *
     * @return array{0:int,1:int}
     */
    public static function splitTax(int $grossCents, int $taxRateBp): array
    {
        if ($taxRateBp <= 0 || $grossCents === 0) {
            return [$grossCents, 0];
        }
        $divisor = 10000 + $taxRateBp;
        $sign = $grossCents < 0 ? -1 : 1;
        $absGross = abs($grossCents);
        $absNet = intdiv($absGross * 10000 + intdiv($divisor, 2), $divisor);
        $net = $sign * $absNet;
        return [$net, $grossCents - $net];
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
