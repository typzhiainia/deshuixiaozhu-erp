<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use App\Services\OrderRecords;
use App\Services\Pricing;
use App\Services\ProductOrder;
use App\Services\Quantity;
use App\Services\Schedule;
use App\Services\SystemSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderController
{
    public function submit(Request $request)
    {
        $data = $request->validate([
            'delivery_date' => 'required|date_format:Y-m-d',
            'token' => 'required|uuid',
            'note' => 'nullable|string|max:500',
            'site_id' => 'nullable|integer',
            'fulfillment_method' => ['nullable', Rule::in(array_keys(SystemSettings::FULFILLMENT_METHODS))],
        ]);
        $items = array_filter(Quantity::fromRequest($request));
        $user = $request->user();
        $method = $data['fulfillment_method'] ?? (string) SystemSettings::get('default_fulfillment');
        $id = $this->placeOrder(
            (int) $user->unit_id,
            $user->id,
            $data['delivery_date'],
            Schedule::firstDay(),
            $data['token'],
            isset($data['site_id']) ? (int) $data['site_id'] : null,
            $method,
            $data['note'] ?? '',
            $items,
            '提交订货单'
        );
        return redirect('/orders/'.$id)->with('message', '订货单已提交。');
    }

    public function adminCreate(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'nullable|integer|exists:units,id',
            'delivery_date' => 'nullable|date_format:Y-m-d',
        ]);
        $units = DB::table('units')->orderBy('name')->get();
        $selectedUnit = isset($data['unit_id'])
            ? $units->firstWhere('id', (int) $data['unit_id'])
            : $units->first();
        $selectedUnitId = (int) ($selectedUnit->id ?? 0);
        $discountBp = (int) ($selectedUnit->discount_bp ?? 10000);
        $day = $data['delivery_date'] ?? Schedule::firstDay();
        $sites = $selectedUnitId
            ? DB::table('delivery_sites')->where('unit_id', $selectedUnitId)->where('active', true)->orderBy('id')->get()
            : collect();
        $prices = $selectedUnitId
            ? Pricing::contractsForUnit($selectedUnitId, $day)
            : collect();
        $products = ProductOrder::apply(DB::table('products')->where('active', true))->get()->map(function ($product) use ($prices, $discountBp) {
            $contractPrice = $prices->has($product->id) ? (int) $prices->get($product->id)->price_cents : null;
            $product->effective_price_cents = Pricing::resolve(
                $product->price_cents === null ? null : (int) $product->price_cents,
                $contractPrice,
                $discountBp
            );
            return $product;
        })->filter(fn ($product) => $product->effective_price_cents !== null)->values();

        $historyPrices = [];
        if ($selectedUnitId) {
            $deliveredLines = DB::table('order_lines as l')
                ->join('orders as o', 'o.id', '=', 'l.order_id')
                ->where('o.unit_id', $selectedUnitId)
                ->where('o.status', 'delivered')
                ->where('o.delivery_date', '>=', now()->subDays(180)->toDateString())
                ->where('l.actual', '>', 0)
                ->whereNotNull('l.price_cents')
                ->orderByDesc('o.delivery_date')
                ->orderByDesc('l.id')
                ->select('l.product_id', 'l.price_cents', 'o.delivery_date')
                ->cursor();
            foreach ($deliveredLines as $hl) {
                $pid = (int) $hl->product_id;
                $pCents = (int) $hl->price_cents;
                if (!isset($historyPrices[$pid])) {
                    $historyPrices[$pid] = [
                        'last_cents' => $pCents,
                        'last_date' => (string) $hl->delivery_date,
                        'min_cents' => $pCents,
                    ];
                } elseif ($pCents < $historyPrices[$pid]['min_cents']) {
                    $historyPrices[$pid]['min_cents'] = $pCents;
                }
            }
        }

        $creditWarning = $selectedUnitId ? \App\Services\CreditCheck::forUnit($selectedUnitId) : null;

        return view('portal', [
            'page' => 'admin-order',
            'units' => $units,
            'selectedUnit' => $selectedUnit,
            'selectedUnitId' => $selectedUnitId,
            'day' => $day,
            'minDay' => now()->toDateString(),
            'maxDay' => now()->addDays(60)->toDateString(),
            'sites' => $sites,
            'products' => $products,
            'historyPrices' => $historyPrices,
            'creditWarning' => $creditWarning,
            'defaultFulfillment' => (string) SystemSettings::get('default_fulfillment'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function parseOrderText(Request $request)
    {
        $data = $request->validate(['text' => 'required|string|max:5000']);
        $products = DB::table('products')->where('active', true)->get(['id', 'sku', 'barcode', 'name', 'measure']);
        return response()->json(\App\Services\OrderTextParser::parse($data['text'], $products));
    }

    public function adminSubmit(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'required|integer|exists:units,id',
            'delivery_date' => 'required|date_format:Y-m-d',
            'token' => 'required|uuid',
            'note' => 'nullable|string|max:500',
            'site_id' => 'nullable|integer',
            'fulfillment_method' => ['nullable', Rule::in(array_keys(SystemSettings::FULFILLMENT_METHODS))],
        ]);
        $items = array_filter(Quantity::fromRequest($request));
        $method = $data['fulfillment_method'] ?? (string) SystemSettings::get('default_fulfillment');
        $id = $this->placeOrder(
            (int) $data['unit_id'],
            $request->user()->id,
            $data['delivery_date'],
            now()->toDateString(),
            $data['token'],
            isset($data['site_id']) ? (int) $data['site_id'] : null,
            $method,
            $data['note'] ?? '',
            $items,
            '代客提交订货单'
        );

        return redirect('/orders/'.$id)->with('message', '代客订货单已提交。');
    }

    public function adminCancel(Request $request, int $id)
    {
        $data = $request->validate(['version' => 'required|integer|min:1', 'reason' => 'required|string|max:200']);
        DB::transaction(function () use ($request, $id, $data) {
            $order = OrderRecords::findFor($request->user(), $id, true);
            OrderRecords::requireSubmittedVersion($order, $data['version']);
            if ($order->source_order_id) {
                throw ValidationException::withMessages(['order' => '补送数量由原单的实送差额生成，请在原单更正。']);
            }
            if (DB::table('delivery_batches')->whereIn('order_line_id', DB::table('order_lines')->where('order_id', $id)->select('id'))->exists()) {
                throw ValidationException::withMessages(['order' => '订单已登记配送批次，请先撤销批次后再撤销订单。']);
            }
            DB::table('orders')->whereId($id)->update([
                'status' => 'cancelled',
                'version' => $order->version + 1,
                'updated_at' => now(),
            ]);
            OperationLog::record($request->user()->id, '后台撤销订货单', $order->number, [
                '原版本' => $order->version, '新版本' => $order->version + 1, '原因' => $data['reason'],
            ]);
        }, 3);

        return back()->with('message', '订单已撤销。');
    }

    private function placeOrder(int $unitId, int $actorId, string $day, string $minDay, string $token, ?int $siteId, string $fulfillmentMethod, string $note, array $items, string $action): int
    {
        return DB::transaction(function () use ($unitId, $actorId, $day, $minDay, $token, $siteId, $fulfillmentMethod, $note, $items, $action) {
            $unit = DB::table('units')->lockForUpdate()->find($unitId);
            abort_unless($unit, 403);
            $prior = DB::table('orders')->where(['unit_id' => $unit->id, 'submit_token' => $token])->first();
            if ($prior) return $prior->id;
            if ($day < $minDay || $day > now()->addDays(60)->toDateString()) {
                throw ValidationException::withMessages(['delivery_date' => '请选择可订范围内的送货日期。']);
            }
            $site = null;
            if ($siteId) {
                $site = DB::table('delivery_sites')->where('unit_id', $unit->id)->where('active', true)->find($siteId);
                if (!$site) throw ValidationException::withMessages(['site_id' => '请选择本单位启用的收货点。']);
            }
            if ($unit->billing_entity_id) DB::table('billing_entities')->lockForUpdate()->find($unit->billing_entity_id);
            $subject = $unit->billing_entity_id ? 'entity-'.$unit->billing_entity_id : 'unit-'.$unit->id;
            if (DB::table('statements')->where(['subject' => $subject, 'period' => substr($day, 0, 7)])->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['delivery_date' => '该送货月份已确认对账，请选择其他日期或联系供货方。']);
            }
            $prices = Pricing::contractsForUnit((int) $unit->id, $day, array_keys($items));
            $discountBp = (int) ($unit->discount_bp ?? 10000);
            $products = DB::table('products')->whereIn('id', array_keys($items))->where('active', true)->get();
            if (!$items || $products->count() !== count($items)) {
                throw ValidationException::withMessages(['items' => '请至少选择一种可订商品，下架商品需清除。']);
            }
            $resolvedPrices = [];
            foreach ($products as $p) {
                $contractPrice = $prices->has($p->id) ? (int) $prices->get($p->id)->price_cents : null;
                $effective = Pricing::resolve(
                    $p->price_cents === null ? null : (int) $p->price_cents,
                    $contractPrice,
                    $discountBp
                );
                if ($effective === null) {
                    throw ValidationException::withMessages(['items' => '部分商品暂不可订，请刷新商品目录后重新选择。']);
                }
                $resolvedPrices[$p->id] = $effective;
            }
            $number = 'CG'.now()->format('ymd').strtoupper(Str::random(12));
            $id = DB::table('orders')->insertGetId([
                'unit_id' => $unit->id,
                'user_id' => $actorId,
                'submit_token' => $token,
                'number' => $number,
                'delivery_date' => $day,
                'cutoff_at' => Schedule::cutoff($day)->toDateTimeString(),
                'fulfillment_method' => $fulfillmentMethod,
                'unit_name' => $unit->name,
                'contact' => $site->contact ?? $unit->contact,
                'phone' => $site->phone ?? $unit->phone,
                'address' => $site->address ?? $unit->address,
                'delivery_site_name' => $site->name ?? null,
                'billing_entity_id' => $unit->billing_entity_id,
                'note' => $note,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            foreach ($products as $p) {
                DB::table('order_lines')->insert([
                    'order_id' => $id,
                    'product_id' => $p->id,
                    'sku' => $p->sku ?? null,
                    'name' => $p->name,
                    'price_cents' => $resolvedPrices[$p->id],
                    'tax_rate_bp' => (int) ($p->tax_rate_bp ?? 0),
                    'trace_required' => $p->trace_required,
                    'expiry_required' => (bool) ($p->expiry_required ?? false),
                    'spec' => $p->spec,
                    'measure' => $p->measure,
                    'requested' => $items[$p->id],
                ]);
            }
            OperationLog::record($actorId, $action, $number, [
                '采购单位' => $unit->name,
                '送货日期' => $day,
                '交付方式' => SystemSettings::FULFILLMENT_METHODS[$fulfillmentMethod] ?? $fulfillmentMethod,
                '商品数量（百分之一计量单位）' => $items,
            ]);
            return $id;
        }, 3);
    }

    public function orders(Request $request)
    {
        $data = $request->validate(['status' => 'nullable|in:submitted,dispatching,delivered,cancelled']);
        $selectedStatus = $data['status'] ?? null;
        $orders = OrderRecords::filterProgress(OrderRecords::visibleTo($request->user()), $selectedStatus)
            ->latest('id')->paginate(20)->withQueryString();

        return view('portal', compact('orders', 'selectedStatus') + ['page' => 'orders']);
    }

    public function detail(Request $request, int $id)
    {
        $order = OrderRecords::findFor($request->user(), $id);
        $lines = DB::table('order_lines')->where('order_id', $id)->orderBy('id')->get();
        $invoices = $request->user()->canReadInvoices() ? DB::table('invoices')->join('invoice_orders', 'invoice_orders.invoice_id', '=', 'invoices.id')
            ->where('invoice_orders.order_id', $id)->where('invoices.unit_id', $order->unit_id)->get(['invoices.*']) : collect();
        $statementInvoice = $request->user()->canReadInvoices() && $order->statement_id
            ? DB::table('statements')->whereId($order->statement_id)->whereNotNull('invoice_path')->first(['id', 'invoice_number']) : null;
        $drivers = $request->user()->role === 'admin' ? DB::table('users')->where('role', 'driver')->where('active', true)->orderBy('name')->get(['id', 'name']) : collect();
        $batches = $request->user()->canFulfill()
            ? DB::table('delivery_batches')->whereIn('order_line_id', $lines->pluck('id'))->orderBy('id')->get()
            : collect();
        $visible = OrderRecords::visibleTo($request->user());
        $sourceOrder = $order->source_order_id ? (clone $visible)->find($order->source_order_id) : null;
        $supplementOrder = $visible->where('source_order_id', $id)->first();
        $showBuyerPrices = (bool) SystemSettings::get('show_buyer_prices');

        return view('portal', compact('sourceOrder', 'supplementOrder', 'order', 'lines', 'invoices', 'batches', 'drivers', 'statementInvoice', 'showBuyerPrices') + ['page' => 'detail']);
    }

    public function change(Request $request, int $id) { return $this->revise($request, $id, false); }

    public function cancel(Request $request, int $id) { return $this->revise($request, $id, true); }

    private function revise(Request $request, int $id, bool $cancel)
    {
        $data = $request->validate([
            'version' => 'required|integer|min:1',
            'note' => 'nullable|string|max:500',
            'fulfillment_method' => ['nullable', Rule::in(array_keys(SystemSettings::FULFILLMENT_METHODS))],
        ]);
        $items = $cancel ? [] : Quantity::fromRequest($request);
        DB::transaction(function () use ($request, $id, $cancel, $data, $items) {
            $order = OrderRecords::findFor($request->user(), $id, true);
            OrderRecords::requireSubmittedVersion($order, $data['version']);
            if ($order->source_order_id) {
                throw ValidationException::withMessages(['order' => '补送数量由原单的实送差额生成，请联系供货方调整。']);
            }
            if ($order->dispatched_at) {
                throw ValidationException::withMessages(['order' => '订单已进入发货/配送环节，请联系供货方处理。']);
            }
            if (DB::table('delivery_batches')->whereIn('order_line_id', DB::table('order_lines')->where('order_id', $id)->select('id'))->exists()) {
                throw ValidationException::withMessages(['order' => '订单已登记配送批次，请联系供货方处理。']);
            }
            Schedule::requireOpen($order->cutoff_at);
            $changes = ['原版本' => $order->version, '新版本' => $order->version + 1];
            $nextMethod = $cancel ? ($order->fulfillment_method ?? 'delivery') : ($data['fulfillment_method'] ?? ($order->fulfillment_method ?? 'delivery'));
            if (!$cancel) {
                $lines = DB::table('order_lines')->where('order_id', $id)->get();
                if (array_diff(array_keys($items), $lines->pluck('id')->all())) {
                    throw ValidationException::withMessages(['items' => '商品与当前订单不符，请刷新后重试。']);
                }
                $changes['备注变更'] = $order->note !== ($data['note'] ?? '');
                if ($nextMethod !== ($order->fulfillment_method ?? 'delivery')) {
                    $changes['交付方式'] = $nextMethod;
                }
                $total = $lines->sum(fn ($line) => $items[$line->id] ?? $line->requested);
                if (!$total) throw ValidationException::withMessages(['items' => '请保留至少一种商品，或使用撤单。']);
                foreach ($lines as $line) {
                    $next = $items[$line->id] ?? $line->requested;
                    if ($next === (int) $line->requested) continue;
                    $changes['数量（百分之一计量单位）'][] = [
                        '商品ID' => $line->product_id, '原数量' => $line->requested, '新数量' => $next,
                    ];
                    DB::table('order_lines')->where('id', $line->id)->update(['requested' => $next]);
                }
            }
            DB::table('orders')->whereId($id)->update([
                'status' => $cancel ? 'cancelled' : 'submitted',
                'fulfillment_method' => $nextMethod,
                'version' => $order->version + 1,
                'updated_at' => now(),
                'note' => $cancel ? $order->note : ($data['note'] ?? ''),
            ]);
            OperationLog::record($request->user()->id, $cancel ? '撤销订货单' : '修改订货单', $order->number, $changes);
        }, 3);
        return redirect('/orders/'.$id)->with('message', $cancel ? '订货单已撤销。' : '订货数量已更新。');
    }
}
