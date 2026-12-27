<?php

namespace App\Services;

use Illuminate\Support\Collection;

class OrderTextParser
{
    public static function parse(string $text, Collection $products): array
    {
        $lines = preg_split('/[\r\n,，;；、]+/u', trim($text)) ?: [];
        $matched = [];
        $unmatched = [];

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }
            // Strip leading list markers like "1." / "- " / "• "
            $clean = trim((string) preg_replace('/^(?:\d+[\.、\)]|[-•*])\s*/u', '', $line));
            if ($clean === '') {
                continue;
            }

            // Match trailing quantity + optional unit: e.g. "土豆 10袋", "大白菜x5.5", "大白菜5箱", "SKU-01 3"
            // Require whitespace, explicit separator, or CJK-to-digit boundary so "A4纸" / "502胶水" are not split.
            if (!preg_match('/^(.+?)(?:\s+|\s*[xX×\*]\s*|(?<=[\x{4e00}-\x{9fff}]))(\d{1,6}(?:\.\d{1,2})?)\s*([a-zA-Z\x{4e00}-\x{9fff}]{0,8})$/u', $clean, $m)) {
                $unmatched[] = ['raw' => $line, 'reason' => '未识别到数量'];
                continue;
            }

            $keyword = trim($m[1]);
            $qty = (float) $m[2];
            if ($keyword === '' || $qty <= 0) {
                $unmatched[] = ['raw' => $line, 'reason' => '商品名或数量无效'];
                continue;
            }

            $product = self::findBestProduct($keyword, $products, $suggest);
            if (!$product) {
                $unmatched[] = ['raw' => $line, 'reason' => $suggest
                    ? "未精确匹配「{$keyword}」，疑似「{$suggest}」，请手动确认"
                    : "未匹配到商品「{$keyword}」"];
                continue;
            }

            $matched[] = [
                'raw' => $line,
                'product_id' => (int) $product->id,
                'name' => $product->name,
                'measure' => $product->measure,
                'quantity' => $qty,
            ];
        }

        return ['matched' => $matched, 'unmatched' => $unmatched];
    }

    private static function findBestProduct(string $keyword, Collection $products, ?string &$suggest = null): ?object
    {
        $suggest = null;
        $needle = mb_strtolower(trim($keyword));
        // 1. Exact SKU / barcode / name
        foreach ($products as $p) {
            $name = mb_strtolower((string) $p->name);
            $sku = mb_strtolower((string) ($p->sku ?? ''));
            $barcode = mb_strtolower((string) ($p->barcode ?? ''));
            if ($name === $needle || ($sku !== '' && $sku === $needle) || ($barcode !== '' && $barcode === $needle)) {
                return $p;
            }
        }
        // 2. Product name contains the keyword (prefer the closest length)
        $best = null;
        $bestScore = PHP_INT_MAX;
        foreach ($products as $p) {
            $name = mb_strtolower((string) $p->name);
            if (str_contains($name, $needle)) {
                $score = mb_strlen($name) - mb_strlen($needle);
                if ($score < $bestScore) {
                    $bestScore = $score;
                    $best = $p;
                }
            }
        }
        if ($best) {
            return $best;
        }
        // 3. Keyword merely contains a product name: only suggest, never auto-fill
        foreach ($products as $p) {
            $name = mb_strtolower((string) $p->name);
            if ($name !== '' && str_contains($needle, $name)) {
                $suggest = $p->name;
                break;
            }
        }
        return null;
    }
}
