@php
use App\Services\Billing;
use App\Services\OrderRecords;
use App\Services\Pricing;
use App\Services\Quantity;
use App\Services\Schedule;
use App\Services\SystemSettings;
@endphp
@php
    $editable = $role === 'buyer' && $order->status === 'submitted' && !$order->source_order_id && !$order->dispatched_at && (!Schedule::isCutoffEnabled() || now()->lt($order->cutoff_at));
    $correcting = $canFulfill && $order->status === 'delivered' && !$order->statement_id;
    $deliverable = $canFulfill && ($order->status === 'submitted' || $correcting);
    $canViewOrderPrices = $canSeePrices || ($role === 'buyer' && ($showBuyerPrices ?? false));
    $methodKey = $order->fulfillment_method ?? 'delivery';
    $methodLabel = SystemSettings::FULFILLMENT_METHODS[$methodKey] ?? '自有车队配送';
@endphp
<a class="back no-print" href="{{ match($role){'admin','driver'=>'/admin/deliveries','finance'=>'/admin/accounts',default=>'/orders'} }}">← 返回{{ match($role){'admin','driver'=>'配送管理','finance'=>'月度账款',default=>'我的订单'} }}</a>
<div class="page-head"><div><h1>{{ $admin?'送货单':'订货详情' }}</h1><p>{{ $order->number }} · {{ $methodLabel }} · {{ $status[OrderRecords::progress($order)] }}</p></div>
@if($canFulfill && $order->status!=='cancelled')<a class="button no-print" href="/admin/deliveries/print?ids[]={{ $order->id }}">打印送货单</a>
@elseif($role==='buyer')<a class="button no-print" href="/catalog?repeat={{ $order->id }}">再来一单</a>@endif</div>
<section class="panel delivery-progress no-print" aria-label="订单进度">
<div class="section-head">
    <h2>订单进度</h2>
</div>
@if($canFulfill && !$order->statement_id && $order->status!=='cancelled')
    <form method="post" action="/admin/orders/{{ $order->id }}/dispatch" class="filter" style="margin-bottom:12px">@csrf
        <input type="hidden" name="version" value="{{ $order->version }}">
        <label>交付方式<select name="fulfillment_method">
            @foreach(SystemSettings::FULFILLMENT_METHODS as $mKey => $mLabel)
                <option value="{{ $mKey }}" @selected(old('fulfillment_method', $methodKey) === $mKey)>{{ $mLabel }}</option>
            @endforeach
        </select></label>
        <label>物流 / 承运商（选填）<input name="carrier" maxlength="60" value="{{ old('carrier', $order->carrier ?? '') }}" placeholder="如：顺丰速运、德邦物流"></label>
        <label>物流运单号（选填）<input name="tracking_number" maxlength="80" value="{{ old('tracking_number', $order->tracking_number ?? '') }}" placeholder="填写快递或专线单号"></label>
        <button class="{{ $order->dispatched_at ? 'button' : 'primary' }}">{{ $order->dispatched_at ? '更新物流信息' : '开始配送 / 发货' }}</button>
    </form>
@endif
<ol @class(['cancelled-progress'=>$order->status==='cancelled'])>
    <li class="complete"><strong>已下单</strong><time datetime="{{ str_replace(' ','T',$order->created_at) }}">{{ substr($order->created_at,0,16) }}</time></li>
    @if($order->status==='cancelled')
        <li class="stopped" aria-current="step"><strong>已撤销</strong></li>
    @else
        <li @class(['complete'=>$order->dispatched_at]) @if($order->dispatched_at && $order->status==='submitted') aria-current="step" @endif>
            <strong>{{ $order->dispatched_at ? ($methodKey === 'pickup' ? '待自提' : '发货 / 配送中') : ($order->status==='delivered' ? '发货环节' : '待发货') }}</strong>
            @if($order->dispatched_at)<time datetime="{{ str_replace(' ','T',$order->dispatched_at) }}">{{ substr($order->dispatched_at,0,16) }}</time>@endif
            @if($order->carrier || $order->tracking_number)<span>{{ trim(($order->carrier ?? '').' '.($order->tracking_number ?? '')) }}</span>@endif
        </li>
        <li @class(['complete'=>$order->status==='delivered']) @if($order->status==='delivered') aria-current="step" @endif>
            <strong>{{ $order->status==='delivered'?'已交付':'预计交付' }}</strong>
            <span>{{ $order->delivered_at ? substr($order->delivered_at,0,16) : $order->delivery_date }}</span>
        </li>
    @endif
</ol>
</section>
@if($role==='admin' && $order->status==='submitted')
<section class="panel no-print"><form class="filter" method="post" action="/admin/orders/{{ $order->id }}/driver">@csrf
    <input type="hidden" name="version" value="{{ $order->version }}">
    <label>负责配送员<select name="driver_id"><option value="">未分配</option>
        @if($order->assigned_driver_id && !$drivers->contains('id',$order->assigned_driver_id))
            <option value="{{ $order->assigned_driver_id }}" selected disabled>原配送员已停用</option>
        @endif
        @foreach($drivers as $driver)<option value="{{ $driver->id }}" @selected($order->assigned_driver_id==$driver->id)>{{ $driver->name }}</option>@endforeach
    </select></label><button class="button">保存分配</button>
</form></section>
@endif
@if($sourceOrder || $supplementOrder)
<p>@if($sourceOrder)来源订单 <a href="/orders/{{ $sourceOrder->id }}">{{ $sourceOrder->number }}</a>@endif
@if($supplementOrder)补送订单 <a href="/orders/{{ $supplementOrder->id }}">{{ $supplementOrder->number }}</a> · {{ $supplementOrder->delivery_date }}@endif</p>
@endif
<section class="panel print-panel">
<div class="detail-data">
    <div><span>客户单位</span><strong>{{ $order->unit_name }}</strong></div>
    <div><span>交付日期</span><strong>{{ $order->delivery_date }}</strong></div>
    <div><span>交付方式</span><strong>{{ $methodLabel }}{{ ($order->carrier || $order->tracking_number) ? ' · '.trim(($order->carrier ?? '').' '.($order->tracking_number ?? '')) : '' }}</strong></div>
    <div><span>收货人</span><strong>{{ $order->contact }} · {{ $order->phone }}</strong></div>
    <div><span>地址</span><strong>{{ $order->delivery_site_name ? $order->delivery_site_name.' · ' : '' }}{{ $order->address }}</strong></div>
</div>
@if(!$admin && $order->status==='submitted' && Schedule::isCutoffEnabled())<p class="no-print">改单截止时间 {{ substr($order->cutoff_at,0,16) }}</p>@endif
<form method="post" action="/{{ $deliverable?'admin/':'' }}orders/{{ $order->id }}/{{ $deliverable?'deliver':'change' }}">@csrf<input type="hidden" name="version" value="{{ $order->version }}">
<div class="table-wrap order-lines"><table><thead><tr><th>商品</th><th>规格</th><th>订购数量</th><th>实送数量</th>@if($deliverable || $order->status==='delivered')<th>少送处理</th>@endif @if($canViewOrderPrices)<th class="no-print">含税单价</th><th class="no-print">税率</th><th class="no-print">订购金额</th><th class="no-print">实送金额</th>@endif</tr></thead><tbody>
@foreach($lines as $line)
@if($line->requested>0 || $editable)
<tr><td data-label="商品">{{ $line->name }}@if(!empty($line->sku))<br><small class="muted">{{ $line->sku }}</small>@endif</td><td data-label="规格">{{ $line->spec }}</td>
<td data-label="订购数量">@if($editable)<input class="small-input" aria-label="{{ $line->name }}订购数量" type="number" inputmode="decimal" min="0" max="999999.99" step="0.01" required name="items[{{ $line->id }}]" value="{{ old('items.'.$line->id,Quantity::show($line->requested)) }}">@else{{ Quantity::show($line->requested) }}@endif {{ $line->measure }}</td>
<td data-label="实送数量">@if($deliverable)<input class="small-input no-print" aria-label="{{ $line->name }}实送数量" type="number" inputmode="decimal" min="0" max="999999.99" step="0.01" required name="items[{{ $line->id }}]" data-actual-input="{{ $line->id }}" data-requested="{{ Quantity::show($line->requested) }}" value="{{ old('items.'.$line->id,Quantity::show($line->actual??$line->requested)) }}"><span class="print-only">{{ $line->actual===null?'________':Quantity::show($line->actual) }}</span>@else{{ $line->actual===null?'—':Quantity::show($line->actual) }}@endif</td>
@if($deliverable || $order->status==='delivered')
<td data-label="少送处理">@if($deliverable)
<select name="shortages[{{ $line->id }}]" aria-label="{{ $line->name }}少送处理" data-shortage-select="{{ $line->id }}">
<option value="">足量交付</option>
<option value="close" @selected(old('shortages.'.$line->id,$line->shortage_action)==='close')>少送结清</option>
<option value="resend" @selected(old('shortages.'.$line->id,$line->shortage_action)==='resend')>次日补发</option>
</select>
@else{{ match($line->shortage_action){'close'=>'少送结清','resend'=>'安排补发',default=>'—'} }}@endif</td>
@endif
@if($canViewOrderPrices)
<td class="no-print" data-label="含税单价">{{ Billing::show($line->price_cents) }}</td>
<td class="no-print" data-label="税率">{{ Pricing::formatTaxRate((int) ($line->tax_rate_bp ?? 0)) }}</td>
<td class="no-print" data-label="订购金额">{{ Billing::show(Billing::line($line->price_cents,$line->requested)) }}</td>
<td class="no-print" data-label="实送金额">{{ $line->actual===null?'—':Billing::show(Billing::line($line->price_cents,$line->actual)) }}</td>
@endif
</tr>
@endif
@endforeach</tbody></table></div>
@if($canViewOrderPrices && $order->status!=='cancelled')
@php
    $billableLines = $lines->where('requested', '>', 0);
    $delivered = $order->status === 'delivered';
    $pricedComplete = !$billableLines->contains(fn($line) => $line->price_cents === null);
    $total = $pricedComplete
        ? $billableLines->sum(fn($line) => Billing::line($line->price_cents, $delivered ? $line->actual : $line->requested))
        : null;
    $taxTotal = 0;
    if ($pricedComplete) {
        foreach ($billableLines as $line) {
            $gross = Billing::line($line->price_cents, $delivered ? $line->actual : $line->requested) ?? 0;
            [, $lineTax] = Billing::splitTax($gross, (int) ($line->tax_rate_bp ?? 0));
            $taxTotal += $lineTax;
        }
    }
@endphp
<p class="amount-box no-print"><strong>{{ $delivered?'实送含税合计':'订购含税合计' }}　{{ Billing::show($total) }}</strong>@if($pricedComplete && $taxTotal > 0) <small class="muted">（其中不含税 {{ Billing::show($total - $taxTotal) }} · 税额 {{ Billing::show($taxTotal) }}）</small>@endif</p>
@endif
@if($editable)
<label>交付方式<select name="fulfillment_method">
@foreach(SystemSettings::FULFILLMENT_METHODS as $mKey => $mLabel)
    <option value="{{ $mKey }}" @selected(old('fulfillment_method', $methodKey) === $mKey)>{{ $mLabel }}</option>
@endforeach
</select></label>
<label>订货备注<textarea name="note" maxlength="500" rows="2">{{ old('note',$order->note) }}</textarea></label>
@elseif($order->note)<p>订货备注　{{ $order->note }}</p>@endif
@if($correcting)<label class="no-print">更正原因<input name="reason" maxlength="200" required value="{{ old('reason') }}"></label>@endif
@if($editable || $deliverable)
<div class="detail-form-actions no-print">
    <button class="primary">{{ $correcting?'保存实送更正':($deliverable?'登记实送并完成订单':'保存改单') }}</button>
    @if($deliverable)
        <button type="button" class="button" data-fill-requested>一键按订购量填满实送</button>
    @endif
</div>
@endif
</form>
@if($editable)<form class="cancel-form no-print" method="post" action="/orders/{{ $order->id }}/cancel" data-confirm="确定撤销此订货单？">@csrf<input type="hidden" name="version" value="{{ $order->version }}"><button class="danger">撤销订货单</button></form>@endif
@if($role==='admin' && $order->status==='submitted' && !$order->source_order_id)
<form class="filter cancel-form no-print" method="post" action="/admin/orders/{{ $order->id }}/cancel" data-confirm="确定由后台撤销此订货单？">@csrf
    <input type="hidden" name="version" value="{{ $order->version }}">
    <label>后台撤单原因<input name="reason" maxlength="200" required value="{{ old('reason') }}" placeholder="如：客户电话取消"></label>
    <button class="danger">后台撤销订单</button>
</form>
@endif
<div class="print-only signature">收货人签字 __________________　经办/配送签字 __________________</div>
</section>
@if($canFulfill || !empty($order->pod_photo))
<section class="panel no-print">
    <h2>送货签收凭证</h2>
    @if(!empty($order->pod_photo))
        <p style="margin:6px 0 12px">
            <a href="/orders/{{ $order->id }}/pod" target="_blank" rel="noopener noreferrer">
                <img class="pod-thumb" src="/orders/{{ $order->id }}/pod" alt="送货签收照片">
            </a>
            <br><small class="muted">上传时间：{{ $order->pod_uploaded_at ? substr((string) $order->pod_uploaded_at, 0, 16) : '已留存' }}（点击查看大图）</small>
        </p>
    @else
        <p class="muted" style="margin:4px 0 10px">尚未上传送货单签收照片或现场交付回执。</p>
    @endif
    @if($canFulfill && $order->status !== 'cancelled')
        <form method="post" action="/admin/orders/{{ $order->id }}/pod" enctype="multipart/form-data" class="filter">@csrf
            <label>{{ !empty($order->pod_photo) ? '重新上传签收照片' : '拍照或选择签收照片' }}
                <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" capture="environment" required>
            </label>
            <button class="primary">上传签收凭证</button>
        </form>
    @endif
</section>
@endif
@if($admin)
    @if($canFulfill) @include('order-batches') @endif
    @if($canSeePrices && !$order->statement_id && $order->status!=='cancelled' && $lines->where('requested','>',0)->whereNull('price_cents')->isNotEmpty())
    <section class="panel no-print"><h2>补录历史单价</h2>
        @foreach($lines->where('requested','>',0)->whereNull('price_cents') as $line)
        <form class="filter" method="post" action="/admin/orders/{{ $order->id }}/lines/{{ $line->id }}/legacy-price">@csrf
            <label>{{ $line->name }}原单价（元／{{ $line->measure }}）<input type="number" name="price" min="0" max="999999.99" step="0.01" required></label>
            <label>补录依据<input name="reason" maxlength="200" required></label>
            <button class="primary">保存原单价</button>
        </form>
        @endforeach
    </section>
    @endif
@endif
@if($canReadInvoices)
<section class="panel no-print"><h2>订单发票</h2>
@if($statementInvoice)<p><a href="/invoices/statements/{{ $statementInvoice->id }}/download">下载统一发票 {{ $statementInvoice->invoice_number }}</a></p>@endif
@foreach($invoices as $i)<p><a href="/invoices/{{ $i->id }}/download">下载发票 {{ $i->number }}</a></p>@endforeach
@if(!$statementInvoice && $invoices->isEmpty())<p>待提供</p>@endif
</section>
@endif
