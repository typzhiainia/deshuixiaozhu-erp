<?php

namespace App\Http\Controllers;

use App\Services\Billing;
use App\Services\ProductOrder;
use App\Services\Quantity;
use App\Services\Schedule;
use App\Services\Workbook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProcurementReportController
{
    public function summary(Request $request)
    {
        [$day, $orders, $summary, $lines, $replenish] = $this->summaryData($request);
        $amount = $lines->sum(fn ($line) => Billing::line($line->price_cents, $line->requested) ?? 0);
        $unpriced = $lines->whereNull('price_cents')->count();
        $gapCount = $replenish->where('gap', '>', 0)->count();
        $suppliers = DB::table('upstream_suppliers')->where('active', true)->orderBy('name')->get(['id', 'name']);

        return view('portal', compact('day', 'orders', 'summary', 'amount', 'unpriced', 'replenish', 'gapCount', 'suppliers') + ['page' => 'summary']);
    }

    public function restockInbound(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|uuid',
            'day' => 'required|date_format:Y-m-d',
            'items' => 'required|array|min:1|max:200',
            'items.*.product_id' => 'required|distinct|integer|exists:products,id',
            'items.*.supplier_id' => 'required|integer|exists:upstream_suppliers,id',
            'items.*.quantity' => ['required', 'numeric', 'min:0.01', 'max:999999.99', 'decimal:0,2'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:999999.99', 'decimal:0,2'],
        ]);

        $created = DB::transaction(function () use ($request, $data) {
            $count = 0;
            $productIds = array_map(fn ($i) => (int) $i['product_id'], $data['items']);
            $activeMap = DB::table('products')->whereIn('id', $productIds)->pluck('active', 'id');

            foreach ($data['items'] as $item) {
                $pid = (int) $item['product_id'];
                if (empty($activeMap[$pid])) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => "商品 #{$pid} 已下架，无法通过补货缺口直接采购入库，请先移除该行或恢复上架。",
                    ]);
                }
                $itemToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($data['token'].':'.$pid), 4));
                if (DB::table('stock_movements')->where('token', $itemToken)->exists()) {
                    continue;
                }
                \App\Services\Inventory::record([
                    'token' => $itemToken,
                    'kind' => 'purchase',
                    'product_id' => $pid,
                    'supplier_id' => (int) $item['supplier_id'],
                    'quantity' => (string) $item['quantity'],
                    'unit_cost' => (string) $item['unit_cost'],
                    'note' => '补货缺口一键入库（'.$data['day'].'）',
                ], $request->user()->id);
                $count++;
            }
            return $count;
        }, 3);

        $msg = $created > 0
            ? "已从补货缺口一键生成 {$created} 条采购入库流水。"
            : '该批次补货入库已提交过，未重复生成流水。';

        return redirect('/admin/inventory')->with('message', $msg);
    }

    public function picklist(Request $request)
    {
        [$day, $orders, $summary] = $this->summaryData($request, true);
        return view('picklist-print', compact('day', 'orders', 'summary'));
    }

    public function loadingSheet(Request $request)
    {
        $request->validate(['day' => 'nullable|date_format:Y-m-d', 'route' => 'nullable|string|max:60']);
        $day = $request->query('day') ?: Schedule::firstDay();
        $route = trim((string) ($request->query('route') ?? ''));

        $orders = DB::table('orders as o')
            ->join('units as u', 'u.id', '=', 'o.unit_id')
            ->leftJoin('users as d', 'd.id', '=', 'o.assigned_driver_id')
            ->where('o.delivery_date', $day)
            ->where('o.status', 'submitted')
            ->when($route !== '', fn ($q) => $q->where('u.route_name', $route))
            ->select('o.*', 'u.route_name', 'd.name as driver_name')
            ->orderByRaw("CASE WHEN u.route_name = '' THEN '~~~~' ELSE u.route_name END")
            ->orderBy('o.unit_name')
            ->orderBy('o.id')
            ->get();

        $lines = DB::table('order_lines')
            ->whereIn('order_id', $orders->pluck('id'))
            ->where('requested', '>', 0)
            ->orderBy('name')
            ->get()
            ->groupBy('order_id');

        $routes = DB::table('units')->where('route_name', '!=', '')->distinct()->orderBy('route_name')->pluck('route_name');

        return view('loading-sheet-print', compact('day', 'route', 'orders', 'lines', 'routes'));
    }

    public function export(Request $request)
    {
        [$day, $orders, $summary, $lines, $replenish] = $this->summaryData($request);
        $details = $lines->groupBy('order_id');

        $totals = [['分类', '商品编码', '商品名称', '规格', '单位', '当日订购需求', '当前可用库存', '安全库存', '建议补货量', '默认供应商', '客户分播明细']];
        foreach ($summary as $r) {
            $totals[] = [
                $r->category,
                $r->sku ?? '',
                $r->name,
                $r->spec,
                $r->measure,
                $r->total / 100,
                $r->tracked ? $r->stock / 100 : '未建账',
                $r->safety_stock / 100,
                $r->gap / 100,
                $r->supplier_name ?: '—',
                $r->allocations_text,
            ];
        }

        $restockRows = [['默认供应商', '分类', '商品编码', '商品名称', '规格', '单位', '当日待发需求', '安全库存', '当前可用库存', '建议采购补货量']];
        foreach ($replenish->where('gap', '>', 0) as $g) {
            $restockRows[] = [
                $g->supplier_name ?: '待指定供应商',
                $g->category,
                $g->sku ?? '',
                $g->name,
                $g->spec,
                $g->measure,
                $g->demand / 100,
                $g->safety_stock / 100,
                $g->tracked ? $g->stock / 100 : 0,
                $g->gap / 100,
            ];
        }

        $items = [['订单号', '单位', '收货点', '商品编码', '商品', '规格', '计量单位', '订购数量', '实送数量', '单价（元）', '订购金额（元）', '实送金额（元）', '备注']];
        foreach ($orders as $o) {
            foreach ($details->get($o->id, []) as $r) {
                $items[] = [
                    $o->number,
                    $o->unit_name,
                    $o->delivery_site_name ?? '',
                    $r->sku ?? '',
                    $r->name,
                    $r->spec,
                    $r->measure,
                    $r->requested / 100,
                    $r->actual === null ? '' : $r->actual / 100,
                    $r->price_cents === null ? '' : $r->price_cents / 100,
                    $r->price_cents === null ? '' : Billing::line($r->price_cents, $r->requested) / 100,
                    $r->actual === null || $r->price_cents === null ? '' : Billing::line($r->price_cents, $r->actual) / 100,
                    $o->note,
                ];
            }
        }

        return response()->download(
            Workbook::make([
                '采购分拣总表' => $totals,
                '采购补货缺口单' => $restockRows,
                '客户订单明细' => $items,
            ]),
            '采购与补货清单-'.$day.'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend();
    }

    private function summaryData(Request $request, bool $onlySubmitted = false): array
    {
        $request->validate(['day' => 'nullable|date_format:Y-m-d']);
        $day = $request->query('day') ?: Schedule::firstDay();
        $orders = DB::table('orders')
            ->where('delivery_date', $day)
            ->when($onlySubmitted, fn ($q) => $q->where('status', 'submitted'), fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->orderBy('unit_name')
            ->orderBy('id')
            ->get();
        $ordersById = $orders->keyBy('id');

        $rows = DB::table('order_lines')
            ->whereIn('order_id', $orders->pluck('id'))
            ->where('requested', '>', 0)
            ->orderBy('name')
            ->get();

        $supplierNames = DB::table('upstream_suppliers')->pluck('name', 'id');
        $allProducts = ProductOrder::apply(DB::table('products'))
            ->get()
            ->each(function ($prod) use ($supplierNames) {
                $prod->supplier_name = $prod->default_supplier_id ? (string) ($supplierNames[$prod->default_supplier_id] ?? '') : '';
            })
            ->keyBy('id');

        $latestStockIds = DB::table('stock_movements')->selectRaw('MAX(id)')->groupBy('product_id');
        $stocks = DB::table('stock_movements')->whereIn('id', $latestStockIds)->get()->keyBy('product_id');

        // Unfulfilled demand on $day (only orders not yet delivered still need stock to fulfill)
        $pendingDemandByProduct = [];
        foreach ($rows as $r) {
            $ord = $ordersById->get($r->order_id);
            if ($ord && $ord->status === 'submitted') {
                $pendingDemandByProduct[$r->product_id] = ($pendingDemandByProduct[$r->product_id] ?? 0) + (int) $r->requested;
            }
        }

        $categoryOrder = array_flip(ProductOrder::categories());

        $summary = $rows->groupBy('product_id')
            ->map(function ($lines) use ($allProducts, $stocks, $ordersById, $pendingDemandByProduct) {
                $first = $lines->first();
                $prod = $allProducts->get($first->product_id);
                $stockRow = $stocks->get($first->product_id);
                $tracked = $stockRow !== null;
                $currentBalance = $tracked ? (int) $stockRow->balance : 0;
                $safety = (int) ($prod->safety_stock ?? 0);
                $pendingDemand = (int) ($pendingDemandByProduct[$first->product_id] ?? 0);
                $gap = max(0, $pendingDemand + $safety - $currentBalance);
                $measure = $prod->measure ?? $first->measure;

                // Aggregate customer allocations for warehouse picklist
                $allocMap = [];
                foreach ($lines as $l) {
                    $o = $ordersById->get($l->order_id);
                    if (!$o) continue;
                    $label = $o->unit_name.($o->delivery_site_name ? '（'.$o->delivery_site_name.'）' : '');
                    $allocMap[$label] = ($allocMap[$label] ?? 0) + (int) $l->requested;
                }
                $allocList = [];
                $allocParts = [];
                foreach ($allocMap as $customer => $qty) {
                    $allocList[] = ['customer' => $customer, 'quantity' => $qty];
                    $allocParts[] = $customer.' '.Quantity::show($qty).$measure;
                }

                $line = clone $first;
                if ($prod) {
                    $line->name = $prod->name;
                    $line->spec = $prod->spec;
                    $line->measure = $prod->measure;
                }
                $line->category = $prod->category ?? '其他';
                $line->sku = ($prod->sku ?? '') ?: ($first->sku ?? '');
                $line->total = (int) $lines->sum('requested');
                $line->pending_demand = $pendingDemand;
                $line->tracked = $tracked;
                $line->stock = $currentBalance;
                $line->safety_stock = $safety;
                $line->gap = $gap;
                $line->supplier_name = $prod->supplier_name ?? '';
                $line->allocations = $allocList;
                $line->allocations_text = implode('；', $allocParts);
                return $line;
            })
            ->sortBy(fn ($item) => sprintf('%03d-%s', $categoryOrder[$item->category] ?? 99, $item->name))
            ->values();

        // Full replenishment list: includes ordered products with gaps AND active products currently below safety_stock
        $replenish = collect();
        foreach ($allProducts as $pid => $prod) {
            $stockRow = $stocks->get($pid);
            $tracked = $stockRow !== null;
            $currentBalance = $tracked ? (int) $stockRow->balance : 0;
            $safety = (int) ($prod->safety_stock ?? 0);
            $demand = (int) ($pendingDemandByProduct[$pid] ?? 0);
            if (!$prod->active && $demand === 0) {
                continue;
            }
            $gap = max(0, $demand + $safety - $currentBalance);
            if ($gap <= 0 && $demand <= 0) {
                continue;
            }
            $replenish->push((object) [
                'product_id' => (int) $pid,
                'sku' => $prod->sku ?? '',
                'name' => $prod->name,
                'category' => $prod->category,
                'spec' => $prod->spec,
                'measure' => $prod->measure,
                'tracked' => $tracked,
                'stock' => $currentBalance,
                'safety_stock' => $safety,
                'demand' => $demand,
                'gap' => $gap,
                'supplier_id' => $prod->default_supplier_id,
                'supplier_name' => $prod->supplier_name ?? '',
            ]);
        }
        $replenish = $replenish->sortBy([
            fn ($a, $b) => ($b->gap > 0) <=> ($a->gap > 0),
            fn ($a, $b) => strcmp($a->supplier_name ?: '~~~~', $b->supplier_name ?: '~~~~'),
            fn ($a, $b) => strcmp($a->name, $b->name),
        ])->values();

        return [$day, $orders, $summary, $rows, $replenish];
    }
}
