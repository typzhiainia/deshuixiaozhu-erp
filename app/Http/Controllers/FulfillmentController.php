<?php

namespace App\Http\Controllers;

use App\Services\Inventory;
use App\Services\OperationLog;
use App\Services\OrderRecords;
use App\Services\Quantity;
use App\Services\SupplementOrders;
use App\Services\SystemSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FulfillmentController
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => 'nullable|in:submitted,dispatching,delivered,cancelled',
            'day' => 'nullable|date_format:Y-m-d',
            'unit_id' => 'nullable|integer|min:1',
            'site' => 'nullable|string|max:100',
            'fulfillment' => ['nullable', Rule::in(array_keys(SystemSettings::FULFILLMENT_METHODS))],
            'settlement' => 'nullable|in:pending',
            'supplements' => 'nullable|in:1',
        ]);
        $selectedStatus = $data['status'] ?? null;
        $day = $data['day'] ?? null;
        $visible = OrderRecords::visibleTo($request->user());
        $units = (clone $visible)->join('units', 'units.id', '=', 'orders.unit_id')
            ->distinct()->orderBy('units.name')->pluck('units.name', 'units.id');
        $sites = (clone $visible)->when($data['unit_id'] ?? null, fn ($q, $id) => $q->where('unit_id', $id))
            ->whereNotNull('delivery_site_name')->distinct()->orderBy('delivery_site_name')->pluck('delivery_site_name');
        $orders = OrderRecords::filterProgress($visible, $selectedStatus)
            ->leftJoin('users as d', 'd.id', '=', 'orders.assigned_driver_id')
            ->when($data['unit_id'] ?? null, fn ($q, $id) => $q->where('orders.unit_id', $id))
            ->when(isset($data['site']), fn ($q) => $q->where('orders.delivery_site_name', $data['site']))
            ->when($data['fulfillment'] ?? null, fn ($q, $m) => $q->where('orders.fulfillment_method', $m))
            ->when(!empty($data['supplements']), fn ($query) => $query->whereNotNull('orders.source_order_id'))
            ->when(($data['settlement'] ?? null) === 'pending', fn ($query) => $query->where('orders.status', 'delivered')->whereNull('orders.statement_id'))
            ->when($day, fn ($query) => $query->where('orders.delivery_date', $day))
            ->select('orders.*', 'd.name as driver_name')
            ->latest('orders.delivery_date')->latest('orders.id')->paginate(20)->withQueryString();
        $drivers = $request->user()->role === 'admin'
            ? DB::table('users')->where('role', 'driver')->where('active', true)->orderBy('name')->get(['id', 'name'])
            : collect();

        return view('portal', compact('orders', 'selectedStatus', 'day', 'units', 'sites', 'drivers') + ['page' => 'deliveries']);
    }

    public function batchDispatch(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|list|min:1|max:100',
            'ids.*' => 'required|distinct|integer|min:1',
        ]);
        [$dispatchedCount, $skippedCount] = DB::transaction(function () use ($request, $data) {
            $orders = OrderRecords::visibleTo($request->user())
                ->whereIn('id', $data['ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            abort_unless($orders->count() === count($data['ids']), 404);
            $timestamp = now();
            $dispatched = 0;
            $skipped = 0;
            foreach ($orders as $order) {
                if ($order->status !== 'submitted' || $order->dispatched_at !== null) {
                    $skipped++;
                    continue;
                }
                DB::table('orders')->whereId($order->id)->update([
                    'dispatched_at' => $timestamp,
                    'version' => $order->version + 1,
                    'updated_at' => $timestamp,
                ]);
                OperationLog::record($request->user()->id, '批量开始发货配送', $order->number, [
                    '交付方式' => SystemSettings::FULFILLMENT_METHODS[$order->fulfillment_method ?? 'delivery'] ?? '配送',
                    '时间' => $timestamp->toDateTimeString(),
                ]);
                $dispatched++;
            }
            return [$dispatched, $skipped];
        }, 3);

        $msg = "已批量标记 {$dispatchedCount} 张订单开始发货/配送。";
        if ($skippedCount > 0) {
            $msg .= "（另有 {$skippedCount} 张已发车或已完成订单自动跳过）";
        }
        return back()->with('message', $msg);
    }

    public function dispatch(Request $request, int $id)
    {
        $data = $request->validate([
            'version' => 'required|integer|min:1',
            'fulfillment_method' => ['nullable', Rule::in(array_keys(SystemSettings::FULFILLMENT_METHODS))],
            'carrier' => 'nullable|string|max:60',
            'tracking_number' => 'nullable|string|max:80',
        ]);
        DB::transaction(function () use ($request, $id, $data) {
            $order = OrderRecords::findFor($request->user(), $id, true);
            if ($order->statement_id || $order->status === 'cancelled' || (int) $order->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['order' => '订单状态或内容已变更，请刷新页面后重试。']);
            }
            if (!in_array($order->status, ['submitted', 'delivered'], true)) {
                throw ValidationException::withMessages(['order' => '订单状态或内容已变更，请刷新页面后重试。']);
            }

            $method = $data['fulfillment_method'] ?? ($order->fulfillment_method ?? 'delivery');
            $carrier = isset($data['carrier']) && trim($data['carrier']) !== '' ? trim($data['carrier']) : null;
            $tracking = isset($data['tracking_number']) && trim($data['tracking_number']) !== '' ? trim($data['tracking_number']) : null;

            $timestamp = now();
            $updates = [
                'fulfillment_method' => $method,
                'carrier' => $carrier,
                'tracking_number' => $tracking,
                'version' => $order->version + 1,
                'updated_at' => $timestamp,
            ];
            // 只有尚未发货的已提交订单才写入发货时间；已交付订单仅允许更正物流信息。
            $firstDispatch = !$order->dispatched_at && $order->status === 'submitted';
            if ($firstDispatch) {
                $updates['dispatched_at'] = $timestamp;
            }
            DB::table('orders')->whereId($id)->update($updates);
            OperationLog::record($request->user()->id, $firstDispatch ? '开始发货配送' : '更新发货与物流信息', $order->number, [
                '交付方式' => SystemSettings::FULFILLMENT_METHODS[$method] ?? $method,
                '物流承运商' => $carrier,
                '运单号' => $tracking,
                '时间' => $timestamp->toDateTimeString(),
            ]);
        }, 3);

        return back()->with('message', '发货与配送状态已更新。');
    }

    public function deliver(Request $request, int $id)
    {
        $data = $request->validate([
            'version' => 'required|integer|min:1',
            'reason' => 'nullable|string|max:200',
            'shortages' => 'nullable|array|max:500',
            'shortages.*' => 'nullable|in:close,resend',
            'fulfillment_method' => ['nullable', Rule::in(array_keys(SystemSettings::FULFILLMENT_METHODS))],
            'carrier' => 'nullable|string|max:60',
            'tracking_number' => 'nullable|string|max:80',
        ]);
        $items = Quantity::fromRequest($request);
        $uncosted = [];
        DB::transaction(function () use ($request, $id, $data, $items, &$uncosted) {
            $peek = OrderRecords::visibleTo($request->user())->where('id', $id)->first(['unit_id', 'billing_entity_id']);
            abort_unless($peek, 404);
            DB::table($peek->billing_entity_id ? 'billing_entities' : 'units')
                ->lockForUpdate()->find($peek->billing_entity_id ?: $peek->unit_id);
            $order = OrderRecords::findFor($request->user(), $id, true);
            $correcting = $order->status === 'delivered';
            if ($correcting) {
                if ($order->statement_id || (int) $order->version !== (int) $data['version'] || empty($data['reason'])) {
                    throw ValidationException::withMessages(['reason' => '请刷新页面并填写更正原因。已确认对账的订单须先重新打开账期。']);
                }
            } else {
                OrderRecords::requireSubmittedVersion($order, $data['version']);
            }
            $lines = DB::table('order_lines')->where('order_id', $id)->where('requested', '>', 0)->orderBy('product_id')->get();
            $batchTotals = DB::table('delivery_batches')->whereIn('order_line_id', $lines->pluck('id'))
                ->groupBy('order_line_id')->selectRaw('order_line_id, SUM(quantity) AS total')->pluck('total', 'order_line_id');
            $changes = [];
            $remaining = [];
            foreach ($lines as $line) {
                if (!array_key_exists($line->id, $items)) throw ValidationException::withMessages(['items' => '请填写每项实送数量，缺货填 0。']);
                $actual = $items[$line->id];
                if (($line->trace_required || $batchTotals->has($line->id)) && (int) ($batchTotals[$line->id] ?? 0) !== $actual) {
                    throw ValidationException::withMessages(['items' => $line->name.'的批次数量合计须与实送数量一致。']);
                }
                $action = null;
                if ($order->source_order_id && $actual > $line->requested) {
                    throw ValidationException::withMessages(['items' => $line->name.'的实送数量超过了待补数量。']);
                }
                if ($actual < $line->requested) {
                    $action = $data['shortages'][$line->id] ?? null;
                    if (!$action) {
                        throw ValidationException::withMessages(['shortages' => $line->name.'少送，请选择本单结清或安排补发。']);
                    }
                    if ($action === 'resend') {
                        $remaining[$line->product_id] = $line->requested - $actual;
                    }
                }
                $costed = Inventory::deliver($line, $actual, $request->user()->id, $correcting);
                if (!$costed) {
                    $uncosted[] = $line->name;
                }
                $changes[] = ['差异处理' => $action, '商品' => $line->name, '订单行' => $line->id, '原实送' => $line->actual, '新实送' => $actual,
                    '出库成本' => $costed ? '已核算' : '未建账（待补录）'];
                DB::table('order_lines')->where('id', $line->id)->update(['actual' => $actual, 'shortage_action' => $action]);
            }

            $orderUpdates = [
                'status' => 'delivered',
                'delivered_at' => $order->delivered_at ?? ($correcting ? null : now()),
                'version' => $order->version + 1,
                'updated_at' => now(),
            ];
            if (isset($data['fulfillment_method'])) {
                $orderUpdates['fulfillment_method'] = $data['fulfillment_method'];
            }
            if (array_key_exists('carrier', $data)) {
                $orderUpdates['carrier'] = trim((string) $data['carrier']) !== '' ? trim((string) $data['carrier']) : null;
            }
            if (array_key_exists('tracking_number', $data)) {
                $orderUpdates['tracking_number'] = trim((string) $data['tracking_number']) !== '' ? trim((string) $data['tracking_number']) : null;
            }

            SupplementOrders::sync($order, $lines, $remaining, $request->user()->id);
            DB::table('orders')->whereId($id)->update($orderUpdates);
            $log = ['数量（百分之一计量单位）' => $changes, '原因' => $data['reason'] ?? ''];
            if ($uncosted) {
                $log['未建账出库（成本待补录）'] = array_values(array_unique($uncosted));
            }
            OperationLog::record($request->user()->id, $correcting ? '更正实送数量' : '登记实送数量', $order->number, $log);
        }, 3);
        $message = '实送数量已保存。';
        if ($uncosted) {
            $message .= ' 注意：'.implode('、', array_unique($uncosted)).' 未建库存账，出库成本待补录。';
        }
        return redirect('/orders/'.$id)->with('message', $message);
    }

    public function uploadPod(Request $request, int $id)
    {
        $request->validate([
            'photo' => 'required|image|mimes:jpg,jpeg,png,webp|max:4096',
        ]);
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $file = $request->file('photo');
        $newPath = $file->storeAs('pod-photos', \Illuminate\Support\Str::uuid().'.'.$file->extension(), 'local');
        if (!$newPath) {
            throw ValidationException::withMessages(['photo' => '签收照片保存失败，请重试。']);
        }
        $previous = null;
        try {
            DB::transaction(function () use ($request, $id, $newPath, &$previous) {
                $order = OrderRecords::findFor($request->user(), $id, true);
                if ($order->status === 'cancelled') {
                    throw ValidationException::withMessages(['photo' => '已撤销订单不可上传签收照片。']);
                }
                $previous = $order->pod_photo ?? null;
                DB::table('orders')->whereId($id)->update([
                    'pod_photo' => $newPath,
                    'pod_uploaded_at' => now(),
                    'updated_at' => now(),
                ]);
                OperationLog::record($request->user()->id, '上传送货签收照片', $order->number, [
                    '替换原照片' => $previous !== null,
                ]);
            }, 3);
        } catch (\Throwable $e) {
            $disk->delete($newPath);
            throw $e;
        }
        if ($previous && str_starts_with($previous, 'pod-photos/')) {
            $disk->delete($previous);
        }

        return back()->with('message', '送货签收照片已上传留存。');
    }

    public function showPod(Request $request, int $id)
    {
        $order = OrderRecords::findFor($request->user(), $id, false);
        abort_unless(!empty($order->pod_photo) && str_starts_with($order->pod_photo, 'pod-photos/'), 404);
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        abort_unless($disk->exists($order->pod_photo), 404);
        $ext = strtolower(pathinfo($order->pod_photo, PATHINFO_EXTENSION));
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

        return $disk->response($order->pod_photo, null, [
            'Content-Type' => $types[$ext] ?? 'application/octet-stream',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function priceLegacyLine(Request $request, int $id, int $line)
    {
        $data = $request->validate(['price' => 'required', 'reason' => 'required|string|max:200']);
        $price = \App\Services\Money::parse($data['price'], 'price', '补录单价');
        DB::transaction(function () use ($request, $id, $line, $data, $price) {
            $order = OrderRecords::findFor($request->user(), $id, true);
            $item = DB::table('order_lines')->where('order_id', $id)->find($line);
            abort_unless($item, 404);
            if ($order->statement_id || $order->status === 'cancelled' || $item->price_cents !== null) {
                throw ValidationException::withMessages(['price' => '仅未撤销、未确认对账的历史待定价商品可补录原单价。']);
            }
            DB::table('order_lines')->whereId($line)->update(['price_cents' => $price]);
            OperationLog::record($request->user()->id, '补录历史订单单价', $order->number,
                ['订单行' => $line, '商品' => $item->name, '原单价（分）' => null, '补录单价（分）' => $price, '依据' => $data['reason']]);
        }, 3);
        return back()->with('message', '历史订单原单价已补录。');
    }
}
