@php
use App\Services\OrderRecords;
$labels=['submitted'=>'待配送','dispatching'=>'配送中','delivered'=>'已配送','cancelled'=>'已撤销'];
@endphp
<nav class="order-tabs" aria-label="近期订单状态">@foreach([''=>'全部']+$labels as $key=>$label)<a href="?{{ http_build_query(['days'=>$days,'status'=>$key,'q'=>$keyword]) }}#recent" @if((request('status')??'')===$key) aria-current="page" @endif>{{ $label }}</a>@endforeach</nav>
<div class="table-wrap"><table><thead><tr><th>订单号</th><th>采购单位</th><th>送货日期</th><th>状态</th><th>操作</th></tr></thead><tbody>
@forelse($orders as $order)<tr><td>{{ $order->number }}</td><td>{{ $order->unit_name }}</td><td>{{ $order->delivery_date }}</td><td>{{ $labels[OrderRecords::progress($order)] }}</td><td><a href="/orders/{{ $order->id }}">查看</a></td></tr>@empty<tr><td colspan="5">暂无匹配订单。</td></tr>@endforelse
</tbody></table></div>
