@php
use App\Services\Quantity;
use App\Services\OrderRecords;
$hasTabs = $page!=='summary';
$listPath = $page==='deliveries'?'/admin/deliveries':'/orders';
$dateFilter = $page==='deliveries' ? request()->only(['day','unit_id','site','fulfillment','settlement','supplements']) : [];
$progressLabels = ['submitted'=>'待配送','dispatching'=>'配送中','delivered'=>'已配送','cancelled'=>'已撤销'];
@endphp

@if($page==='summary')
<header class="page-head">
    <div><h1>采购汇总</h1><p>按送货日期汇总各单位的订货需求，导出采购总表与单位明细。</p></div>
    <div class="page-head-actions"><a class="button export-button" href="/admin/export?day={{ $day }}">导出 Excel</a></div>
</header>
@elseif($page==='deliveries')
<div class="page-head">
    <div><h1>配送管理</h1><p>按送货日期跟踪订单配送进度，进入订单登记实送数量。</p></div>
    @if($role==='admin')<div class="page-head-actions"><a class="primary button" href="/admin/orders/new">+ 代客下单</a></div>@endif
</div>
@else
<div class="page-head">
    <div><h1>订单管理</h1><p>查看本单位历史订货记录，跟踪配送与签收进度。</p></div>
    <div class="page-head-actions"><a class="primary button" href="/catalog">+ 新建订货单</a></div>
</div>
@endif

<div data-pjax-zone="order-list">
    @if($page==='summary')
        <form class="filter toolbar-inline" method="get" action="/admin/summary" data-pjax-form>
            <label>送货日期<input name="day" type="date" value="{{ $day }}" required></label>
            <button class="primary">查询</button>
        </form>
        <section class="saas-kpi-grid" aria-label="采购汇总指标">
            <div class="saas-kpi-card is-accent">
                <span>{{ $unpriced ? '已定价订购金额' : '订购金额' }}</span>
                <strong>{{ \App\Services\Billing::show($amount) }}</strong>
                <small>{{ $day }} 交付日</small>
            </div>
            <div class="saas-kpi-card">
                <span>有效订单</span>
                <strong>{{ $orders->count() }} 单</strong>
                <small>不含已撤销</small>
            </div>
            <div class="saas-kpi-card">
                <span>订货单位</span>
                <strong>{{ $orders->unique('unit_id')->count() }} 家</strong>
                <small>当日下单单位数</small>
            </div>
            <div class="saas-kpi-card">
                <span>商品品种</span>
                <strong>{{ $summary->count() }} 种</strong>
                <small>待汇总采购商品</small>
            </div>
        </section>
        <section class="panel">
            <header class="panel-head-row"><div><h2>采购总表</h2></div></header>
            <div class="table-wrap"><table>
                <thead><tr><th>商品</th><th>规格</th><th>采购数量</th></tr></thead>
                <tbody>
                @forelse($summary as $r)
                    <tr><td><strong>{{ $r->name }}</strong></td><td>{{ $r->spec }}</td><td><strong>{{ Quantity::show($r->total) }}</strong> {{ $r->measure }}</td></tr>
                @empty
                    <tr><td colspan="3">@include('portal-pages.empty-state',['emptyTitle'=>'当天暂无有效订货单','emptyText'=>'切换送货日期，或等待单位提交采购清单。','emptyIcon'=>'<path d="M4.5 19.5V10"/><path d="M10 19.5V5"/><path d="M15.5 19.5v-6"/><path d="M2.5 19.5h19"/>'])</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
    @elseif($page==='deliveries')
        <form class="filter toolbar-inline" method="get" action="/admin/deliveries" data-pjax-form>
            @if($selectedStatus)<input type="hidden" name="status" value="{{ $selectedStatus }}">@endif
            <label>交付日期<input name="day" type="date" value="{{ $day }}"></label>
            <label>客户单位<select name="unit_id"><option value="">全部</option>@foreach($units as $id=>$name)<option value="{{ $id }}" @selected(request('unit_id')==$id)>{{ $name }}</option>@endforeach</select></label>
            <label>收货点<select name="site"><option value="">全部</option>@foreach($sites as $site)<option @selected(request('site')===$site)>{{ $site }}</option>@endforeach</select></label>
            <label>交付方式<select name="fulfillment"><option value="">全部</option>@foreach(\App\Services\SystemSettings::FULFILLMENT_METHODS as $mKey => $mLabel)<option value="{{ $mKey }}" @selected(request('fulfillment')===$mKey)>{{ $mLabel }}</option>@endforeach</select></label>
            <label>订单类型<select name="supplements"><option value="">全部</option><option value="1" @selected(request('supplements')==='1')>补送单</option></select></label>
            <label>对账状态<select name="settlement"><option value="">全部</option><option value="pending" @selected(request('settlement')==='pending')>已配送待确认对账</option></select></label>
            <button class="primary">查询</button>
            <a href="/admin/deliveries" data-pjax>清除筛选</a>
        </form>
    @endif

    <section @class(['panel','order-records'=>$hasTabs])>
        @if($hasTabs)
        <div class="order-list-toolbar">
            <nav class="order-tabs" aria-label="按订单状态筛选">
                @foreach([''=>'全部订单']+$progressLabels as $value=>$label)
                    @php($query = array_filter($dateFilter+['status'=>$value]))
                    <a href="{{ $listPath.($query?'?'.http_build_query($query):'') }}" data-pjax @if(($selectedStatus??'')===$value) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            @if($page==='deliveries')
            <form id="delivery-print-selection" class="order-list-actions" method="get" action="/admin/deliveries/print"><button class="button">批量打印所选送货单</button></form>
            @endif
        </div>
        @else
        <header class="panel-head-row"><div><h2>单位订单</h2></div></header>
        @endif
        <div class="table-wrap"><table>
            <thead><tr>@if($page==='deliveries')<th style="width:40px"><input type="checkbox" data-select-all-print aria-label="全选本页可打印订单" title="全选本页"></th><th>打印记录</th>@endif<th>订单号</th>@if($admin)<th>单位</th>@endif<th>交付方式</th><th>交付日期</th><th>状态</th><th style="width:100px">操作</th></tr></thead>
            <tbody>
            @forelse($orders as $order)
                @php($progress = OrderRecords::progress($order))
                @php($mLabel = \App\Services\SystemSettings::FULFILLMENT_METHODS[$order->fulfillment_method ?? 'delivery'] ?? '自有车队配送')
                <tr>
                    @if($page==='deliveries')
                    <td data-label="选择">@if($order->status!=='cancelled')<input type="checkbox" form="delivery-print-selection" name="ids[]" value="{{ $order->id }}" aria-label="选择 {{ $order->number }}">@endif</td>
                    <td data-label="打印记录" class="muted">{{ $order->last_printed_at ?? '未打印' }} @if($order->last_printed_version && $order->last_printed_version!=$order->version)<strong class="stock-warning">需重打</strong>@endif</td>
                    @endif
                    <td data-label="订单号"><strong>{{ $order->number }}</strong>@if($order->source_order_id) <span class="tag neutral">补送</span>@endif</td>
                    @if($admin)<td class="admin-unit">{{ $order->unit_name }}</td>@endif
                    <td data-label="交付方式">{{ $mLabel }}@if(!empty($order->tracking_number))<br><small class="muted">{{ ($order->carrier ? $order->carrier.' ' : '').$order->tracking_number }}</small>@endif</td>
                    <td data-label="交付日期">{{ $order->delivery_date }}</td>
                    <td data-label="状态"><span class="tag {{ $progress }}">{{ $progressLabels[$progress] }}</span></td>
                    <td data-label="操作"><a class="row-action-btn" href="/orders/{{ $order->id }}">查看详情</a></td>
                </tr>
            @empty
                <tr><td colspan="{{ $page==='deliveries'?8:($admin?6:5) }}">
                @if($admin)
                    @include('portal-pages.empty-state',['emptyTitle'=>'暂无订单','emptyText'=>'各单位提交采购清单后，订单会出现在这里。'])
                @else
                    @include('portal-pages.empty-state',[
                        'emptyTitle'=>$selectedStatus?'当前状态下没有订单':'还没有订货记录',
                        'emptyText'=>$selectedStatus?'可以切换到全部订单查看其他记录。':'提交采购清单后，就能在这里跟踪配送进度。',
                        'emptyAction'=>$selectedStatus?'/orders':'/catalog',
                        'emptyActionText'=>$selectedStatus?'查看全部订单':'去选商品',
                    ])
                @endif
                </td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if($hasTabs) @include('pagination',['pager'=>$orders]) @endif
    </section>
</div>
