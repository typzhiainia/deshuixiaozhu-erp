<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BusinessAnalytics
{
    public static function report(string $period): array
    {
        $month = Carbon::createFromFormat('!Y-m', $period);
        $trendStart = $month->copy()->subMonths(5);
        $monthEnd = $month->copy()->addMonth();

        $trend = [];
        for ($offset = 5; $offset >= 0; $offset--) {
            $key = $month->copy()->subMonths($offset)->format('Y-m');
            $trend[$key] = [
                'revenue_cents' => 0,
                'tax_cents' => 0,
                'net_revenue_cents' => 0,
                'cost_cents' => 0,
                'gross_profit_cents' => 0,
                'shrinkage_cents' => 0,
                'expense_cents' => 0,
                'net_profit_cents' => 0,
            ];
        }

        $summary = [
            'priced_revenue_cents' => 0,
            'revenue_cents' => 0,
            'tax_cents' => 0,
            'net_revenue_cents' => 0,
            'cost_cents' => 0,
            'gross_profit_cents' => 0,
            'shrinkage_cents' => 0,
            'expense_cents' => 0,
            'net_profit_cents' => 0,
            'margin_bp' => null,
            'missing_lines' => 0,
            'order_count' => 0,
        ];

        $customers = [];
        $products = [];
        $lossLines = [];
        $monthOrders = [];

        $sales = DB::table('orders as o')
            ->join('order_lines as l', 'l.order_id', '=', 'o.id')
            ->where('o.status', 'delivered')
            ->where('l.actual', '>', 0)
            ->where('o.delivery_date', '>=', $trendStart->toDateString())
            ->where('o.delivery_date', '<', $monthEnd->toDateString())
            ->select(
                'o.id as order_id', 'o.number', 'o.delivery_date', 'o.unit_id', 'o.unit_name',
                'l.product_id', 'l.name as product_name', 'l.spec', 'l.measure',
                'l.actual', 'l.price_cents', 'l.cost_cents', 'l.tax_rate_bp'
            )
            ->cursor();

        foreach ($sales as $line) {
            $linePeriod = substr($line->delivery_date, 0, 7);
            $rev = Billing::line($line->price_cents, $line->actual);
            $matched = $rev !== null && $line->cost_cents !== null;
            $cost = $matched ? (int) $line->cost_cents : 0;
            // 售价为含税口径，出库成本为不含税口径，先把收入还原为不含税再核算毛利。
            $tax = $rev === null ? 0 : Billing::splitTax($rev, (int) ($line->tax_rate_bp ?? 0))[1];
            $net = $rev === null ? null : $rev - $tax;

            if ($matched && isset($trend[$linePeriod])) {
                $trend[$linePeriod]['revenue_cents'] += $rev;
                $trend[$linePeriod]['tax_cents'] += $tax;
                $trend[$linePeriod]['net_revenue_cents'] += $net;
                $trend[$linePeriod]['cost_cents'] += $cost;
                $trend[$linePeriod]['gross_profit_cents'] += ($net - $cost);
            }

            if ($linePeriod !== $period) {
                continue;
            }

            $monthOrders[$line->order_id] = true;
            if ($rev !== null) {
                $summary['priced_revenue_cents'] += $rev;
            }
            if ($matched) {
                $summary['revenue_cents'] += $rev;
                $summary['tax_cents'] += $tax;
                $summary['net_revenue_cents'] += $net;
                $summary['cost_cents'] += $cost;
            } else {
                $summary['missing_lines']++;
            }

            // 客户利润明细
            $uid = (int) $line->unit_id;
            if (!isset($customers[$uid])) {
                $customers[$uid] = [
                    'unit_id' => $uid,
                    'unit_name' => $line->unit_name,
                    'orders' => [],
                    'billed_cents' => 0,
                    'revenue_cents' => 0,
                    'tax_cents' => 0,
                    'net_revenue_cents' => 0,
                    'cost_cents' => 0,
                    'profit_cents' => 0,
                    'margin_bp' => null,
                    'missing_lines' => 0,
                ];
            }
            $customers[$uid]['orders'][$line->order_id] = true;
            if ($rev !== null) {
                $customers[$uid]['billed_cents'] += $rev;
            }
            if ($matched) {
                $customers[$uid]['revenue_cents'] += $rev;
                $customers[$uid]['tax_cents'] += $tax;
                $customers[$uid]['net_revenue_cents'] += $net;
                $customers[$uid]['cost_cents'] += $cost;
                $customers[$uid]['profit_cents'] += ($net - $cost);
            } else {
                $customers[$uid]['missing_lines']++;
            }

            // 商品利润明细
            $pid = (int) $line->product_id;
            if (!isset($products[$pid])) {
                $products[$pid] = [
                    'product_id' => $pid,
                    'name' => $line->product_name,
                    'spec' => $line->spec,
                    'measure' => $line->measure,
                    'sold_qty' => 0,
                    'revenue_cents' => 0,
                    'tax_cents' => 0,
                    'net_revenue_cents' => 0,
                    'cost_cents' => 0,
                    'gross_profit_cents' => 0,
                    'shrinkage_qty' => 0,
                    'shrinkage_cents' => 0,
                    'net_profit_cents' => 0,
                    'margin_bp' => null,
                    'missing_lines' => 0,
                ];
            }
            if ($matched) {
                $products[$pid]['sold_qty'] += (int) $line->actual;
                $products[$pid]['revenue_cents'] += $rev;
                $products[$pid]['tax_cents'] += $tax;
                $products[$pid]['net_revenue_cents'] += $net;
                $products[$pid]['cost_cents'] += $cost;
                $products[$pid]['gross_profit_cents'] += ($net - $cost);
            } else {
                $products[$pid]['missing_lines']++;
            }

            if ($matched && $net < $cost) {
                $lossLines[] = [
                    'order_id' => (int) $line->order_id,
                    'number' => $line->number,
                    'delivery_date' => $line->delivery_date,
                    'unit_name' => $line->unit_name,
                    'product_name' => $line->product_name,
                    'actual' => (int) $line->actual,
                    'measure' => $line->measure,
                    'revenue_cents' => $rev,
                    'net_revenue_cents' => $net,
                    'cost_cents' => $cost,
                    'loss_cents' => $cost - $net,
                ];
            }
        }

        // 售后退货 / 质量扣款（冲减收入、税额与毛利；退回可用库存的同步冲减对应出库成本，避免毛利虚亏）
        if (\Illuminate\Support\Facades\Schema::hasTable('return_orders')) {
            $returnRows = DB::table('return_orders as r')
                ->join('units as u', 'u.id', '=', 'r.unit_id')
                ->leftJoin('products as p', 'p.id', '=', 'r.product_id')
                ->whereNull('r.voided_at')
                ->where('r.occurred_on', '>=', $trendStart->toDateString())
                ->where('r.occurred_on', '<', $monthEnd->toDateString())
                ->select('r.occurred_on', 'r.unit_id', 'u.name as unit_name', 'r.product_id', 'r.product_name', 'r.measure', 'r.quantity', 'r.amount_cents', 'r.token', 'r.disposition', 'p.spec', 'p.tax_rate_bp')
                ->get();

            $restockTokens = [];
            foreach ($returnRows as $ret) {
                if (($ret->disposition ?? '') === 'restock' && !empty($ret->token)) {
                    $restockTokens[] = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($ret->token.':restock'), 4));
                }
            }
            $restockCosts = $restockTokens
                ? DB::table('stock_movements')
                    ->where('kind', 'return_in')
                    ->whereIn('token', $restockTokens)
                    ->pluck('value_cents', 'token')
                : collect();

            foreach ($returnRows as $ret) {
                $rPeriod = substr((string) $ret->occurred_on, 0, 7);
                $gross = (int) $ret->amount_cents;
                $tax = Billing::splitTax($gross, (int) ($ret->tax_rate_bp ?? 0))[1];
                $net = $gross - $tax;
                $returnedCost = 0;
                if (($ret->disposition ?? '') === 'restock' && !empty($ret->token)) {
                    $moveToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($ret->token.':restock'), 4));
                    if ($restockCosts->has($moveToken)) {
                        $returnedCost = (int) $restockCosts->get($moveToken);
                    }
                }
                if (isset($trend[$rPeriod])) {
                    $trend[$rPeriod]['revenue_cents'] -= $gross;
                    $trend[$rPeriod]['tax_cents'] -= $tax;
                    $trend[$rPeriod]['net_revenue_cents'] -= $net;
                    $trend[$rPeriod]['cost_cents'] -= $returnedCost;
                    $trend[$rPeriod]['gross_profit_cents'] -= ($net - $returnedCost);
                }
                if ($rPeriod !== $period) {
                    continue;
                }
                $summary['priced_revenue_cents'] -= $gross;
                $summary['revenue_cents'] -= $gross;
                $summary['tax_cents'] -= $tax;
                $summary['net_revenue_cents'] -= $net;
                $summary['cost_cents'] -= $returnedCost;

                $uid = (int) $ret->unit_id;
                if (!isset($customers[$uid])) {
                    $customers[$uid] = [
                        'unit_id' => $uid,
                        'unit_name' => $ret->unit_name,
                        'orders' => [],
                        'billed_cents' => 0,
                        'revenue_cents' => 0,
                        'tax_cents' => 0,
                        'net_revenue_cents' => 0,
                        'cost_cents' => 0,
                        'profit_cents' => 0,
                        'margin_bp' => null,
                        'missing_lines' => 0,
                    ];
                }
                $customers[$uid]['billed_cents'] -= $gross;
                $customers[$uid]['revenue_cents'] -= $gross;
                $customers[$uid]['tax_cents'] -= $tax;
                $customers[$uid]['net_revenue_cents'] -= $net;
                $customers[$uid]['cost_cents'] -= $returnedCost;
                $customers[$uid]['profit_cents'] -= ($net - $returnedCost);

                if ($ret->product_id) {
                    $pid = (int) $ret->product_id;
                    if (!isset($products[$pid])) {
                        $products[$pid] = [
                            'product_id' => $pid,
                            'name' => $ret->product_name,
                            'spec' => $ret->spec ?? '',
                            'measure' => $ret->measure,
                            'sold_qty' => 0,
                            'revenue_cents' => 0,
                            'tax_cents' => 0,
                            'net_revenue_cents' => 0,
                            'cost_cents' => 0,
                            'gross_profit_cents' => 0,
                            'shrinkage_qty' => 0,
                            'shrinkage_cents' => 0,
                            'net_profit_cents' => 0,
                            'margin_bp' => null,
                            'missing_lines' => 0,
                        ];
                    }
                    $products[$pid]['revenue_cents'] -= $gross;
                    $products[$pid]['tax_cents'] -= $tax;
                    $products[$pid]['net_revenue_cents'] -= $net;
                    $products[$pid]['cost_cents'] -= $returnedCost;
                    $products[$pid]['gross_profit_cents'] -= ($net - $returnedCost);
                }
            }
        }

        // 库存净损耗（跨 6 个月趋势 + 当月分商品；包含历史 return_loss 流水，新退货报损不再生成库存扣减流水以避免与销售成本重复计入）
        $shrinkMovements = DB::table('stock_movements as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('m.created_at', '>=', $trendStart)
            ->where('m.created_at', '<', $monthEnd)
            ->whereIn('m.kind', ['loss', 'short', 'gain', 'return_loss'])
            ->select('m.product_id', 'm.quantity', 'm.value_cents', 'm.created_at', 'p.name', 'p.spec', 'p.measure')
            ->cursor();
        foreach ($shrinkMovements as $m) {
            $mPeriod = substr((string) $m->created_at, 0, 7);
            $val = -(int) $m->value_cents;
            if (isset($trend[$mPeriod])) {
                $trend[$mPeriod]['shrinkage_cents'] += $val;
            }
            if ($mPeriod !== $period) {
                continue;
            }
            $pid = (int) $m->product_id;
            if (!isset($products[$pid])) {
                $products[$pid] = [
                    'product_id' => $pid,
                    'name' => $m->name,
                    'spec' => $m->spec,
                    'measure' => $m->measure,
                    'sold_qty' => 0,
                    'revenue_cents' => 0,
                    'tax_cents' => 0,
                    'net_revenue_cents' => 0,
                    'cost_cents' => 0,
                    'gross_profit_cents' => 0,
                    'shrinkage_qty' => 0,
                    'shrinkage_cents' => 0,
                    'net_profit_cents' => 0,
                    'margin_bp' => null,
                    'missing_lines' => 0,
                ];
            }
            $products[$pid]['shrinkage_qty'] += -(int) $m->quantity;
            $products[$pid]['shrinkage_cents'] += $val;
        }

        // 日常经营费用（跨 6 个月趋势）
        $expenseRecords = DB::table('expenses')
            ->where('occurred_on', '>=', $trendStart->toDateString())
            ->where('occurred_on', '<', $monthEnd->toDateString())
            ->whereNull('voided_at')
            ->select('occurred_on', 'amount_cents')
            ->cursor();
        foreach ($expenseRecords as $e) {
            $ePeriod = substr($e->occurred_on, 0, 7);
            if (isset($trend[$ePeriod])) {
                $trend[$ePeriod]['expense_cents'] += (int) $e->amount_cents;
            }
        }

        foreach ($trend as $k => $row) {
            $trend[$k]['net_profit_cents'] = $row['gross_profit_cents'] - $row['shrinkage_cents'] - $row['expense_cents'];
        }

        $summary['order_count'] = count($monthOrders);
        $summary['gross_profit_cents'] = $summary['net_revenue_cents'] - $summary['cost_cents'];
        $summary['shrinkage_cents'] = $trend[$period]['shrinkage_cents'];
        $summary['expense_cents'] = $trend[$period]['expense_cents'];
        $summary['net_profit_cents'] = $trend[$period]['net_profit_cents'];
        $summary['margin_bp'] = $summary['net_revenue_cents'] > 0
            ? (int) round($summary['gross_profit_cents'] * 10000 / $summary['net_revenue_cents'])
            : null;

        foreach ($customers as &$c) {
            $c['order_count'] = count($c['orders']);
            unset($c['orders']);
            $c['margin_bp'] = $c['net_revenue_cents'] > 0
                ? (int) round($c['profit_cents'] * 10000 / $c['net_revenue_cents'])
                : null;
        }
        unset($c);
        $customers = array_values($customers);
        usort($customers, fn ($a, $b) => ($b['profit_cents'] <=> $a['profit_cents']) ?: ($b['revenue_cents'] <=> $a['revenue_cents']));

        foreach ($products as &$p) {
            $p['net_profit_cents'] = $p['gross_profit_cents'] - $p['shrinkage_cents'];
            $p['margin_bp'] = $p['net_revenue_cents'] > 0
                ? (int) round($p['net_profit_cents'] * 10000 / $p['net_revenue_cents'])
                : null;
        }
        unset($p);
        $products = array_values($products);
        usort($products, fn ($a, $b) => ($b['net_profit_cents'] <=> $a['net_profit_cents']) ?: ($b['revenue_cents'] <=> $a['revenue_cents']));

        usort($lossLines, fn ($a, $b) => $b['loss_cents'] <=> $a['loss_cents']);
        $lossLines = array_slice($lossLines, 0, 25);

        $invertedPrices = self::invertedPriceAlerts();

        return compact('summary', 'trend', 'customers', 'products', 'lossLines', 'invertedPrices');
    }

    private static function invertedPriceAlerts(): array
    {
        $latestIds = DB::table('stock_movements')->selectRaw('MAX(id)')->groupBy('product_id');
        $stocks = DB::table('stock_movements as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->whereIn('m.id', $latestIds)
            ->where('m.balance', '>', 0)
            ->where('p.active', true)
            ->select('p.id', 'p.name', 'p.spec', 'p.measure', 'p.price_cents', 'p.tax_rate_bp', 'm.balance', 'm.balance_cents')
            ->get()
            ->keyBy('id');

        if ($stocks->isEmpty()) {
            return [];
        }

        $alerts = [];
        foreach ($stocks as $pid => $item) {
            $avgCost = self::avgCostCents((int) $item->balance_cents, (int) $item->balance);
            $sell = $item->price_cents === null
                ? null
                : self::netOf((int) $item->price_cents, (int) ($item->tax_rate_bp ?? 0));
            if ($sell !== null && $sell < $avgCost) {
                $alerts[] = [
                    'product_id' => (int) $pid,
                    'product_name' => $item->name,
                    'spec' => $item->spec,
                    'measure' => $item->measure,
                    'scope' => '基础售价',
                    'sell_cents' => $sell,
                    'avg_cost_cents' => $avgCost,
                    'diff_cents' => $avgCost - $sell,
                ];
            }
        }

        $today = today()->toDateString();
        $latestContracts = DB::table('contract_prices')
            ->whereIn('product_id', $stocks->keys()->all())
            ->where('effective_on', '<=', $today)
            ->groupBy('unit_id', 'product_id')
            ->selectRaw('unit_id, product_id, MAX(effective_on) as max_effective_on');

        $contracts = DB::table('contract_prices as c')
            ->joinSub($latestContracts, 'lc', function ($join) {
                $join->on('lc.unit_id', '=', 'c.unit_id')
                    ->on('lc.product_id', '=', 'c.product_id')
                    ->on('lc.max_effective_on', '=', 'c.effective_on');
            })
            ->join('units as u', 'u.id', '=', 'c.unit_id')
            ->select('c.unit_id', 'c.product_id', 'c.price_cents', 'u.name as unit_name')
            ->get();

        $seen = [];
        foreach ($contracts as $c) {
            $key = $c->unit_id.'-'.$c->product_id;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;

            $item = $stocks->get($c->product_id);
            if (!$item) continue;
            $avgCost = self::avgCostCents((int) $item->balance_cents, (int) $item->balance);
            $sell = self::netOf((int) $c->price_cents, (int) ($item->tax_rate_bp ?? 0));
            if ($sell < $avgCost) {
                $alerts[] = [
                    'product_id' => (int) $c->product_id,
                    'product_name' => $item->name,
                    'spec' => $item->spec,
                    'measure' => $item->measure,
                    'scope' => $c->unit_name.' 合同价',
                    'sell_cents' => $sell,
                    'avg_cost_cents' => $avgCost,
                    'diff_cents' => $avgCost - $sell,
                ];
            }
        }

        if (\Illuminate\Support\Facades\Schema::hasColumn('units', 'discount_bp')) {
            $discountedUnits = DB::table('units')->where('discount_bp', '>', 0)->where('discount_bp', '<', 10000)->get(['id', 'name', 'discount_bp']);
            foreach ($discountedUnits as $u) {
                $bp = (int) $u->discount_bp;
                foreach ($stocks as $pid => $item) {
                    if ($item->price_cents === null || isset($seen[$u->id.'-'.$pid])) continue;
                    $gross = Pricing::resolve((int) $item->price_cents, null, $bp);
                    $sell = $gross === null ? null : self::netOf($gross, (int) ($item->tax_rate_bp ?? 0));
                    $avgCost = self::avgCostCents((int) $item->balance_cents, (int) $item->balance);
                    if ($sell !== null && $sell < $avgCost) {
                        $alerts[] = [
                            'product_id' => (int) $pid,
                            'product_name' => $item->name,
                            'spec' => $item->spec,
                            'measure' => $item->measure,
                            'scope' => $u->name.' 折扣价 ('.Pricing::formatDiscount($bp).')',
                            'sell_cents' => $sell,
                            'avg_cost_cents' => $avgCost,
                            'diff_cents' => $avgCost - $sell,
                        ];
                    }
                }
            }
        }

        usort($alerts, fn ($a, $b) => $b['diff_cents'] <=> $a['diff_cents']);
        return array_slice($alerts, 0, 30);
    }

    /**
     * 按移动加权平均整数口径计算单位库存均价（分），与 Inventory::share 保持一致。
     */
    private static function avgCostCents(int $balanceCents, int $balance): int
    {
        return intdiv($balanceCents, $balance) * 100
            + intdiv(($balanceCents % $balance) * 100 + intdiv($balance, 2), $balance);
    }

    /**
     * 含税价还原为不含税价，使其与不含税的出库成本保持同一口径。
     */
    private static function netOf(int $grossCents, int $taxRateBp): int
    {
        return $grossCents - Billing::splitTax($grossCents, $taxRateBp)[1];
    }

    public static function formatMargin(?int $bp): string
    {
        if ($bp === null) return '—';
        $sign = $bp < 0 ? '−' : '';
        $abs = abs($bp);
        return sprintf('%s%d.%02d%%', $sign, intdiv($abs, 100), $abs % 100);
    }
}
