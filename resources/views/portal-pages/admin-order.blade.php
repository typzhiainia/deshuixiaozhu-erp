@php
use App\Services\Billing;
@endphp
<a class="back" href="/admin/deliveries">← 返回配送管理</a>
<div class="page-head">
    <div><h1>代客下单</h1><p>为指定采购单位录入急单或电话报单，可下当日及后续送货单。</p></div>
</div>

@if($units->isEmpty())
<section class="panel"><p class="empty">请先在「<a href="/admin/manage#units">基础设置</a>」添加采购单位。</p></section>
@else
<form class="filter" method="get" action="/admin/orders/new">
    <label>采购单位<select name="unit_id" onchange="this.form.submit()">
        @foreach($units as $u)
            <option value="{{ $u->id }}" @selected((int)$u->id === $selectedUnitId)>{{ $u->name }}</option>
        @endforeach
    </select></label>
    <label>送货日期<input type="date" name="delivery_date" value="{{ $day }}" min="{{ $minDay }}" max="{{ $maxDay }}" required></label>
    <button class="button">刷新报价与收货点</button>
</form>

<form method="post" action="/admin/orders" class="panel" style="margin-top:14px">
    @csrf
    <input type="hidden" name="token" value="{{ old('token', $token) }}">
    <input type="hidden" name="unit_id" value="{{ $selectedUnitId }}">
    <div class="form-grid" style="margin-bottom:16px">
        <label>送货日期<input type="date" name="delivery_date" value="{{ old('delivery_date', $day) }}" min="{{ $minDay }}" max="{{ $maxDay }}" required></label>
        <label>收货点<select name="site_id">
            <option value="">单位默认收货地址</option>
            @foreach($sites as $s)
                <option value="{{ $s->id }}" @selected(old('site_id') == $s->id)>{{ $s->name }}（{{ $s->contact }}）</option>
            @endforeach
        </select></label>
        <label class="span">订货备注<input name="note" maxlength="500" value="{{ old('note') }}" placeholder="可选，如：电话急单、整箱发货"></label>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>分类</th><th>商品</th><th>规格</th><th>执行单价</th><th>订购数量</th></tr>
            </thead>
            <tbody>
            @forelse($products as $p)
                <tr>
                    <td>{{ $p->category }}</td>
                    <td><strong>{{ $p->name }}</strong></td>
                    <td>{{ $p->spec }}</td>
                    <td>{{ Billing::show($p->effective_price_cents) }} / {{ $p->measure }}</td>
                    <td>
                        <input class="small-input" type="number" name="items[{{ $p->id }}]" step="0.01" min="0" max="999999.99" inputmode="decimal" value="{{ old('items.'.$p->id) }}" aria-label="{{ $p->name }}订购数量">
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
        <div style="margin-top:16px"><button class="primary">提交代客订货单</button></div>
    @endif
</form>
@endif
