<?php

namespace App\Http\Controllers;

use App\Services\Inventory;
use App\Services\OperationLog;
use App\Services\Quantity;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReturnOrderController
{
    public const DISPOSITIONS = [
        'credit' => '仅质量扣款/折让（不动库存）',
        'restock' => '退回可用库存（入库冲减）',
        'loss' => '退回直接报损',
    ];

    public function index(Request $request)
    {
        $data = $request->validate([
            'month' => 'nullable|date_format:Y-m',
            'unit_id' => 'nullable|integer|exists:units,id',
        ]);
        $month = $data['month'] ?? now()->format('Y-m');
        $start = Carbon::createFromFormat('!Y-m', $month);
        $end = $start->copy()->addMonth();
        $selectedUnit = isset($data['unit_id']) ? (int) $data['unit_id'] : null;

        $units = DB::table('units')->orderBy('name')->get(['id', 'name']);
        $products = DB::table('products')->orderByDesc('active')->orderBy('name')->get(['id', 'name', 'spec', 'measure', 'price_cents']);

        $returns = DB::table('return_orders as r')
            ->join('units as u', 'u.id', '=', 'r.unit_id')
            ->join('users as usr', 'usr.id', '=', 'r.user_id')
            ->leftJoin('orders as o', 'o.id', '=', 'r.order_id')
            ->where('r.occurred_on', '>=', $start->toDateString())
            ->where('r.occurred_on', '<', $end->toDateString())
            ->when($selectedUnit, fn ($q) => $q->where('r.unit_id', $selectedUnit))
            ->select('r.*', 'u.name as unit_name', 'usr.name as actor', 'o.number as order_number')
            ->latest('r.id')
            ->paginate(25)
            ->withQueryString();

        $totalAmount = (int) DB::table('return_orders')
            ->where('occurred_on', '>=', $start->toDateString())
            ->where('occurred_on', '<', $end->toDateString())
            ->when($selectedUnit, fn ($q) => $q->where('unit_id', $selectedUnit))
            ->whereNull('voided_at')
            ->sum('amount_cents');

        return view('portal', [
            'page' => 'returns',
            'month' => $month,
            'selectedUnit' => $selectedUnit,
            'units' => $units,
            'products' => $products,
            'returns' => $returns,
            'totalAmount' => $totalAmount,
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|uuid',
            'unit_id' => 'required|integer|exists:units,id',
            'order_id' => 'nullable|integer|exists:orders,id',
            'product_id' => 'nullable|integer|exists:products,id',
            'product_name' => 'nullable|string|max:80',
            'quantity' => ['nullable', 'numeric', 'min:0', 'max:999999.99', 'decimal:0,2'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999.99', 'decimal:0,2'],
            'disposition' => 'required|in:credit,restock,loss',
            'occurred_on' => 'required|date_format:Y-m-d',
            'reason' => 'required|string|max:200',
        ]);

        $amountCents = Quantity::parse($data['amount']);
        $qty = isset($data['quantity']) && $data['quantity'] !== '' ? Quantity::parse((string) $data['quantity']) : 0;

        if ($data['disposition'] === 'restock' && (empty($data['product_id']) || $qty <= 0)) {
            throw ValidationException::withMessages(['quantity' => '选择「退回可用库存」时，须指定商品并填写大于 0 的数量。']);
        }

        try {
            DB::transaction(function () use ($request, $data, $amountCents, $qty) {
                $unit = DB::table('units')->lockForUpdate()->find($data['unit_id']);
                abort_unless($unit, 404);
                if (DB::table('return_orders')->where('token', $data['token'])->lockForUpdate()->exists()) {
                    return;
                }
                if ($unit->billing_entity_id) {
                    DB::table('billing_entities')->lockForUpdate()->find($unit->billing_entity_id);
                }
                $subject = $unit->billing_entity_id ? 'entity-'.$unit->billing_entity_id : 'unit-'.$unit->id;
                $period = substr($data['occurred_on'], 0, 7);
                if (DB::table('statements')->where(['subject' => $subject, 'period' => $period])->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['occurred_on' => '该退货日期所在账期已确认对账，如需补记退货请先重新打开账期或记入当前未结账期。']);
                }

                if (!empty($data['order_id'])) {
                    $order = DB::table('orders')->lockForUpdate()->find($data['order_id']);
                    if (!$order || (int) $order->unit_id !== (int) $data['unit_id']) {
                        throw ValidationException::withMessages(['order_id' => '关联订单不属于所选客户单位。']);
                    }
                    $delivered = 0;
                    foreach (DB::table('order_lines')->where('order_id', $order->id)->whereNotNull('price_cents')->get(['price_cents', 'actual']) as $l) {
                        $delivered += \App\Services\Billing::line((int) $l->price_cents, (int) ($l->actual ?? 0)) ?? 0;
                    }
                    $returned = (int) DB::table('return_orders')->where('order_id', $order->id)->whereNull('voided_at')->lockForUpdate()->sum('amount_cents');
                    if ($amountCents > max(0, $delivered - $returned)) {
                        throw ValidationException::withMessages(['amount' => '扣减金额超过该订单剩余可退金额（已实送 '.\App\Services\Billing::show($delivered).'，已退 '.\App\Services\Billing::show($returned).'）。']);
                    }
                }

                $product = !empty($data['product_id']) ? DB::table('products')->lockForUpdate()->find($data['product_id']) : null;
                $productName = $product ? $product->name : trim((string) ($data['product_name'] ?? '质量折让'));
                if ($productName === '') {
                    $productName = '质量折让';
                }
                $number = 'RT-'.str_replace('-', '', $data['occurred_on']).'-'.strtoupper(Str::random(4));

                if ($data['disposition'] === 'restock') {
                    $lastMove = DB::table('stock_movements')->where('product_id', $product->id)->latest('id')->lockForUpdate()->first();
                    if (!$lastMove) {
                        throw ValidationException::withMessages(['disposition' => $product->name.'尚未建库存账，无法选择「退回可用库存」。请先登记期初入库或改选「仅质量扣款/折让」。']);
                    }
                }

                $id = DB::table('return_orders')->insertGetId([
                    'number' => $number,
                    'unit_id' => $unit->id,
                    'billing_entity_id' => $unit->billing_entity_id,
                    'order_id' => $data['order_id'] ?? null,
                    'product_id' => $product?->id,
                    'product_name' => $productName,
                    'measure' => $product?->measure ?? '件',
                    'quantity' => $qty,
                    'amount_cents' => $amountCents,
                    'disposition' => $data['disposition'],
                    'occurred_on' => $data['occurred_on'],
                    'reason' => trim($data['reason']),
                    'token' => $data['token'],
                    'user_id' => $request->user()->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($product && $qty > 0 && $data['disposition'] === 'restock') {
                    $moveToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($data['token'].':restock'), 4));
                    $unitCost = $this->weightedAvgCost($product, $lastMove);
                    Inventory::record([
                        'token' => $moveToken,
                        'kind' => 'return_in',
                        'product_id' => $product->id,
                        'quantity' => number_format($qty / 100, 2, '.', ''),
                        'unit_cost' => number_format($unitCost / 100, 2, '.', ''),
                        'note' => '客户退货回库 '.$number,
                    ], $request->user()->id);
                } elseif ($product && $qty > 0 && $data['disposition'] === 'loss') {
                    $hasLedger = DB::table('stock_movements')->where('product_id', $product->id)->lockForUpdate()->exists();
                    if ($hasLedger) {
                        $moveToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($data['token'].':loss'), 4));
                        Inventory::record([
                            'token' => $moveToken,
                            'kind' => 'return_loss',
                            'product_id' => $product->id,
                            'quantity' => number_format($qty / 100, 2, '.', ''),
                            'note' => '客户退货报损 '.$number,
                        ], $request->user()->id);
                    }
                }

                OperationLog::record($request->user()->id, '登记售后退货单', $number, [
                    '客户' => $unit->name,
                    '商品' => $productName,
                    '金额（分）' => $amountCents,
                    '处理方式' => self::DISPOSITIONS[$data['disposition']] ?? $data['disposition'],
                    '原因' => trim($data['reason']),
                ]);
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if (!DB::table('return_orders')->where('token', $data['token'])->exists()) {
                throw $e;
            }
        }

        return back()->with('message', '售后退货单已登记，已自动冲减客户应收账款。');
    }

    public function void(Request $request, int $id)
    {
        $data = $request->validate(['reason' => 'required|string|max:200']);
        DB::transaction(function () use ($request, $id, $data) {
            $row = DB::table('return_orders')->lockForUpdate()->find($id);
            abort_unless($row, 404);
            if ($row->voided_at) {
                return;
            }
            $subject = $row->billing_entity_id ? 'entity-'.$row->billing_entity_id : 'unit-'.$row->unit_id;
            $period = substr((string) $row->occurred_on, 0, 7);
            if (DB::table('statements')->where(['subject' => $subject, 'period' => $period])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['reason' => '该退货单所在账期已确认对账，无法直接作废。']);
            }
            DB::table('return_orders')->whereId($id)->update([
                'voided_at' => now(),
                'void_reason' => trim($data['reason']),
                'updated_at' => now(),
            ]);
            if ($row->product_id && $row->quantity > 0 && in_array($row->disposition, ['restock', 'loss'], true)) {
                $origToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($row->token.':'.$row->disposition), 4));
                $origMove = DB::table('stock_movements')->where('token', $origToken)->first();
                if ($origMove) {
                    $revToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($row->token.':void'), 4));
                    if (!DB::table('stock_movements')->where('token', $revToken)->exists()) {
                        if ($row->disposition === 'restock') {
                            Inventory::record([
                                'token' => $revToken,
                                'kind' => 'return_out',
                                'product_id' => (int) $row->product_id,
                                'quantity' => number_format($row->quantity / 100, 2, '.', ''),
                                'note' => '作废退货回库冲回 '.$row->number,
                            ], $request->user()->id);
                        } else {
                            $product = DB::table('products')->lockForUpdate()->find((int) $row->product_id);
                            $lastMove = DB::table('stock_movements')->where('product_id', $row->product_id)->latest('id')->lockForUpdate()->first();
                            $unitCost = $origMove->unit_cost_cents !== null
                                ? (int) $origMove->unit_cost_cents
                                : ($product && $lastMove ? $this->weightedAvgCost($product, $lastMove) : 0);
                            Inventory::record([
                                'token' => $revToken,
                                'kind' => 'return_in',
                                'product_id' => (int) $row->product_id,
                                'quantity' => number_format($row->quantity / 100, 2, '.', ''),
                                'unit_cost' => number_format($unitCost / 100, 2, '.', ''),
                                'note' => '作废退货报损冲回 '.$row->number,
                            ], $request->user()->id);
                        }
                    }
                }
            }
            OperationLog::record($request->user()->id, '作废售后退货单', $row->number, [
                '原金额（分）' => $row->amount_cents,
                '原因' => trim($data['reason']),
            ]);
        }, 3);

        return back()->with('message', '售后退货单已作废。');
    }

    private function weightedAvgCost(object $product, object $lastMove): int
    {
        $book = (int) $lastMove->balance;
        if ($book > 0) {
            return Inventory::unitCostCents((int) $lastMove->balance_cents, $book);
        }
        return (int) ($lastMove->unit_cost_cents
            ?? DB::table('stock_movements')
                ->where('product_id', $product->id)
                ->whereNotNull('unit_cost_cents')
                ->latest('id')
                ->value('unit_cost_cents')
            ?? $product->price_cents
            ?? 0);
    }
}
