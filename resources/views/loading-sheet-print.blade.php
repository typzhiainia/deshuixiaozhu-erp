@php
use App\Services\Quantity;
$brandName = \App\Services\SystemSettings::get('company_name') ?: config('app.name');
$byRoute = $orders->groupBy(fn ($o) => $o->route_name !== '' ? $o->route_name : '未分配路线');
@endphp
<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">
<title>司机装车核对单 · {{ $day }} · {{ $brandName }}</title>
<link rel="stylesheet" href="/assets/delivery-print.css?v=2" media="print">
<script src="/assets/app.js?v=27" defer></script>
<style>
body{font:14px/1.5 system-ui,-apple-system,sans-serif;margin:20px auto;max-width:1000px;padding:0 16px;color:#16241c}
.toolbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 14px;background:#f3f8f5;border:1px solid #cce0d3;border-radius:10px;margin-bottom:18px}
.toolbar a,.toolbar button,.toolbar select{padding:6px 12px;border-radius:7px;border:1px solid #b5c9bc;background:#fff;color:#16241c;text-decoration:none;cursor:pointer;font-size:13.5px}
.toolbar button.primary{background:#0c8a44;border-color:#0c8a44;color:#fff;font-weight:600}
.route-block{margin-bottom:24px;border:1px solid #9ab0a2;border-radius:8px;padding:18px;break-inside:avoid}
.route-head{display:flex;justify-content:space-between;align-items:center;border-bottom:2px solid #16241c;padding-bottom:8px;margin-bottom:12px}
table{width:100%;border-collapse:collapse;font-size:13px}
th,td{border:1px solid #b5c9bc;padding:6px 8px;text-align:left;vertical-align:top}
th{background:#f5f9f6}
@media screen{.table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch}}
@media print{.toolbar{display:none}.route-block{border:none;padding:0}}
</style></head><body>
<div class="toolbar">
    <a href="/admin/deliveries?day={{ $day }}">← 返回配送管理</a>
    <form method="get" action="/admin/deliveries/loading-sheet" style="display:flex;gap:8px;align-items:center">
        <input type="date" name="day" value="{{ $day }}">
        <select name="route">
            <option value="">全部路线</option>
            @foreach($routes as $rt)
                <option value="{{ $rt }}" @selected($route === $rt)>{{ $rt }}</option>
            @endforeach
        </select>
        <button>切换</button>
    </form>
    <button type="button" class="primary" data-print>打印装车核对单</button>
</div>

@forelse($byRoute as $routeName => $routeOrders)
<article class="route-block">
    <header class="route-head">
        <div><h2 style="margin:0">{{ $brandName }} · 装车核对单（{{ $routeName }}）</h2><small>交付日期：{{ $day }}</small></div>
        <div>共 <strong>{{ $routeOrders->count() }}</strong> 单</div>
    </header>
    <div class="table-wrap"><table>
        <thead><tr><th style="width:42px">顺序</th><th>客户 / 收货点</th><th>订单号 / 司机</th><th>装车商品明细</th><th style="width:52px">已装</th></tr></thead>
        <tbody>
        @foreach($routeOrders as $o)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td><strong>{{ $o->unit_name }}</strong>@if($o->delivery_site_name)<br><small>{{ $o->delivery_site_name }}</small>@endif<br><small style="color:#52675b">{{ $o->address }}</small></td>
                <td>{{ $o->number }}<br><small>{{ $o->driver_name ?: '未指派' }}</small></td>
                <td>
                    @foreach($lines->get($o->id, []) as $l)
                        <span style="display:inline-block;margin:1px 10px 1px 0">□ {{ $l->name }} <strong>{{ Quantity::show($l->requested) }}{{ $l->measure }}</strong></span>
                    @endforeach
                </td>
                <td style="text-align:center">□</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    <p style="margin:14px 0 0;font-size:13px">装车核对人：______________　　司机签收：______________　　发车时间：______________</p>
</article>
@empty
<p style="text-align:center;padding:40px 0;color:#52675b">{{ $day }} 暂无待发车的配送订单。</p>
@endforelse
</body></html>
