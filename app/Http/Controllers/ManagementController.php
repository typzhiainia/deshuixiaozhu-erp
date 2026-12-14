<?php

namespace App\Http\Controllers;

use App\Services\BusinessAnalytics;
use App\Services\Workbook;
use Illuminate\Http\Request;

class ManagementController
{
    public function index(Request $request)
    {
        $data = $request->validate(['period' => 'nullable|date_format:Y-m']);
        $period = $data['period'] ?? now()->format('Y-m');
        $report = BusinessAnalytics::report($period);

        return view('portal', $report + ['period' => $period, 'page' => 'management']);
    }

    public function export(Request $request)
    {
        $data = $request->validate(['period' => 'nullable|date_format:Y-m']);
        $period = $data['period'] ?? now()->format('Y-m');
        $report = BusinessAnalytics::report($period);

        $trendRows = [['账期', '配比销售额（元，含税）', '其中税额（元）', '不含税收入（元）', '出库成本（元）', '销售毛利（元）', '库存净损耗（元）', '经营费用（元）', '经营净利（元）']];
        foreach ($report['trend'] as $m => $row) {
            $trendRows[] = [
                $m,
                $row['revenue_cents'] / 100,
                $row['tax_cents'] / 100,
                $row['net_revenue_cents'] / 100,
                $row['cost_cents'] / 100,
                $row['gross_profit_cents'] / 100,
                $row['shrinkage_cents'] / 100,
                $row['expense_cents'] / 100,
                $row['net_profit_cents'] / 100,
            ];
        }

        $customerRows = [['客户单位', '已配送单数', '已定价实送额（元）', '配比销售额（元，含税）', '其中税额（元）', '不含税收入（元）', '出库成本（元）', '销售毛利（元）', '毛利率', '缺成本或售价行数']];
        foreach ($report['customers'] as $c) {
            $customerRows[] = [
                $c['unit_name'],
                $c['order_count'],
                $c['billed_cents'] / 100,
                $c['revenue_cents'] / 100,
                $c['tax_cents'] / 100,
                $c['net_revenue_cents'] / 100,
                $c['cost_cents'] / 100,
                $c['profit_cents'] / 100,
                BusinessAnalytics::formatMargin($c['margin_bp']),
                $c['missing_lines'],
            ];
        }

        $productRows = [['商品名称', '规格', '计量单位', '实送销量', '配比销售额（元，含税）', '其中税额（元）', '不含税收入（元）', '出库成本（元）', '销售毛利（元）', '净损耗量', '净损耗额（元）', '扣损净毛利（元）', '净毛利率']];
        foreach ($report['products'] as $p) {
            $productRows[] = [
                $p['name'],
                $p['spec'],
                $p['measure'],
                $p['sold_qty'] / 100,
                $p['revenue_cents'] / 100,
                $p['tax_cents'] / 100,
                $p['net_revenue_cents'] / 100,
                $p['cost_cents'] / 100,
                $p['gross_profit_cents'] / 100,
                $p['shrinkage_qty'] / 100,
                $p['shrinkage_cents'] / 100,
                $p['net_profit_cents'] / 100,
                BusinessAnalytics::formatMargin($p['margin_bp']),
            ];
        }

        $alertRows = [['预警类型', '对象/订单号', '商品名称', '规格', '计量单位', '售价（元，不含税）', '成本/均价（元，不含税）', '倒挂差额/亏损（元）']];
        foreach ($report['invertedPrices'] as $a) {
            $alertRows[] = [
                '报价倒挂',
                $a['scope'],
                $a['product_name'],
                $a['spec'],
                $a['measure'],
                $a['sell_cents'] / 100,
                $a['avg_cost_cents'] / 100,
                $a['diff_cents'] / 100,
            ];
        }
        foreach ($report['lossLines'] as $l) {
            $alertRows[] = [
                '亏本实送明细',
                $l['number'].' · '.$l['unit_name'],
                $l['product_name'],
                '',
                $l['measure'],
                $l['net_revenue_cents'] / 100,
                $l['cost_cents'] / 100,
                $l['loss_cents'] / 100,
            ];
        }

        return response()->download(
            Workbook::make([
                '月度损益与趋势' => $trendRows,
                '客户利润排行' => $customerRows,
                '商品利润与损耗' => $productRows,
                '价格倒挂预警' => $alertRows,
            ]),
            '经营损益报表-'.$period.'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend();
    }
}
