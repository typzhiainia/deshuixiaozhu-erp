<div class="page-head"><div><h1>{{ $titles[$page] }}</h1><p>按账期或完整票号查询已归档的电子发票。</p></div>
@if($canSeePrices)<a class="button" href="/admin/accounts?period={{ request('period') ?: now()->format('Y-m') }}">去月度对账单开票</a>@endif</div>
<form class="filter" method="get"><label>归属月份<input name="period" type="month" value="{{ request('period') }}"></label>
<label>发票号码<input name="number" maxlength="80" value="{{ request('number') }}"></label>
<button class="primary">查询</button><a href="/invoices">重置</a></form>
<section class="panel"><h2>电子发票</h2><div class="table-wrap"><table><thead><tr><th>发票号码</th><th>结算单位 / 主体</th><th>账期</th><th>票面金额</th><th>关联业务</th><th>附件</th></tr></thead><tbody>
@forelse($invoices as $i)
<tr><td>{{ $i->number }}</td><td>{{ $i->unit_name }}</td><td>{{ $i->period }}</td>
<td>{{ $i->amount_cents === null ? '历史未登记' : \App\Services\Billing::show($i->amount_cents) }}</td>
<td>@if($i->source==='statement')
    @if($canSeePrices)<a href="/admin/statements/{{ $i->subject }}?period={{ $i->period }}">查看对账单及订单</a>@else 月度统一发票 @endif
@else
    @forelse($invoiceOrders[$i->id]??[] as $linked)
        @if($canSeePrices)<a href="/orders/{{ $linked->order_id }}">{{ $linked->number }}</a>@else {{ $linked->number }} @endif<br>
    @empty 历史归档 @endforelse
@endif</td><td><a href="/invoices/{{ $i->source==='statement'?'statements/':'' }}{{ $i->id }}/download">下载 PDF</a></td></tr>
@empty<tr><td colspan="6">当前条件下暂无已归档发票。</td></tr>@endforelse
</tbody></table></div>@include('pagination',['pager'=>$invoices])</section>
