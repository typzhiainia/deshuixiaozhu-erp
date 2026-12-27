<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Pricing
{
    /**
     * Resolve effective unit price in cents:
     * 1. Explicit unit contract price effective on or before $day
     * 2. Product base price * unit discount rate (discount_bp / 10000), half-up rounded
     * 3. Null (unpriced)
     */
    public static function resolve(?int $basePriceCents, ?int $contractPriceCents, int $discountBp = 10000): ?int
    {
        if ($contractPriceCents !== null) {
            return $contractPriceCents;
        }
        if ($basePriceCents === null) {
            return null;
        }
        $bp = $discountBp > 0 ? $discountBp : 10000;
        if ($bp === 10000) {
            return $basePriceCents;
        }
        return intdiv($basePriceCents * $bp + 5000, 10000);
    }

    /**
     * Load latest contract prices per product for a unit on or before $day.
     *
     * @param  list<int>|null  $productIds
     */
    public static function contractsForUnit(int $unitId, string $day, ?array $productIds = null): Collection
    {
        return DB::table('contract_prices')
            ->where('unit_id', $unitId)
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->where('effective_on', '<=', $day)
            ->orderByDesc('effective_on')
            ->get()
            ->unique('product_id')
            ->keyBy('product_id');
    }

    public static function formatDiscount(int $discountBp): string
    {
        if ($discountBp <= 0 || $discountBp === 10000) {
            return '标准价 (100%)';
        }
        $pct = rtrim(rtrim(sprintf('%d.%02d', intdiv($discountBp, 100), $discountBp % 100), '0'), '.');
        return $pct.'%';
    }

    public static function formatTaxRate(int $taxRateBp): string
    {
        if ($taxRateBp <= 0) {
            return '0%';
        }
        return rtrim(rtrim(sprintf('%d.%02d', intdiv($taxRateBp, 100), $taxRateBp % 100), '0'), '.').'%';
    }
}
