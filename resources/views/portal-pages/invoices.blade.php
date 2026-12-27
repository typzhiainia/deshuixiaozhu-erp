<div data-pjax-zone="invoices">
<div class="page-head">
    <div>
        <h1>{{ $titles[$page] }}</h1>
        <p>按账期或完整/部分票号查询已归档的电子发票。</p>
    </div>
    @if($canSeePrices)
        <div class="page-head-actions">
            <a class="primary button" href="/admin/accounts?period={{ request('period') ?: now()->format('Y-m') }}">去月度对账单开票</a>
        </div>
    @endif
</div>

@if(auth()->user()?->role === 'unit_finance')
<section class="panel">
    @php $month = request('period') ?: now()->format('Y-m'); @endphp
    <header class="panel-head-row">
        <div>
            <h2>{{ $month }} 本单位对账入口</h2>
            <p class="panel-sub">查看独立结算或合并结算主体的当月对账明细。</p>
        </div>
    </header>
    <div class="entity-chips">
        <a class="entity-chip" href="/admin/statements/unit-{{ auth()->user()->unit_id }}?period={{ $month }}">独立结算订单</a>
        @foreach($unitEntities as $entity)
            <a class="entity-chip" href="/admin/statements/entity-{{ $entity->id }}?period={{ $month }}">{{ $entity->name }}（仅本单位明细）</a>
        @endforeach
    </div>
</section>
@endif

    <section class="panel">
        <header class="panel-head-row">
            <div>
                <h2>电子发票档案</h2>
                <p class="panel-sub">共 {{ $invoices->total() }} 张归档发票。</p>
            </div>
        </header>
        <form class="filter" method="get" action="/invoices" data-pjax-form>
            <label>归属月份<input name="period" type="month" value="{{ request('period') }}"></label>
            <label>发票号码<input name="number" maxlength="80" value="{{ request('number') }}" placeholder="输入完整或部分票号"></label>
            <button class="primary">查询</button>
            @if(request('period') || request('number'))<a href="/invoices" data-pjax>重置</a>@endif
        </form>
        <div class="table-wrap"><table>
            <thead><tr><th>发票号码</th><th>结算单位 / 主体</th><th>账期</th><th>票面金额</th><th>关联业务</th><th style="width:110px">附件</th></tr></thead>
            <tbody>
            @forelse($invoices as $i)
                <tr>
                    <td data-label="发票号码"><strong>{{ $i->number }}</strong></td>
                    <td data-label="结算单位 / 主体">{{ $i->unit_name }}</td>
                    <td data-label="账期">{{ $i->period }}</td>
                    <td data-label="票面金额"><strong>{{ $i->amount_cents === null ? '历史未登记' : \App\Services\Billing::show($i->amount_cents) }}</strong></td>
                    <td data-label="关联业务">@if($i->source==='statement')
                        @if($canSeePrices || auth()->user()?->role === 'unit_finance')<a href="/admin/statements/{{ $i->subject }}?period={{ $i->period }}">查看对账单</a>@else 月度统一发票 @endif
                    @else
                        @forelse($invoiceOrders[$i->id]??[] as $linked)
                            @if($canSeePrices)<a href="/orders/{{ $linked->order_id }}">{{ $linked->number }}</a>@else {{ $linked->number }} @endif<br>
                        @empty <span class="muted">历史归档</span> @endforelse
                    @endif</td>
                    <td data-label="附件"><a class="row-action-btn" href="/invoices/{{ $i->source==='statement'?'statements/':'' }}{{ $i->id }}/download">下载 PDF</a></td>
                </tr>
            @empty
                <tr><td colspan="6">当前条件下暂无已归档发票。</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @include('pagination',['pager'=>$invoices])
    </section>
</div>
