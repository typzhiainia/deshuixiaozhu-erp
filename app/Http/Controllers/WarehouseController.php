<?php

namespace App\Http\Controllers;

use App\Services\Inventory;
use App\Services\OperationLog;
use App\Services\Quantity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WarehouseController
{
    public function index(Request $request)
    {
        $warehouses = DB::table('warehouses')->orderByDesc('is_default')->orderByDesc('active')->orderBy('id')->get();
        $products = DB::table('products')->orderByDesc('active')->orderBy('name')->get();

        // Aggregate per-warehouse latest stock counts and values.
        $latestIds = DB::table('stock_movements')->selectRaw('MAX(id) as id')->groupBy('warehouse_id', 'product_id');
        $latestRows = DB::table('stock_movements')->whereIn('id', $latestIds)->get();
        $whStats = [];
        foreach ($latestRows as $row) {
            $wid = (int) $row->warehouse_id;
            if (!isset($whStats[$wid])) {
                $whStats[$wid] = ['skus' => 0, 'value_cents' => 0];
            }
            if ((int) $row->balance > 0) {
                $whStats[$wid]['skus']++;
            }
            $whStats[$wid]['value_cents'] += (int) $row->balance_cents;
        }

        $transfers = DB::table('stock_transfers as t')
            ->join('warehouses as fw', 'fw.id', '=', 't.from_warehouse_id')
            ->join('warehouses as tw', 'tw.id', '=', 't.to_warehouse_id')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->select('t.*', 'fw.name as from_name', 'tw.name as to_name', 'u.name as actor')
            ->orderByDesc('t.id')
            ->paginate(20)
            ->withQueryString();

        $transferLines = DB::table('stock_transfer_lines as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->whereIn('l.transfer_id', $transfers->pluck('id')->all())
            ->select('l.*', 'p.name', 'p.spec', 'p.measure')
            ->orderBy('l.id')
            ->get()
            ->groupBy('transfer_id');

        $totalTransfers = DB::table('stock_transfers')->whereNull('voided_at')->count();
        $activeWarehouses = $warehouses->where('active', true)->count();

        return view('portal', [
            'page' => 'warehouses',
            'warehouses' => $warehouses,
            'whStats' => $whStats,
            'products' => $products,
            'transfers' => $transfers,
            'transferLines' => $transferLines,
            'totalTransfers' => $totalTransfers,
            'activeWarehouses' => $activeWarehouses,
            'totalStockValue' => array_sum(array_column($whStats, 'value_cents')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('warehouses', 'name')],
            'code' => ['nullable', 'string', 'max:30', Rule::unique('warehouses', 'code')],
            'address' => 'nullable|string|max:200',
            'active' => 'nullable|boolean',
        ]);
        $code = isset($data['code']) && trim($data['code']) !== '' ? strtoupper(trim($data['code'])) : null;
        $id = DB::table('warehouses')->insertGetId([
            'name' => trim($data['name']),
            'code' => $code,
            'address' => trim((string) ($data['address'] ?? '')),
            'is_default' => false,
            'active' => (bool) ($data['active'] ?? true),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        OperationLog::record($request->user()->id, '新增仓库', trim($data['name']), ['仓库ID' => $id, '编码' => $code]);

        return redirect('/admin/warehouses')->with('message', '仓库已创建。');
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('warehouses', 'name')->ignore($id)],
            'code' => ['nullable', 'string', 'max:30', Rule::unique('warehouses', 'code')->ignore($id)],
            'address' => 'nullable|string|max:200',
            'active' => 'required|boolean',
        ]);
        $code = isset($data['code']) && trim($data['code']) !== '' ? strtoupper(trim($data['code'])) : null;

        DB::transaction(function () use ($request, $id, $data, $code) {
            $wh = DB::table('warehouses')->lockForUpdate()->find($id);
            abort_unless($wh, 404);
            if ($wh->is_default && !$data['active']) {
                throw ValidationException::withMessages(['active' => '默认主仓不能停用。']);
            }
            DB::table('warehouses')->where('id', $id)->update([
                'name' => trim($data['name']),
                'code' => $code,
                'address' => trim((string) ($data['address'] ?? '')),
                'active' => (bool) $data['active'],
                'updated_at' => now(),
            ]);
            OperationLog::record($request->user()->id, '更新仓库', trim($data['name']), ['仓库ID' => $id, '启用' => (bool) $data['active']]);
        }, 3);

        return redirect('/admin/warehouses')->with('message', '仓库信息已更新。');
    }

    public function transfer(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|uuid',
            'from_warehouse_id' => 'required|integer|exists:warehouses,id',
            'to_warehouse_id' => 'required|integer|different:from_warehouse_id|exists:warehouses,id',
            'occurred_on' => 'required|date_format:Y-m-d',
            'note' => 'nullable|string|max:200',
            'items' => 'required|array|min:1|max:50',
            'items.*.product_id' => 'required|integer|distinct|exists:products,id',
            'items.*.quantity' => ['required', 'numeric', 'min:0.01', 'regex:/^\d{1,6}(\.\d{1,2})?$/D'],
        ], [
            'to_warehouse_id.different' => '调入仓库不能与调出仓库相同。',
            'items.*.product_id.distinct' => '调拨明细中存在重复商品，请合并数量后提交。',
        ]);

        $actor = $request->user()->id;
        $fromId = (int) $data['from_warehouse_id'];
        $toId = (int) $data['to_warehouse_id'];
        $note = trim((string) ($data['note'] ?? ''));

        $transferId = DB::transaction(function () use ($data, $actor, $fromId, $toId, $note) {
            $existing = DB::table('stock_transfers')->where('token', $data['token'])->lockForUpdate()->first();
            if ($existing) {
                return (int) $existing->id;
            }

            $whIds = [$fromId, $toId];
            sort($whIds);
            $warehouses = DB::table('warehouses')->whereIn('id', $whIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $fromWh = $warehouses->get($fromId);
            $toWh = $warehouses->get($toId);
            if (!$fromWh?->active || !$toWh?->active) {
                throw ValidationException::withMessages(['from_warehouse_id' => '调出与调入仓库均须为启用状态。']);
            }

            $productIds = array_map(fn ($item) => (int) $item['product_id'], $data['items']);
            sort($productIds);
            $products = DB::table('products')->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $number = 'DB'.str_replace('-', '', $data['occurred_on']).'-'.strtoupper(Str::random(6));
            $id = DB::table('stock_transfers')->insertGetId([
                'number' => $number,
                'from_warehouse_id' => $fromId,
                'to_warehouse_id' => $toId,
                'occurred_on' => $data['occurred_on'],
                'note' => $note,
                'token' => $data['token'],
                'user_id' => $actor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $lineNote = trim('调拨单 '.$number.' '.$note);
            foreach ($data['items'] as $idx => $item) {
                $pid = (int) $item['product_id'];
                $product = $products->get($pid);
                $qty = Quantity::parse($item['quantity']);

                $outToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($data['token'].':out:'.$idx.':'.$pid), 4));
                $inToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($data['token'].':in:'.$idx.':'.$pid), 4));

                // Deduct from source warehouse at current moving average cost.
                $outVal = Inventory::move($product, $fromId, 'transfer_out', -$qty, null, $actor, [
                    'token' => $outToken,
                    'note' => $lineNote.' → '.$toWh->name,
                ]);
                $costCents = -$outVal;
                $unitCost = Inventory::unitCostCents($costCents, $qty);

                // Credit destination warehouse with the exact same cost basis (no profit/loss distortion).
                Inventory::move($product, $toId, 'transfer_in', $qty, $costCents, $actor, [
                    'token' => $inToken,
                    'unit_cost_cents' => $unitCost,
                    'note' => $lineNote.' ← '.$fromWh->name,
                ]);

                DB::table('stock_transfer_lines')->insert([
                    'transfer_id' => $id,
                    'product_id' => $pid,
                    'quantity' => $qty,
                    'cost_cents' => $costCents,
                    'created_at' => now(),
                ]);
            }

            OperationLog::record($actor, '创建仓库调拨单', $number, [
                '调出仓' => $fromWh->name,
                '调入仓' => $toWh->name,
                '日期' => $data['occurred_on'],
                '品种数' => count($data['items']),
                '备注' => $note,
            ]);

            return $id;
        }, 3);

        return redirect('/admin/warehouses#transfers')->with('message', '调拨单已完成，库存与成本已同步迁移（#'.$transferId.'）。');
    }

    public function voidTransfer(Request $request, int $id)
    {
        $data = $request->validate([
            'reason' => 'required|string|max:200',
        ]);
        $actor = $request->user()->id;
        $reason = trim($data['reason']);

        DB::transaction(function () use ($id, $actor, $reason) {
            $transfer = DB::table('stock_transfers')->lockForUpdate()->find($id);
            abort_unless($transfer, 404);
            if ($transfer->voided_at !== null) {
                throw ValidationException::withMessages(['reason' => '该调拨单已作废，请勿重复操作。']);
            }

            $lines = DB::table('stock_transfer_lines')->where('transfer_id', $id)->orderBy('product_id')->get();
            $productIds = $lines->pluck('product_id')->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
            $products = DB::table('products')->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $note = '作废调拨 '.$transfer->number.'：'.$reason;
            foreach ($lines as $idx => $line) {
                $pid = (int) $line->product_id;
                $qty = (int) $line->quantity;
                $costCents = (int) $line->cost_cents;
                $product = $products->get($pid);

                $toLast = Inventory::latest($pid, (int) $transfer->to_warehouse_id);
                $toBal = (int) ($toLast->balance ?? 0);
                $toBalCents = (int) ($toLast->balance_cents ?? 0);
                if ($toBal < $qty) {
                    throw ValidationException::withMessages([
                        'reason' => $product->name.'在调入仓当前库存不足（仅余 '.Quantity::show($toBal).$product->measure.'），无法作废该调拨单。',
                    ]);
                }
                // Cap reversal cost to avoid negative balance_cents when later stock movements changed average cost.
                $revCost = $toBal === $qty ? $toBalCents : min($costCents, $toBalCents);
                $revUnitCost = Inventory::unitCostCents($revCost, $qty);

                $outToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5('void:'.$transfer->token.':out:'.$idx.':'.$pid), 4));
                $inToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5('void:'.$transfer->token.':in:'.$idx.':'.$pid), 4));

                Inventory::move($product, (int) $transfer->to_warehouse_id, 'transfer_out', -$qty, -$revCost, $actor, [
                    'token' => $outToken,
                    'note' => $note,
                ]);
                Inventory::move($product, (int) $transfer->from_warehouse_id, 'transfer_in', $qty, $revCost, $actor, [
                    'token' => $inToken,
                    'unit_cost_cents' => $revUnitCost,
                    'note' => $note,
                ]);
            }

            DB::table('stock_transfers')->where('id', $id)->update([
                'voided_at' => now(),
                'void_reason' => $reason,
                'updated_at' => now(),
            ]);

            OperationLog::record($actor, '作废仓库调拨单', $transfer->number, ['原因' => $reason]);
        }, 3);

        return redirect('/admin/warehouses#transfers')->with('message', '调拨单已作废，双方仓库库存已冲回。');
    }
}
