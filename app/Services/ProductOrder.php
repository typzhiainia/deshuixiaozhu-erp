<?php
namespace App\Services;

use Illuminate\Database\Query\Builder;

/**
 * 粮油店商品展示顺序：主粮 → 油 → 调料 → 干货 → 蔬菜 → 蛋类
 */
class ProductOrder
{
    public const CATEGORIES = ['大米', '面粉', '食用油', '调味品', '干货', '杂粮', '蔬菜', '蛋类'];

    public static function apply(Builder $query): Builder
    {
        $cases = [];
        foreach (self::CATEGORIES as $index => $category) {
            $cases[] = "WHEN '".$category."' THEN ".($index + 1);
        }
        return $query
            ->orderByRaw('CASE category '.implode(' ', $cases).' ELSE 99 END')
            ->orderBy('name');
    }
}
