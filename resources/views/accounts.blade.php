@php use App\Services\Billing; @endphp
<div class="page-head"><div><h1>月度账款</h1><p>按送货月份汇总已完成订单的实送金额，线下收款归入所选账期。</p></div><div class="page-head-actions"><a class="button" href="/admin/finance?tab=aging">跨期账龄分析</a></div></div>
<form class="filter" method="get" action="/admin/accounts">
    <label>账期<input name="period" type="month" value="{{ $period }}" required></label>
    <button class="primary">查询</button>
</form>
@php $summary = $ledger['totals']; @endphp
<section class="panel">
    <h2>{{ $period }} 回款概览</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>已计价应收</th><th>有效回款</th><th>待收</th><th>超收</th><th>待核算订单</th></tr></thead>
        <tbody><tr>
            @foreach(['due','paid','open','over'] as $metric)
                <td><strong>{{ Billing::show($summary[$metric]) }}</strong></td>
            @endforeach
            <td>{{ $summary['pending'] }} 单</td>
        </tr></tbody>
    </table></div>
    <p>待收和超收按结算对象分别计算，互不抵扣。含待核算订单的对象暂不计入这两项。</p>
</section>
<section class="panel">
    <h2>结算明细</h2>
    <p>按下单时的结算归属汇总。单位直接收款只计入独立账，合并回款请进入合并对账单登记。</p>
    <div class="table-wrap"><table>
        <thead><tr><th>结算对象</th><th>已计价应收</th><th>已收</th><th>待收</th><th>待核算订单</th><th>对账</th></tr></thead>
        <tbody>
        @forelse($ledger['rows'] as $subject => $row)
            @php $balance = $row['due'] - $row['paid']; @endphp
            <tr>
                <td>{{ $row['name'] }}</td>
                <td>{{ Billing::show($row['due']) }}</td>
                <td>{{ Billing::show($row['paid']) }}</td>
                <td>{{ $row['pending'] ? '待核算' : ($balance < 0 ? '超收 '.Billing::show(-$balance) : Billing::show($balance)) }}</td>
                <td>
                    @forelse($row['pending'] as $orderId => $flag)
                        <a href="/orders/{{ $orderId }}">订单 #{{ $orderId }}</a>
                    @empty
                        —
                    @endforelse
                </td>
                <td><a href="/admin/statements/{{ $subject }}?period={{ $period }}">{{ $row['merged'] ? '合并对账单' : '单位独立对账单' }}</a></td>
            </tr>
        @empty
            <tr><td colspan="6">暂无结算对象。</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>
@if($units->isNotEmpty())
<section class="panel">
    <h2>登记单位线下收款</h2>
    <p>已有确认对账单的回款请在对应账单登记。本月按对账单登记合计 {{ \App\Services\Billing::show($statementPaid) }}，可进入对账单核对余额。</p>
    <form class="form-grid" method="post" action="/admin/receipts">
        @csrf
        <input type="hidden" name="period" value="{{ $period }}">
        <input type="hidden" name="token" value="{{ old('token', $token) }}">
        <label>单位<select name="unit_id" required>
            <option value="">选择单位</option>
            @foreach($units as $unit)
                <option value="{{ $unit->id }}" @selected(old('unit_id') == $unit->id)>{{ $unit->name }}</option>
            @endforeach
        </select></label>
        <label>实收金额（元）<input type="number" name="amount" min="0.01" max="999999.99" step="0.01" value="{{ old('amount') }}" required></label>
        <label>备注<input name="note" maxlength="200" value="{{ old('note') }}"></label>
        <div class="end"><button class="primary">登记至 {{ $period }}</button></div>
    </form>
</section>
@endif
<section class="panel">
    <h2>收款记录</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>登记时间</th><th>结算对象</th><th>实收金额</th><th>备注</th><th>更正</th></tr></thead>
        <tbody>
        @forelse($receipts as $receipt)
            <tr><td>{{ $receipt->created_at }}</td><td>@if($receipt->subject)
                <a href="/admin/statements/{{ $receipt->subject }}?period={{ $period }}">{{ $receipt->statement_name }} · 对账单</a>
            @else
                {{ $receipt->unit_name }} · 直接收款
            @endif</td><td>{{ Billing::show($receipt->amount_cents) }}</td><td>{{ $receipt->note }}</td>
            <td>@if($receipt->voided_at) 已作废 @else
                <form method="post" action="/admin/receipts/{{ $receipt->id }}/void" class="filter" data-confirm="作废这笔收款？">@csrf
                    <input name="reason" required maxlength="200" aria-label="作废原因" placeholder="作废原因"><button class="danger">作废</button>
                </form>
            @endif</td></tr>
        @empty
            <tr><td colspan="5">本期暂无收款记录。</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @include('pagination', ['pager' => $receipts])
</section>
