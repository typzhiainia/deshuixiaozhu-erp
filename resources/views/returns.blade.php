@php
use App\Http\Controllers\ReturnOrderController;
use App\Services\Billing;
use App\Services\Quantity;
@endphp
<div class="page-head">
    <div>
        <h1>售后退货与折让</h1>
        <p>登记客户退货或质量扣款单，自动冲减对应客户当月应收与账龄，可选退回库存或直接报损。</p>
    </div>
    <div class="page-head-actions">
        @if($units->isNotEmpty())
            <button type="button" class="primary" data-drawer-open="drawer-return">+ 新建售后退货单</button>
        @endif
    </div>
</div>

<form class="filter toolbar-inline" method="get" action="/admin/returns">
    <label>月份<input type="month" name="month" value="{{ $month }}" required></label>
    <label>客户单位
        <select name="unit_id">
            <option value="">全部客户</option>
            @foreach($units as $u)
                <option value="{{ $u->id }}" @selected($selectedUnit === (int) $u->id)>{{ $u->name }}</option>
            @endforeach
        </select>
    </label>
    <button class="button">筛选</button>
</form>

<section class="saas-kpi-grid" aria-label="退货概览">
    <div class="saas-kpi-card is-accent">
        <span>{{ $month }} 有效扣减合计</span>
        <strong>{{ Billing::show($totalAmount) }}</strong>
        <small>已自动冲减客户应收</small>
    </div>
</section>

<section class="panel">
    <header class="panel-head-row">
        <div><h2>退货 / 质量扣款明细</h2></div>
    </header>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>单号</th><th>日期</th><th>客户单位</th><th>商品 / 说明</th><th>数量</th><th>扣减金额</th><th>处理方式</th><th>状态</th><th>操作</th></tr>
            </thead>
            <tbody>
            @forelse($returns as $r)
                <tr>
                    <td><strong>{{ $r->number }}</strong>@if($r->order_number)<br><small class="muted">{{ $r->order_number }}</small>@endif</td>
                    <td>{{ $r->occurred_on }}</td>
                    <td>{{ $r->unit_name }}</td>
                    <td><strong>{{ $r->product_name }}</strong><br><small class="muted">{{ $r->reason }}</small></td>
                    <td>{{ $r->quantity > 0 ? Quantity::show($r->quantity).' '.$r->measure : '—' }}</td>
                    <td><strong>-{{ Billing::show($r->amount_cents) }}</strong></td>
                    <td>{{ ReturnOrderController::DISPOSITIONS[$r->disposition] ?? $r->disposition }}</td>
                    <td>
                        @if($r->voided_at)
                            <span class="tag cancelled">已作废</span>
                        @else
                            <span class="tag delivered">已生效</span>
                        @endif
                    </td>
                    <td>
                        @if(!$r->voided_at)
                            <form method="post" action="/admin/returns/{{ $r->id }}/void" data-confirm="确定作废退货单 {{ $r->number }}？" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">@csrf
                                <input class="return-void-input" name="reason" maxlength="200" required placeholder="作废原因" value="{{ old('reason') }}">
                                <button class="row-action-btn is-danger">作废</button>
                            </form>
                        @else
                            <span class="muted" title="{{ $r->void_reason ?? '' }}">{{ $r->void_reason ?: '—' }}</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="empty">本月暂无售后退货或折让记录。</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @include('pagination', ['pager' => $returns])
</section>

@if($units->isNotEmpty())
<div class="ui-drawer" id="drawer-return" @if($errors->hasAny(['unit_id','product_id','product_name','quantity','amount','disposition','occurred_on'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-return-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-return-title">新建售后退货 / 质量扣款单</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/returns" class="ui-drawer-body">@csrf
            <input type="hidden" name="token" value="{{ old('token', $token) }}">
            <div class="ui-drawer-fields">
                <label>客户单位
                    <select name="unit_id" required>
                        @foreach($units as $u)
                            <option value="{{ $u->id }}" @selected(old('unit_id', $selectedUnit) == $u->id)>{{ $u->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>关联商品（选填）
                    <select name="product_id">
                        <option value="">不关联具体商品（纯折让）</option>
                        @foreach($products as $p)
                            <option value="{{ $p->id }}" @selected(old('product_id') == $p->id)>{{ $p->name }} · {{ $p->spec }} / {{ $p->measure }}</option>
                        @endforeach
                    </select>
                </label>
                <label>自定义说明（未选商品时必填）<input name="product_name" maxlength="80" value="{{ old('product_name') }}" placeholder="如：菜品压损折让"></label>
                <label>退货数量（选填）<input type="number" name="quantity" step="0.01" min="0" max="999999.99" value="{{ old('quantity') }}" placeholder="0.00"></label>
                <label>扣减金额（元）<input type="number" name="amount" step="0.01" min="0.01" max="999999.99" value="{{ old('amount') }}" required placeholder="0.00"></label>
                <label>处理方式
                    <select name="disposition" required>
                        @foreach(ReturnOrderController::DISPOSITIONS as $dk => $dl)
                            <option value="{{ $dk }}" @selected(old('disposition') === $dk)>{{ $dl }}</option>
                        @endforeach
                    </select>
                </label>
                <label>发生日期<input type="date" name="occurred_on" value="{{ old('occurred_on', today()->toDateString()) }}" required></label>
                <label>退货/扣款原因<input name="reason" maxlength="200" value="{{ old('reason') }}" required placeholder="如：到货包装破损、品质不达标"></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">确认登记</button>
            </footer>
        </form>
    </div>
</div>
@endif
