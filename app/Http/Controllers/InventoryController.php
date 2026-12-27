<?php

namespace App\Http\Controllers;

use App\Services\Billing;
use App\Services\Inventory;
use App\Services\Quantity;
use App\Services\Workbook;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InventoryController
{
    private function context(Request $request): array
    {
        $data = $request->validate([
            'month' => 'nullable|date_format:Y-m',
            'product' => 'nullable|integer|exists:products,id',
            'warehouse' => 'nullable|integer|exists:warehouses,id',
            'low_stock' => 'nullable|in:1',
        ]);
        $month = $data['month'] ?? now()->format('Y-m');
        $start = Carbon::createFromFormat('!Y-m', $month);
        $end = $start->copy()->addMonth();
        $selected = isset($data['product']) ? (int) $data['product'] : null;
        $selectedWarehouse = isset($data['warehouse']) ? (int) $data['warehouse'] : null;
        $onlyLowStock = !empty($data['low_stock']);

        $warehouses = DB::table('warehouses')->orderByDesc('is_default')->orderByDesc('active')->orderBy('id')->get();
        $products = DB::table('products')->orderByDesc('active')->orderBy('name')->get();
        $suppliers = DB::table('upstream_suppliers')->where('active', true)->orderBy('name')->get();

        // Latest balance per (warehouse_id, product_id); aggregate across warehouses when viewing all.
        $latest = DB::table('stock_movements')
            ->when($selectedWarehouse, fn ($q) => $q->where('warehouse_id', $selectedWarehouse))
            ->selectRaw('MAX(id)')
            ->groupBy('warehouse_id', 'product_id');
        $latestRows = DB::table('stock_movements')->whereIn('id', $latest)->get();
        $allStock = collect();
        foreach ($latestRows as $row) {
            $pid = (int) $row->product_id;
            if (!$allStock->has($pid)) {
                $allStock->put($pid, (object) [
                    'id' => (int) $row->id,
                    'product_id' => $pid,
                    'warehouse_id' => (int) $row->warehouse_id,
                    'balance' => (int) $row->balance,
                    'balance_cents' => (int) $row->balance_cents,
                ]);
            } else {
                $agg = $allStock->get($pid);
                $agg->balance += (int) $row->balance;
                $agg->balance_cents += (int) $row->balance_cents;
            }
        }
        $totalTracked = $allStock->count();
        $stock = $selected ? $allStock->only([$selected]) : $allStock;

        $lowStockCount = 0;
        foreach ($products as $p) {
            if (!$p->active || (int) ($p->safety_stock ?? 0) <= 0) continue;
            $bal = (int) ($allStock->get($p->id)->balance ?? 0);
            if ($bal < (int) $p->safety_stock) {
                $lowStockCount++;
            }
        }

        $historyQuery = DB::table('stock_movements as m')
            ->where('m.created_at', '>=', $start)->where('m.created_at', '<', $end)
            ->when($selected, fn ($q) => $q->where('m.product_id', $selected))
            ->when($selectedWarehouse, fn ($q) => $q->where('m.warehouse_id', $selectedWarehouse))
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->leftJoin('upstream_suppliers as s', 's.id', '=', 'm.supplier_id')
            ->leftJoin('order_lines as l', 'l.id', '=', 'm.order_line_id')
            ->leftJoin('orders as o', 'o.id', '=', 'l.order_id')
            ->select('m.*', 'p.name', 'p.spec', 'p.measure', 'u.name as actor', 'w.name as warehouse_name', 's.name as supplier', 'o.number', 'l.order_id')
            ->latest('m.id');

        $sales = DB::table('orders as o')->join('order_lines as l', 'o.id', '=', 'l.order_id')
            ->where('o.status', 'delivered')->where('l.actual', '>', 0)
            ->where('o.delivery_date', '>=', $start->toDateString())->where('o.delivery_date', '<', $end->toDateString())
            ->when($selected, fn ($q) => $q->where('l.product_id', $selected))
            ->select('l.price_cents', 'l.actual', 'l.cost_cents', 'l.tax_rate_bp')->cursor();
        $revenue = $netRevenue = $taxAmount = $cost = $missing = 0;
        foreach ($sales as $line) {
            if ($line->cost_cents === null || $line->price_cents === null) {
                $missing++;
                continue;
            }
            $gross = Billing::line($line->price_cents, $line->actual);
            [$net, $tax] = Billing::splitTax($gross, (int) ($line->tax_rate_bp ?? 0));
            $revenue += $gross;
            $netRevenue += $net;
            $taxAmount += $tax;
            $cost += $line->cost_cents;
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('return_orders')) {
            $returns = DB::table('return_orders as r')
                ->leftJoin('products as p', 'p.id', '=', 'r.product_id')
                ->whereNull('r.voided_at')
                ->where('r.occurred_on', '>=', $start->toDateString())
                ->where('r.occurred_on', '<', $end->toDateString())
                ->when($selected, fn ($q) => $q->where('r.product_id', $selected))
                ->select('r.amount_cents', 'p.tax_rate_bp')
                ->cursor();
            foreach ($returns as $ret) {
                $gross = (int) $ret->amount_cents;
                [$net, $tax] = Billing::splitTax($gross, (int) ($ret->tax_rate_bp ?? 0));
                $revenue -= $gross;
                $netRevenue -= $net;
                $taxAmount -= $tax;
            }
        }

        $shrinkage = -(int) DB::table('stock_movements')
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->when($selected, fn ($q) => $q->where('product_id', $selected))
            ->when($selectedWarehouse, fn ($q) => $q->where('warehouse_id', $selectedWarehouse))
            ->whereIn('kind', ['loss', 'short', 'gain', 'return_loss'])
            ->sum('value_cents');

        return compact(
            'warehouses', 'selectedWarehouse',
            'products', 'suppliers', 'allStock', 'stock', 'totalTracked',
            'lowStockCount', 'onlyLowStock', 'historyQuery',
            'revenue', 'netRevenue', 'taxAmount', 'cost', 'missing', 'shrinkage', 'month', 'selected'
        );
    }

    public function index(Request $request)
    {
        $ctx = $this->context($request);
        $history = $ctx['historyQuery']->paginate(25)->withQueryString();
        unset($ctx['historyQuery']);

        return view('portal', $ctx + compact('history') + ['page' => 'inventory']);
    }

    public function export(Request $request)
    {
        $ctx = $this->context($request);
        $stockRows = [['商品ID', '商品编码', '商品名称', '规格', '计量单位', '商品状态', '可用库存', '安全库存', '移动均价（元）', '库存价值（元）']];
        foreach ($ctx['products'] as $p) {
            if ($ctx['selected'] && (int) $p->id !== $ctx['selected']) continue;
            $row = $ctx['stock']->get($p->id);
            if (!$ctx['selected'] && !$p->active && (!$row || !$row->balance)) continue;
            $stockRows[] = [
                (int) $p->id,
                $p->sku ?? '',
                $p->name,
                $p->spec,
                $p->measure,
                $p->active ? '可订' : '已下架',
                $row ? $row->balance / 100 : '未建账',
                (($p->safety_stock ?? 0) > 0) ? $p->safety_stock / 100 : 0,
                $row?->balance ? Inventory::unitCostCents((int) $row->balance_cents, (int) $row->balance) / 100 : '',
                $row ? $row->balance_cents / 100 : '',
            ];
        }

        $historyRows = [['流水号', '登记时间', '仓库', '业务类型', '商品名称', '规格', '计量单位', '数量变动', '入库单价（元）', '价值变动（元）', '变动后结存', '来源单号/供应商', '经办人', '备注']];
        foreach ($ctx['historyQuery']->cursor() as $m) {
            $historyRows[] = [
                (int) $m->id,
                (string) $m->created_at,
                $m->warehouse_name ?? '主仓',
                Inventory::LABELS[$m->kind] ?? $m->kind,
                $m->name,
                $m->spec,
                $m->measure,
                $m->quantity / 100,
                $m->unit_cost_cents === null ? '' : $m->unit_cost_cents / 100,
                $m->value_cents / 100,
                $m->balance / 100,
                $m->number ?? ($m->supplier ?? ''),
                $m->actor,
                $m->note,
            ];
        }

        return response()->download(
            Workbook::make(['当前结存' => $stockRows, $ctx['month'].'库存流水' => $historyRows]),
            '进销存-'.$ctx['month'].'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|uuid',
            'warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'kind' => ['required', Rule::in(array_keys(Inventory::MANUAL))],
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => ['required', 'numeric', 'min:0.01', 'regex:/^\d{1,6}(\.\d{1,2})?$/D'],
            'unit_cost' => ['required_if:kind,purchase,opening,gain', 'nullable', 'numeric', 'min:0', 'regex:/^\d{1,6}(\.\d{1,2})?$/D'],
            'supplier_id' => 'required_if:kind,purchase,return|nullable|integer|exists:upstream_suppliers,id',
            'note' => 'required_if:kind,loss,return,short,gain|nullable|string|max:200',
            'filter_month' => 'nullable|date_format:Y-m',
            'filter_product' => 'nullable|integer|exists:products,id',
            'filter_warehouse' => 'nullable|integer|exists:warehouses,id',
        ]);
        Inventory::record($data, $request->user()->id);
        $query = array_filter([
            'month' => $data['filter_month'] ?? null,
            'product' => $data['filter_product'] ?? null,
            'warehouse' => $data['filter_warehouse'] ?? null,
        ]);

        return redirect('/admin/inventory'.($query ? '?'.http_build_query($query) : ''))->with('message', '库存流水已登记。');
    }

    public function stocktake(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|uuid',
            'warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'counts' => 'required|array|max:1000',
            'note' => 'required|string|max:200',
            'filter_month' => 'nullable|date_format:Y-m',
        ]);
        $counted = [];
        foreach ($data['counts'] as $pid => $val) {
            if (!ctype_digit((string) $pid) || $val === null || trim((string) $val) === '') {
                continue;
            }
            $counted[(int) $pid] = Quantity::parse(trim((string) $val));
        }
        if (!$counted) {
            throw ValidationException::withMessages(['counts' => '请至少填写一种商品的实盘数量。']);
        }

        $whId = !empty($data['warehouse_id']) ? (int) $data['warehouse_id'] : null;
        $res = Inventory::stocktake($counted, $data['token'], $data['note'], $request->user()->id, $whId);
        $query = array_filter(['month' => $data['filter_month'] ?? null, 'warehouse' => $whId]);
        $msg = $res['adjusted'] > 0
            ? sprintf('盘点已完成：共调整 %d 种商品（盘盈 %d 种、盘亏 %d 种）。', $res['adjusted'], $res['gain'], $res['short'])
            : '盘点已核对：所填商品实盘数与账面一致，无需生成损益调整。';

        return redirect('/admin/inventory'.($query ? '?'.http_build_query($query) : ''))->with('message', $msg);
    }
}
