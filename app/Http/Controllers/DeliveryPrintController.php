<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use App\Services\OrderRecords;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryPrintController
{
    private function selectedOrders(Request $request, array $ids)
    {
        $orders = OrderRecords::visibleTo($request->user())
            ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        abort_unless($orders->count() === count($ids), 404);
        if ($orders->contains('status', 'cancelled')) {
            throw ValidationException::withMessages(['ids' => '所选订单中有已撤销的订单，请返回配送列表重新选择。']);
        }
        return $orders;
    }

    public function preview(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|list|min:1|max:100',
            'ids.*' => 'required|distinct|integer|min:1',
        ]);
        return DB::transaction(function () use ($request, $data) {
            $orders = $this->selectedOrders($request, $data['ids']);
            $lines = DB::table('order_lines')->whereIn('order_id', $data['ids'])
                ->where('requested', '>', 0)->orderBy('id')->get()->groupBy('order_id');
            return view('delivery-print', compact('orders','lines'));
        }, 3);
    }

    public function confirm(Request $request)
    {
        $data = $request->validate([
            'slips' => 'required|array|list|min:1|max:100',
            'slips.*.id' => 'required|integer|distinct|min:1',
            'slips.*.version' => 'required|integer|min:1',
        ]);
        $versions = array_column($data['slips'], 'version', 'id');
        $changed = DB::transaction(function () use ($request, $versions) {
            $orders = $this->selectedOrders($request, array_keys($versions));
            $stale = [];
            foreach ($orders as $order) {
                $printedVersion = (int) $versions[$order->id];
                if ($printedVersion > $order->version) {
                    throw ValidationException::withMessages(['slips' => '打印版本无效，请重新打开打印预览。']);
                }
                if ($printedVersion !== (int) $order->version) {
                    $stale[] = $order->number;
                }
                // An old preview must never overwrite a more recent printed revision.
                if ($printedVersion < (int) $order->last_printed_version) {
                    continue;
                }
                DB::table('orders')->whereId($order->id)->update([
                    'last_printed_at' => now(),
                    'last_printed_version' => $printedVersion,
                ]);
                OperationLog::record($request->user()->id, '确认打印送货单', $order->number, ['版本' => $printedVersion]);
            }
            return $stale;
        }, 3);
        $message = '已登记 '.count($versions).' 张送货单的打印结果。';
        if ($changed) {
            $message .= '以下订单在预览后已变更，请核对最新送货单：'.implode('、', $changed).'。';
        }
        return redirect('/admin/deliveries')->with('message', $message);
    }
}
