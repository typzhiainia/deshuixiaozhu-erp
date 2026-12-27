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

        $cutoff14 = today()->subDays(14)->toDateString();
        $lastOrderByUnit = \Illuminate\Support\Facades\DB::table('orders')
            ->where('status', '!=', 'cancelled')
            ->groupBy('unit_id')
            ->selectRaw('unit_id, MAX(delivery_date) as last_date')
            ->pluck('last_date', 'unit_id');
        $sleepingCustomers = \Illuminate\Support\Facades\DB::table('units')
            ->orderBy('name')
            ->get(['id', 'name', 'contact', 'phone'])
            ->map(function ($u) use ($lastOrderByUnit) {
                $u->last_date = $lastOrderByUnit[$u->id] ?? null;
                $u->idle_days = $u->last_date
                    ? max(0, (int) \Illuminate\Support\Carbon::parse($u->last_date)->diffInDays(today(), false))
                    : null;
                return $u;
            })
            ->filter(fn ($u) => $u->last_date === null || $u->last_date < $cutoff14)
            ->values();

        $latestStockIds = \Illuminate\Support\Facades\DB::table('stock_movements')->selectRaw('MAX(id)')->groupBy('product_id');
        $latestStocks = \Illuminate\Support\Facades\DB::table('stock_movements')->whereIn('id', $latestStockIds)->get()->keyBy('product_id');
        $recentSalesPids = \Illuminate\Support\Facades\DB::table('stock_movements')
            ->where('kind', 'sale')
            ->where('created_at', '>=', now()->subDays(30))
            ->distinct()
            ->pluck('product_id')
            ->flip();
        $slowStock = \Illuminate\Support\Facades\DB::table('products')
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'spec', 'measure'])
            ->filter(function ($p) use ($latestStocks, $recentSalesPids) {
                $row = $latestStocks->get($p->id);
                return $row && (int) $row->balance > 0 && !$recentSalesPids->has($p->id);
            })
            ->map(function ($p) use ($latestStocks) {
                $row = $latestStocks->get($p->id);
                $p->balance = (int) $row->balance;
                $p->balance_cents = (int) $row->balance_cents;
                return $p;
            })
            ->values();

        $priceSpikes = [];
        $purchaseRows = \Illuminate\Support\Facades\DB::table('stock_movements as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('m.kind', 'purchase')
            ->whereNotNull('m.unit_cost_cents')
            ->where('m.unit_cost_cents', '>', 0)
            ->where('m.created_at', '>=', now()->subDays(90))
            ->orderByDesc('m.id')
            ->select('m.product_id', 'm.quantity', 'm.value_cents', 'm.unit_cost_cents', 'm.created_at', 'p.name', 'p.measure')
            ->get()
            ->groupBy('product_id');
        foreach ($purchaseRows as $pid => $rows) {
            if ($rows->count() < 2) continue;
            $latest = (int) $rows->first()->unit_cost_cents;
            $prior = $rows->slice(1);
            $priorQty = (int) $prior->sum(fn ($r) => abs((int) $r->quantity));
            $priorVal = (int) $prior->sum(fn ($r) => abs((int) $r->value_cents));
            $priorAvg = $priorQty > 0
                ? (int) round($priorVal * 100 / $priorQty)
                : (int) round($prior->avg('unit_cost_cents'));
            if ($priorAvg > 0 && $latest > $priorAvg * 1.2) {
                $priceSpikes[] = [
                    'name' => $rows->first()->name,
                    'measure' => $rows->first()->measure,
                    'latest_cents' => $latest,
                    'avg_cents' => $priorAvg,
                    'pct' => (int) round(($latest - $priorAvg) * 100 / $priorAvg),
                    'date' => substr((string) $rows->first()->created_at, 0, 10),
                ];
            }
        }

        return view('portal', $report + compact('sleepingCustomers', 'slowStock', 'priceSpikes') + ['period' => $period, 'page' => 'management']);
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
