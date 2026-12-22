@php
use App\Services\Billing;
use App\Services\Quantity;
use App\Services\OrderRecords;
$hasTabs = $page!=='summary';
$listPath = $page==='deliveries'?'/admin/deliveries':'/orders';
$dateFilter = $page==='deliveries' ? request()->only(['day','unit_id','site','fulfillment','settlement','supplements']) : [];
$progressLabels = ['submitted'=>'待配送','dispatching'=>'配送中','delivered'=>'已配送','cancelled'=>'已撤销'];
$replenish = $replenish ?? collect();
$gapCount = $gapCount ?? 0;
$drivers = $drivers ?? collect();
@endphp

<div data-pjax-zone="order-list">
@if($page==='summary')
@php
    $wechatSummaryLines = [
        "【采购汇总单 · {$day}】",
        '共 '.$orders->count().' 单（'.$orders->unique('unit_id')->count().' 家单位）· '.$summary->count().' 种商品',
    ];
    foreach ($summary as $idx => $r) {
        $gapNote = ($r->gap ?? 0) > 0 ? '（缺 '.Quantity::show($r->gap).'）' : '';
        $alloc = !empty($r->allocations_text) ? ' ｜ '.$r->allocations_text : '';
        $wechatSummaryLines[] = ($idx + 1).'. '.$r->name.'（'.$r->spec.'）：'.Quantity::show($r->total).' '.$r->measure.$gapNote.$alloc;
    }
    $wechatSummaryText = implode("\n", $wechatSummaryLines);
@endphp
<header class="page-head">
    <div><h1>采购汇总与备货</h1><p>按交付日汇总各客户订货需求，联动当前库存核算补货净缺口，并支持打印仓库总拣分播单。</p></div>
    <div class="page-head-actions">
        @if($summary->isNotEmpty())
            <button type="button" class="button" data-copy-text="{{ $wechatSummaryText }}" data-copy-label="微信采购单">复制微信采购单</button>
        @endif
        <a class="button" href="/admin/summary/picklist?day={{ $day }}">打印仓库分拣单</a>
        <a class="primary button export-button" href="/admin/export?day={{ $day }}">导出采购与补货 Excel</a>
    </div>
</header>
@elseif($page==='deliveries')
<div class="page-head">
    <div><h1>配送管理</h1><p>跟踪订单履约进度，支持批量打印送货单、批量派单分配配送员与批量标记发车。</p></div>
    <div class="page-head-actions">
        @if($role==='admin')
            <a class="button" href="/admin/summary/picklist{{ $day ? '?day='.$day : '' }}">打印当日总拣单</a>
            <a class="primary button" href="/admin/orders/new">+ 代客下单</a>
        @endif
    </div>
</div>
@else
<div class="page-head">
    <div><h1>订单管理</h1><p>查看本单位历史订货记录，跟踪配送与签收进度。</p></div>
    <div class="page-head-actions"><a class="primary button" href="/catalog">+ 新建订货单</a></div>
</div>
@endif

    @if($page==='summary')
        <form class="filter toolbar-inline" method="get" action="/admin/summary" data-pjax-form>
            <label>交付日期<input name="day" type="date" value="{{ $day }}" required></label>
            <button class="primary">查询</button>
        </form>
        <section class="saas-kpi-grid" aria-label="采购汇总指标">
            <div class="saas-kpi-card is-accent">
                <span>{{ $unpriced ? '已定价订购金额' : '订购金额' }}</span>
                <strong>{{ Billing::show($amount) }}</strong>
                <small>{{ $day }} 交付日</small>
            </div>
            <div class="saas-kpi-card">
                <span>有效订单</span>
                <strong>{{ $orders->count() }} 单</strong>
                <small>{{ $orders->unique('unit_id')->count() }} 家订货单位</small>
            </div>
            <div class="saas-kpi-card">
                <span>当日订货品种</span>
                <strong>{{ $summary->count() }} 种</strong>
                <small>待分拣配货商品</small>
            </div>
            <div class="saas-kpi-card">
                <span>需补货缺口品种</span>
                <strong @class(['stock-warning' => $gapCount > 0, 'is-positive' => $gapCount === 0])>{{ $gapCount }} 种</strong>
                <small>待发需求＋安全库存 − 可用库存</small>
            </div>
        </section>

        @if($replenish->where('gap', '>', 0)->isNotEmpty())
        <section class="panel">
            <header class="panel-head-row">
                <div>
                    <h2>智能备货净缺口单（{{ $gapCount }} 种需补货）</h2>
                    <p class="panel-sub">计算公式：<code>建议补货量 = max(0, 当日未发订单需求 + 安全库存 − 当前可用库存)</code>，导出 Excel 自动生成独立《采购补货缺口单》工作表。</p>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    @if(($suppliers ?? collect())->isNotEmpty())
                        <button type="button" class="primary" data-drawer-open="drawer-restock-inbound">一键转采购入库</button>
                    @endif
                    <a class="button" href="/admin/inventory">去进销存 →</a>
                </div>
            </header>
            <div class="table-wrap"><table>
                <thead><tr><th>默认供应商</th><th>商品名称 / 编码</th><th>规格</th><th>当日待发需求</th><th>安全库存</th><th>当前可用库存</th><th>建议采购补货量</th></tr></thead>
                <tbody>
                @foreach($replenish->where('gap', '>', 0) as $g)
                    <tr>
                        <td>{{ $g->supplier_name ?: '待指定供应商' }}</td>
                        <td><strong>{{ $g->name }}</strong>@if($g->sku) <small class="muted">· {{ $g->sku }}</small>@endif</td>
                        <td>{{ $g->spec }}</td>
                        <td>{{ Quantity::show($g->demand) }} {{ $g->measure }}</td>
                        <td class="muted">{{ $g->safety_stock > 0 ? Quantity::show($g->safety_stock).' '.$g->measure : '—' }}</td>
                        <td @class(['stock-warning' => $g->tracked && $g->stock <= 0])>{{ $g->tracked ? Quantity::show($g->stock).' '.$g->measure : '未建账 (按0计)' }}</td>
                        <td class="stock-warning"><strong>+{{ Quantity::show($g->gap) }} {{ $g->measure }}</strong></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
        @if(($suppliers ?? collect())->isNotEmpty())
        <div class="ui-drawer" id="drawer-restock-inbound" @if($errors->hasAny(['items', 'day']) || (is_array(old('items')) && $errors->any())) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-restock-title">
            <div class="ui-drawer-backdrop" data-drawer-close></div>
            <div class="ui-drawer-panel" style="width:min(760px,100vw)">
                <header class="ui-drawer-head">
                    <h3 id="drawer-restock-title">补货缺口一键转采购入库</h3>
                    <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
                </header>
                <form class="ui-drawer-body" method="post" action="/admin/summary/restock-inbound">@csrf
                    <input type="hidden" name="token" value="{{ old('token', \Illuminate\Support\Str::uuid()) }}">
                    <input type="hidden" name="day" value="{{ $day }}">
                    <div class="ui-drawer-fields">
                        <p class="drawer-tip">确认供应商、入库数量与不含税单价后，将直接生成对应的采购入库流水并更新移动加权均价。</p>
                        <div class="table-wrap" style="max-height:55vh;overflow:auto"><table>
                            <thead><tr><th>商品</th><th>供应商</th><th style="width:110px">入库量</th><th style="width:115px">入库单价(元)</th></tr></thead>
                            <tbody>
                            @foreach($replenish->where('gap', '>', 0)->values() as $idx => $g)
                                <tr>
                                    <td><strong>{{ $g->name }}</strong><br><small class="muted">{{ $g->spec }} / {{ $g->measure }}</small><input type="hidden" name="items[{{ $idx }}][product_id]" value="{{ $g->product_id }}"></td>
                                    <td>
                                        <select name="items[{{ $idx }}][supplier_id]" required>
                                            @foreach($suppliers as $sup)
                                                <option value="{{ $sup->id }}" @selected((int) old("items.$idx.supplier_id", $g->supplier_id ?? 0) === (int) $sup->id)>{{ $sup->name }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td><input class="small-input" type="number" name="items[{{ $idx }}][quantity]" step="0.01" min="0.01" max="999999.99" value="{{ old("items.$idx.quantity", number_format($g->gap / 100, 2, '.', '')) }}" required></td>
                                    <td><input class="small-input" type="number" name="items[{{ $idx }}][unit_cost]" step="0.01" min="0" max="999999.99" value="{{ old("items.$idx.unit_cost", '0.00') }}" required></td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table></div>
                    </div>
                    <footer class="ui-drawer-foot">
                        <button type="button" class="button" data-drawer-close>取消</button>
                        <button class="primary">确认生成入库单</button>
                    </footer>
                </form>
            </div>
        </div>
        @endif
        @endif

        <section class="panel">
            <header class="panel-head-row">
                <div>
                    <h2>采购与仓库分播总表</h2>
                    <p class="panel-sub">汇总 {{ $day }} 各商品应拣总量及客户分播明细。</p>
                </div>
                @if($summary->isNotEmpty())
                    <a class="button" href="/admin/summary/picklist?day={{ $day }}">打开打印版分拣单</a>
                @endif
            </header>
            <div class="table-wrap"><table>
                <thead><tr><th>分类</th><th>商品</th><th>规格</th><th>订购总量</th><th>当前库存</th><th>各客户分播明细</th></tr></thead>
                <tbody>
                @forelse($summary as $r)
                    <tr>
                        <td><span class="tag neutral">{{ $r->category }}</span></td>
                        <td><strong>{{ $r->name }}</strong>@if($r->sku) <small class="muted">· {{ $r->sku }}</small>@endif</td>
                        <td>{{ $r->spec }}</td>
                        <td><strong>{{ Quantity::show($r->total) }}</strong> {{ $r->measure }}</td>
                        <td @class(['stock-warning' => $r->gap > 0])>{{ $r->tracked ? Quantity::show($r->stock).' '.$r->measure : '未建账' }}@if($r->gap > 0)<br><small class="stock-warning">缺 {{ Quantity::show($r->gap) }}</small>@endif</td>
                        <td class="muted" style="white-space:normal;min-width:220px">{{ $r->allocations_text }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6">@include('portal-pages.empty-state',['emptyTitle'=>'当天暂无有效订货单','emptyText'=>'切换交付日期，或等待客户单位提交采购清单。','emptyIcon'=>'<path d="M4.5 19.5V10"/><path d="M10 19.5V5"/><path d="M15.5 19.5v-6"/><path d="M2.5 19.5h19"/>'])</td></tr>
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
        <div class="order-list-toolbar" style="flex-wrap:wrap;gap:10px">
            <nav class="order-tabs" aria-label="按订单状态筛选">
                @foreach([''=>'全部订单']+$progressLabels as $value=>$label)
                    @php $query = array_filter($dateFilter+['status'=>$value]); @endphp
                    <a href="{{ $listPath.($query?'?'.http_build_query($query):'') }}" data-pjax @if(($selectedStatus??'')===$value) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            @if($page==='deliveries')
            <form id="delivery-print-selection" class="order-list-actions" method="get" action="/admin/deliveries/print" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                <a class="button" href="/admin/deliveries/loading-sheet{{ $day ? '?day='.$day : '' }}" target="_blank">打印装车核对单</a>
                @csrf
                @if($role==='admin' && $drivers->isNotEmpty())
                    <select name="driver_id" aria-label="批量分配配送员" style="width:auto;min-width:130px;height:34px;min-height:34px;font-size:13px">
                        <option value="">设为未分配</option>
                        @foreach($drivers as $drv)<option value="{{ $drv->id }}">派给：{{ $drv->name }}</option>@endforeach
                    </select>
                    <button class="button" formmethod="post" formaction="/admin/deliveries/batch-driver">批量派单</button>
                @endif
                <button class="button" formmethod="post" formaction="/admin/deliveries/batch-dispatch">批量开始配送</button>
                <button class="button" data-print-submit>批量打印送货单</button>
            </form>
            @endif
        </div>
        @else
        <header class="panel-head-row"><div><h2>单位订单</h2></div></header>
        @endif
        <div class="table-wrap"><table>
            <thead><tr>@if($page==='deliveries')<th style="width:40px"><input type="checkbox" data-select-all-print aria-label="全选本页可操作订单" title="全选本页"></th><th>打印 / 配送员</th>@endif<th>订单号</th>@if($admin)<th>单位</th>@endif<th>交付方式</th><th>交付日期</th><th>状态</th><th style="width:100px">操作</th></tr></thead>
            <tbody>
            @forelse($orders as $order)
                @php $progress = OrderRecords::progress($order); @endphp
                @php $mLabel = \App\Services\SystemSettings::FULFILLMENT_METHODS[$order->fulfillment_method ?? 'delivery'] ?? '自有车队配送'; @endphp
                <tr>
                    @if($page==='deliveries')
                    <td data-label="选择">@if($order->status!=='cancelled')<input type="checkbox" form="delivery-print-selection" name="ids[]" value="{{ $order->id }}" aria-label="选择 {{ $order->number }}">@endif</td>
                    <td data-label="打印 / 配送员" class="muted">
                        {{ $order->last_printed_at ? substr((string)$order->last_printed_at, 5, 11).' 已印' : '未打印' }}
                        @if($order->last_printed_version && $order->last_printed_version!=$order->version)<strong class="stock-warning">需重打</strong>@endif
                        @if(!empty($order->driver_name))<br><small>配送员：{{ $order->driver_name }}</small>@endif
                    </td>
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
