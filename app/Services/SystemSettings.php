<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SystemSettings
{
    public const FULFILLMENT_METHODS = [
        'delivery' => '自有车队配送',
        'express' => '快递 / 物流发货',
        'pickup' => '客户到仓自提',
    ];

    public const THEMES = [
        'emerald' => ['label' => '翡翠绿', 'desc' => '清爽生鲜与通用商贸默认色', 'swatch' => '#0b7a3c'],
        'ocean' => ['label' => '商务深蓝', 'desc' => '政企集采与工业批发风格', 'swatch' => '#1d4ed8'],
        'slate' => ['label' => '极简炭黑', 'desc' => '现代克制 SaaS 极简风格', 'swatch' => '#1e293b'],
        'amber' => ['label' => '暖棕大地', 'desc' => '农产食品与餐饮供应链风格', 'swatch' => '#b45309'],
    ];

    public const PRESETS = [
        'general' => [
            'label' => '通用商贸批发',
            'catalog_title' => '企业物资在线订货平台',
            'catalog_subtitle' => '全品类批发 · 专属客户价 · 灵活配送 · 对公月结',
            'catalog_tags' => ['标准品控', '专属折扣', '多仓配送', '月度对账'],
            'categories' => ['主营商品', '标准配件', '包装辅料', '办公耗材', '工具设备', '其他商品'],
            'expense_categories' => ['物流运输与快递费', '仓库房租与水电', '仓储分拣人工', '包装耗材', '平台与办公杂费', '其他经营费用'],
            'cutoff_enabled' => false,
            'show_buyer_prices' => true,
            'default_fulfillment' => 'delivery',
            'default_tax_rate_bp' => 1300,
            'require_stock_for_delivery' => false,
        ],
        'food' => [
            'label' => '生鲜粮油与团餐配送',
            'catalog_title' => '粮油副食集中配送',
            'catalog_subtitle' => '米面粮油 · 蔬菜调料 · 按日配送 · 门店结算',
            'catalog_tags' => ['米面粮油', '蔬菜调料', '定时配送', '月度对账'],
            'categories' => ['大米', '面粉', '食用油', '调味品', '干货', '杂粮', '蔬菜', '蛋类'],
            'expense_categories' => ['车辆油费与运输', '冷库房租与水电', '分拣配送人工', '包装耗材', '市场摊位与杂费', '其他经营费用'],
            'cutoff_enabled' => true,
            'show_buyer_prices' => false,
            'default_fulfillment' => 'delivery',
            'default_tax_rate_bp' => 900,
            'require_stock_for_delivery' => false,
        ],
        'hardware' => [
            'label' => '五金建材与工业品',
            'catalog_title' => '五金建材一站式供应平台',
            'catalog_subtitle' => '紧固五金 · 管材线缆 · 电动工具 · 工程配送',
            'catalog_tags' => ['国标正品', '型号齐全', '物流直发', '专票月结'],
            'categories' => ['紧固件', '管材阀门', '电工线缆', '手动与电动工具', '涂料辅材', '劳保安防'],
            'expense_categories' => ['货运专线与油费', '仓库房租与水电', '装卸配货人工', '打托包装耗材', '市场档口与杂费', '其他经营费用'],
            'cutoff_enabled' => false,
            'show_buyer_prices' => true,
            'default_fulfillment' => 'express',
            'default_tax_rate_bp' => 1300,
            'require_stock_for_delivery' => false,
        ],
        'office' => [
            'label' => '办公耗材与劳保用品',
            'catalog_title' => '政企办公与劳保集采平台',
            'catalog_subtitle' => '办公文具 · 打印耗材 · 劳保防护 · 清洁日化',
            'catalog_tags' => ['政企集采', '条码管理', '送货上门', '统一开票'],
            'categories' => ['办公用纸', '文具本册', '打印耗材', '劳保防护', '清洁消杀', '茶水福利'],
            'expense_categories' => ['快递与同城配送费', '仓储房租与水电', '拣货打包人工', '纸箱胶带耗材', '办公与售后杂费', '其他经营费用'],
            'cutoff_enabled' => false,
            'show_buyer_prices' => true,
            'default_fulfillment' => 'express',
            'default_tax_rate_bp' => 1300,
            'require_stock_for_delivery' => false,
        ],
        'daily' => [
            'label' => '日用百货与快消分销',
            'catalog_title' => '日用百货渠道订货中心',
            'catalog_subtitle' => '家居清洁 · 纸品湿巾 · 个护日化 · 休闲饮品',
            'catalog_tags' => ['渠道直供', '等级折扣', '整箱批发', '账期月结'],
            'categories' => ['纸品湿巾', '衣物清洁', '个人护理', '家居百货', '饮品冲调', '一次性用品'],
            'expense_categories' => ['城配车辆与物流费', '仓库房租与水电', '仓储配送人工', '周转箱与包材', '陈列促销与杂费', '其他经营费用'],
            'cutoff_enabled' => false,
            'show_buyer_prices' => true,
            'default_fulfillment' => 'delivery',
            'default_tax_rate_bp' => 1300,
            'require_stock_for_delivery' => false,
        ],
    ];

    private static ?array $cache = null;

    public static function flush(): void
    {
        self::$cache = null;
    }

    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $defaults = self::defaultsFor('general');
        if (!Schema::hasTable('settings')) {
            return self::$cache = $defaults;
        }

        $stored = DB::table('settings')->pluck('value', 'key')->all();
        if (!$stored) {
            return self::$cache = $defaults;
        }

        $presetKey = isset($stored['industry_preset'], self::PRESETS[$stored['industry_preset']])
            ? $stored['industry_preset']
            : 'general';
        $base = self::defaultsFor($presetKey);

        $themeKey = isset($stored['theme_color'], self::THEMES[$stored['theme_color']])
            ? $stored['theme_color']
            : 'emerald';

        $merged = [
            'industry_preset' => $presetKey,
            'theme_color' => $themeKey,
            'company_name' => self::str($stored, 'company_name', (string) config('app.name')),
            'company_logo' => self::str($stored, 'company_logo', ''),
            'welcome_title' => self::str($stored, 'welcome_title', '您好，管理员'),
            'welcome_subtitle' => isset($stored['welcome_subtitle']) ? trim((string) $stored['welcome_subtitle']) : '',
            'login_tip' => self::str($stored, 'login_tip', '请使用采购单位或管理员账号登录。'),
            'login_points' => self::list($stored, 'login_points', self::defaultLoginPoints()),
            'catalog_title' => self::str($stored, 'catalog_title', $base['catalog_title']),
            'catalog_subtitle' => self::str($stored, 'catalog_subtitle', $base['catalog_subtitle']),
            'catalog_tags' => self::list($stored, 'catalog_tags', $base['catalog_tags']),
            'categories' => self::list($stored, 'categories', $base['categories']),
            'expense_categories' => self::list($stored, 'expense_categories', $base['expense_categories']),
            'cutoff_enabled' => isset($stored['cutoff_enabled']) ? $stored['cutoff_enabled'] === '1' : $base['cutoff_enabled'],
            'order_cutoff' => (isset($stored['order_cutoff']) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', trim((string) $stored['order_cutoff'])))
                ? trim((string) $stored['order_cutoff'])
                : $base['order_cutoff'],
            'batch_lookback_days' => isset($stored['batch_lookback_days'])
                ? max(30, min(1095, (int) $stored['batch_lookback_days']))
                : $base['batch_lookback_days'],
            'show_buyer_prices' => isset($stored['show_buyer_prices']) ? $stored['show_buyer_prices'] === '1' : $base['show_buyer_prices'],
            'default_fulfillment' => isset($stored['default_fulfillment'], self::FULFILLMENT_METHODS[$stored['default_fulfillment']])
                ? $stored['default_fulfillment']
                : $base['default_fulfillment'],
            'default_tax_rate_bp' => isset($stored['default_tax_rate_bp'])
                ? max(0, min(10000, (int) $stored['default_tax_rate_bp']))
                : $base['default_tax_rate_bp'],
            'require_stock_for_delivery' => isset($stored['require_stock_for_delivery'])
                ? $stored['require_stock_for_delivery'] === '1'
                : $base['require_stock_for_delivery'],
            'webhook_enabled' => isset($stored['webhook_enabled']) ? $stored['webhook_enabled'] === '1' : false,
            'webhook_url' => self::str($stored, 'webhook_url', ''),
        ];

        return self::$cache = $merged;
    }

    public static function get(string $key): mixed
    {
        return self::all()[$key] ?? null;
    }

    public static function logoUrl(?string $path = null): ?string
    {
        $logo = $path !== null ? trim($path) : (string) self::get('company_logo');
        if ($logo === '' || !str_starts_with($logo, 'brand-assets/')) {
            return null;
        }
        return '/brand-assets/'.basename($logo);
    }

    public static function defaultLoginPoints(): array
    {
        return [
            '专属客户价 · 一站式在线订货',
            '多仓协同 · 库存批次可追溯',
            '灵活配送 · 进度实时跟踪',
            '对公结算 · 月度统一对账',
        ];
    }

    public static function defaultsFor(string $presetKey): array
    {
        $preset = self::PRESETS[$presetKey] ?? self::PRESETS['general'];
        return [
            'industry_preset' => isset(self::PRESETS[$presetKey]) ? $presetKey : 'general',
            'theme_color' => 'emerald',
            'company_name' => (string) config('app.name'),
            'company_logo' => '',
            'welcome_title' => '您好，管理员',
            'welcome_subtitle' => '',
            'login_tip' => '请使用采购单位或管理员账号登录。',
            'login_points' => self::defaultLoginPoints(),
            'catalog_title' => $preset['catalog_title'],
            'catalog_subtitle' => $preset['catalog_subtitle'],
            'catalog_tags' => $preset['catalog_tags'],
            'categories' => $preset['categories'],
            'expense_categories' => $preset['expense_categories'],
            'cutoff_enabled' => $preset['cutoff_enabled'],
            'order_cutoff' => (string) (config('procurement.cutoff') ?: '21:00'),
            'batch_lookback_days' => 365,
            'show_buyer_prices' => $preset['show_buyer_prices'],
            'default_fulfillment' => $preset['default_fulfillment'],
            'default_tax_rate_bp' => $preset['default_tax_rate_bp'],
            'require_stock_for_delivery' => (bool) ($preset['require_stock_for_delivery'] ?? false),
            'webhook_enabled' => false,
            'webhook_url' => '',
        ];
    }

    public static function save(array $values): void
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $encoded = json_encode(array_values($value), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } elseif (is_bool($value)) {
                $encoded = $value ? '1' : '0';
            } else {
                $encoded = (string) $value;
            }
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $encoded]);
        }
        self::flush();
    }

    public static function applyPreset(string $presetKey): array
    {
        $defaults = self::defaultsFor($presetKey);
        unset(
            $defaults['theme_color'],
            $defaults['order_cutoff'],
            $defaults['batch_lookback_days'],
            $defaults['webhook_enabled'],
            $defaults['webhook_url'],
            $defaults['company_name'],
            $defaults['company_logo'],
            $defaults['welcome_title'],
            $defaults['welcome_subtitle'],
            $defaults['login_tip'],
            $defaults['login_points']
        );
        self::save($defaults);
        return self::all();
    }

    public static function parseLineOrCommaList(string $raw, int $maxItems = 30, int $maxItemLen = 40): array
    {
        $parts = preg_split('/[\r\n,，、]+/u', $raw) ?: [];
        $items = [];
        foreach ($parts as $part) {
            $clean = trim($part);
            if ($clean === '' || in_array($clean, $items, true)) {
                continue;
            }
            $items[] = mb_substr($clean, 0, $maxItemLen);
            if (count($items) >= $maxItems) {
                break;
            }
        }
        return $items;
    }

    private static function str(array $stored, string $key, string $fallback): string
    {
        if (!isset($stored[$key])) {
            return $fallback;
        }
        $trimmed = trim($stored[$key]);
        return $trimmed !== '' ? $trimmed : $fallback;
    }

    private static function list(array $stored, string $key, array $fallback): array
    {
        if (!isset($stored[$key])) {
            return $fallback;
        }
        $decoded = json_decode($stored[$key], true);
        if (!is_array($decoded)) {
            return $fallback;
        }
        $clean = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $decoded), fn ($v) => $v !== ''));
        return $clean ?: $fallback;
    }
}
