@php
use App\Services\Billing;
use App\Services\Pricing;
use App\Services\SystemSettings;
@endphp
<a class="back" href="/admin/deliveries">← 返回配送管理</a>
<div class="page-head">
    <div><h1>代客下单</h1><p>为指定客户单位录入急单或电话报单，自动按客户合同价或等级折扣计价。</p></div>
</div>

@if($units->isEmpty())
<section class="panel"><p class="empty">请先在「<a href="/admin/manage#units">基础设置</a>」添加客户单位。</p></section>
@else
@if(!empty($creditWarning) && $creditWarning['warning'])
<div class="stock-warning-banner" role="alert" style="margin-bottom:14px">
    <strong>信用风控提醒（{{ $creditWarning['unit_name'] }}）：</strong>
    当前未结应收 <strong>{{ Billing::show($creditWarning['open_cents']) }}</strong>
    @if($creditWarning['over_limit']) · 已超信用额度 {{ Billing::show($creditWarning['limit_cents']) }}@endif
    @if($creditWarning['over_days']) · 最早欠款账期 {{ $creditWarning['oldest_period'] }}（已超期 {{ $creditWarning['overdue_days'] }} 天，授信上限 {{ $creditWarning['credit_days'] }} 天）@endif
    。
</div>
@endif
<form class="filter" method="get" action="/admin/orders/new">
    <label>客户单位<select name="unit_id" onchange="this.form.submit()">
        @foreach($units as $u)
            <option value="{{ $u->id }}" @selected((int)$u->id === $selectedUnitId)>{{ $u->name }}{{ ((int)($u->discount_bp ?? 10000)) !== 10000 ? '（'.Pricing::formatDiscount((int)$u->discount_bp).'）' : '' }}</option>
        @endforeach
    </select></label>
    <label>交付日期<input type="date" name="delivery_date" value="{{ $day }}" min="{{ $minDay }}" max="{{ $maxDay }}" required></label>
    <button class="button">刷新报价与收货点</button>
</form>

<section class="panel" style="margin-top:14px" data-text-parser data-endpoint="/admin/orders/parse-text">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
        <div>
            <h2 style="margin:0;font-size:16px">微信文本智能识单</h2>
            <small class="muted">直接粘贴客户发来的采购文字（如：土豆10袋，大白菜 5箱），自动匹配商品并填入下方数量。</small>
        </div>
        <button type="button" class="button" data-parse-btn>一键识别并填入</button>
    </div>
    <textarea rows="2" placeholder="示例：&#10;土豆 10袋&#10;大白菜5箱，西红柿 2.5件" style="margin-top:8px;width:100%" data-parse-input></textarea>
    <p class="muted" style="margin:6px 0 0;font-size:13px" data-parse-result hidden></p>
</section>

<form method="post" action="/admin/orders" class="panel" style="margin-top:14px" data-admin-order-form>
    @csrf
    <input type="hidden" name="token" value="{{ old('token', $token) }}">
    <input type="hidden" name="unit_id" value="{{ $selectedUnitId }}">
    <div class="form-grid" style="margin-bottom:16px">
        <label>交付日期<input type="date" name="delivery_date" value="{{ old('delivery_date', $day) }}" min="{{ $minDay }}" max="{{ $maxDay }}" required></label>
        <label>交付方式<select name="fulfillment_method">
            @foreach(SystemSettings::FULFILLMENT_METHODS as $mKey => $mLabel)
                <option value="{{ $mKey }}" @selected(old('fulfillment_method', $defaultFulfillment ?? 'delivery') === $mKey)>{{ $mLabel }}</option>
            @endforeach
        </select></label>
        <label>收货点<select name="site_id">
            <option value="">单位默认收货地址</option>
            @foreach($sites as $s)
                <option value="{{ $s->id }}" @selected(old('site_id') == $s->id)>{{ $s->name }}（{{ $s->contact }}）</option>
            @endforeach
        </select></label>
        <label>订货备注<input name="note" maxlength="500" value="{{ old('note') }}" placeholder="可选，如：电话急单、整箱发货"></label>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>分类</th><th>商品 / 编码</th><th>规格</th><th>执行含税价</th><th>订购数量</th></tr>
            </thead>
            <tbody>
            @forelse($products as $p)
                <tr>
                    <td>{{ $p->category }}</td>
                    <td><strong>{{ $p->name }}</strong>@if(!empty($p->sku))<br><small class="muted">{{ $p->sku }}</small>@endif</td>
                    <td>{{ $p->spec }}</td>
                    <td>
                        {{ Billing::show($p->effective_price_cents) }} / {{ $p->measure }}
                        @if(($p->tax_rate_bp ?? 0) > 0)<br><small class="muted">税率 {{ Pricing::formatTaxRate((int)$p->tax_rate_bp) }}</small>@endif
                        @if(isset($historyPrices[$p->id]))
                            @php $hp = $historyPrices[$p->id]; @endphp
                            <br><small class="{{ $p->effective_price_cents < $hp['min_cents'] ? 'biz-alert' : 'muted' }}">上次 {{ Billing::show($hp['last_cents']) }}（{{ substr($hp['last_date'], 5) }}）· 最低 {{ Billing::show($hp['min_cents']) }}</small>
                        @endif
                    </td>
                    <td>
                        <input class="small-input" type="number" name="items[{{ $p->id }}]" step="0.01" min="0" max="999999.99" inputmode="decimal" value="{{ old('items.'.$p->id) }}" aria-label="{{ $p->name }}订购数量" data-order-qty data-price-cents="{{ $p->effective_price_cents }}">
                        {{ $p->measure }}
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">暂无已定价的在售商品。</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($products->isNotEmpty())
        <div class="live-order-bar">
            <div class="live-order-metrics">
                <span>已选 <strong data-order-count>0</strong> 款</span>
                <span>预计含税合计 <strong data-order-total>¥0.00</strong></span>
                <small class="muted">按 Enter 键快速跳至下一行</small>
            </div>
            <button class="primary">提交代客订货单</button>
        </div>
    @endif
</form>
@endif
