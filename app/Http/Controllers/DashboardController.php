<?php

namespace App\Http\Controllers;

use App\Services\Billing;
use App\Services\OrderRecords;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController
{
    public function index(Request $request)
    {
        $filters = $request->validate(['days'=>'nullable|in:7,30,90','q'=>'nullable|string|max:100','status'=>'nullable|in:submitted,dispatching,delivered,cancelled']);
        $days = (int) ($filters['days'] ?? 30);
        $keyword = $filters['q'] ?? '';
        $orders = OrderRecords::filterProgress(DB::table('orders'),$filters['status'] ?? null)
            ->when($keyword !== '', fn ($q) => $q->where(function ($sub) use ($keyword) {
                \App\Services\Money::whereContains($sub, 'number', $keyword);
                \App\Services\Money::whereContains($sub, 'unit_name', $keyword, 'or');
            }))
            ->latest('id')->limit(8)->get();
        if ($request->headers->get('X-Dashboard-Fragment') === 'recent-orders') {
            return response()->view('portal-pages.recent-orders', compact('orders','days','keyword'))
                ->header('Cache-Control', 'private, no-store')
                ->header('Vary', 'X-Dashboard-Fragment');
        }

        $today = now()->startOfDay();
        $trend = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $trend[$today->copy()->subDays($i)->toDateString()] = [0,0];
        }
        $lines = DB::table('orders as o')->join('order_lines as l','l.order_id','=','o.id')
            ->whereBetween('delivery_date',[array_key_first($trend),$today->toDateString()])
            ->where('status','!=','cancelled')->where('l.requested','>',0)->select('delivery_date','status','o.source_order_id','l.requested','l.actual','l.price_cents')->cursor();
        $missing = false;
        foreach ($lines as $line) {
            $missing = $missing || $line->price_cents === null;
            if ($line->source_order_id === null) {
                $trend[$line->delivery_date][0] += Billing::line($line->price_cents,$line->requested) ?? 0;
            }
            if ($line->status === 'delivered') $trend[$line->delivery_date][1] += Billing::line($line->price_cents,$line->actual) ?? 0;
        }
        $progress = ['submitted'=>0,'dispatching'=>0,'delivered'=>0,'cancelled'=>0];
        foreach (DB::table('orders')->where('delivery_date',$today->toDateString())->cursor() as $order) {
            $progress[OrderRecords::progress($order)]++;
        }
        $prev = ['submitted'=>0,'dispatching'=>0,'delivered'=>0,'cancelled'=>0];
        foreach (DB::table('orders')->where('delivery_date',$today->copy()->subDay()->toDateString())->cursor() as $order) {
            $prev[OrderRecords::progress($order)]++;
        }
        $core = ['采购单位'=>DB::table('units')->count(),'上游供应商'=>DB::table('upstream_suppliers')->count(),
            '在售商品'=>DB::table('products')->where('active',true)->whereNotNull('price_cents')->count(),
            '商品分类'=>DB::table('products')->where('active',true)->distinct()->count('category')];
        $pending = DB::table('orders')->where('status','submitted');
        $latestStockIds = DB::table('stock_movements')->selectRaw('MAX(id)')->groupBy('product_id');
        $latestBalances = DB::table('stock_movements')->whereIn('id', $latestStockIds)->pluck('balance', 'product_id');
        $lowStockCount = 0;
        foreach (DB::table('products')->where('active', true)->where('safety_stock', '>', 0)->get(['id', 'safety_stock']) as $sp) {
            if ((int) ($latestBalances[$sp->id] ?? 0) < (int) $sp->safety_stock) {
                $lowStockCount++;
            }
        }
        $expiryAlertCount = DB::table('delivery_batches as b')
            ->join('order_lines as l', 'l.id', '=', 'b.order_line_id')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('o.status', '!=', 'cancelled')
            ->where('o.delivery_date', '>=', $today->copy()->subDays((int) \App\Services\SystemSettings::get('batch_lookback_days'))->toDateString())
            ->whereNotNull('b.expires_on')
            ->where('b.expires_on', '<=', $today->copy()->addDays(30)->toDateString())
            ->count();
        $tasks = [
            '待安排配送'=>(clone $pending)->whereNull('dispatched_at')->count(),
            '配送中待完成'=>(clone $pending)->whereNotNull('dispatched_at')->count(),
            '待确认对账'=>DB::table('orders')->where('status','delivered')->whereNull('statement_id')->count(),
            '库存低于安全线'=>$lowStockCount,
            '批次临期/已过期'=>$expiryAlertCount,
        ];
        $ranking = DB::table('orders as o')->join('order_lines as l','l.order_id','=','o.id')->where('o.status','!=','cancelled')
            ->whereNull('o.source_order_id')->whereBetween('o.delivery_date',[$today->copy()->subDays(29)->toDateString(),$today->toDateString()])
            ->where('l.requested','>',0)->groupBy('l.product_id','l.name','l.measure')->selectRaw('l.name,l.measure,COUNT(*) as frequency,SUM(l.requested) as quantity')
            ->orderByDesc('quantity')->orderByDesc('frequency')->orderBy('l.name')->limit(5)->get();
        return view('portal',compact('trend','progress','prev','core','tasks','ranking','orders','days','missing','keyword')+['page'=>'dashboard']);
    }
}
