<?php
namespace App\Services;

use Illuminate\Database\Query\Builder;

/**
 * 动态按当前行业/自定义商品分类顺序排列商品
 */
class ProductOrder
{
    public const CATEGORIES = ['主营商品', '标准配件', '包装辅料', '办公耗材', '工具设备', '其他商品'];

    public static function categories(): array
    {
        return SystemSettings::get('categories') ?: self::CATEGORIES;
    }

    public static function apply(Builder $query): Builder
    {
        $categories = self::categories();
        if (!$categories) {
            return $query->orderBy('name');
        }
        $cases = [];
        $bindings = [];
        foreach (array_values($categories) as $index => $category) {
            $cases[] = 'WHEN ? THEN '.($index + 1);
            $bindings[] = $category;
        }
        return $query
            ->orderByRaw('CASE category '.implode(' ', $cases).' ELSE 99 END', $bindings)
            ->orderBy('name');
    }
}
