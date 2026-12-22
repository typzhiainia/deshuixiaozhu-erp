<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * 顶部栏与侧边栏共用的上下文：单位名称、截单时间、待办数量。
 * 采购端和管理端共用同一套骨架，保证两端的视觉与提示一致。
 */
class Workspace
{
    public static function context($user): array
    {
        $settings = SystemSettings::all();
        $brand = [
            'name' => $settings['company_name'],
            'logo' => SystemSettings::logoUrl($settings['company_logo']),
            'loginTip' => $settings['login_tip'],
            'loginPoints' => $settings['login_points'],
            'theme' => $settings['theme_color'] ?? 'emerald',
        ];

        $cutoffTime = (string) ($settings['order_cutoff'] ?: config('procurement.cutoff'));
        if (!$user) {
            return [
                'unit' => null,
                'cutoff' => $cutoffTime,
                'cutoffEnabled' => Schedule::isCutoffEnabled(),
                'pending' => 0,
                'pendingLabel' => '',
                'brand' => $brand,
            ];
        }

        $admin = $user->role === 'admin';
        $unit = null;
        if (!$admin && $user->unit_id) {
            $unit = DB::table('units')->where('id', $user->unit_id)->value('name');
        }

        if ($user->canFulfill()) {
            $pending = OrderRecords::visibleTo($user)->where('status', 'submitted')->count();
            $label = '待完成配送';
        } elseif ($user->role === 'buyer') {
            $pending = DB::table('orders')
                ->where('unit_id', $user->unit_id)
                ->where('status', 'submitted')
                ->count();
            $label = '进行中的订单';
        } else {
            $pending = 0;
            $label = '';
        }

        return [
            'unit' => $unit,
            'cutoff' => $cutoffTime,
            'cutoffEnabled' => Schedule::isCutoffEnabled(),
            'pending' => $pending,
            'pendingLabel' => $label,
            'brand' => $brand,
        ];
    }
}
