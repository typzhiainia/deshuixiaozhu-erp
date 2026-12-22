@php
    $wechatStmtLines = [
        "【月度对账单 · {$period}】",
        "结算主体：{$name}",
        ($pending ? '已计价含税合计：' : '应收含税合计：').\App\Services\Billing::show($amount),
    ];
    if (($taxAmount ?? 0) > 0) {
        $wechatStmtLines[] = '不含税：'.\App\Services\Billing::show($netAmount).' · 税额：'.\App\Services\Billing::show($taxAmount);
    }
    if ($statement) {
        $wechatStmtLines[] = '已结：'.\App\Services\Billing::show($paid).(($writeOff ?? 0) > 0 ? '（含抹零 '.\App\Services\Billing::show($writeOff).'）' : '').' · 待收：'.\App\Services\Billing::show(max(0, $amount - $paid));
    }
    if (!empty($rows)) {
        $wechatStmtLines[] = '明细（共 '.count($rows).' 笔）：';
        foreach (array_slice($rows, 0, 25) as $r) {
            $isRet = !empty($r['is_return']);
            $qtyStr = $r['quantity'] === null ? '—' : \App\Services\Quantity::show($r['quantity']).$r['measure'];
            $wechatStmtLines[] = $isRet
                ? '- '.substr((string) $r['day'], 5).' [退货/折让] '.$r['name'].' '.$qtyStr.' = '.\App\Services\Billing::show($r['amount'])
                : '- '.substr((string) $r['day'], 5).' '.$r['name'].' '.$qtyStr.' × '.\App\Services\Billing::show($r['price']).' = '.\App\Services\Billing::show($r['amount']);
        }
        if (count($rows) > 25) {
            $wechatStmtLines[] = '……其余 '.(count($rows) - 25).' 笔请见导出 Excel 对账单。';
        }
    }
    $wechatStmtText = implode("\n", $wechatStmtLines);
@endphp
<div class="page-head"><div><h1>月度对账单</h1><p>{{ $name }} · {{ $period }} · {{ $unitOnly ? '仅本单位明细' : ($statement ? ($statement->invoice_path ? '已开票' : '已确认') : '待核对') }}</p></div>
<div class="page-head-actions no-print">
    <button type="button" class="button" data-copy-text="{{ $wechatStmtText }}" data-copy-label="微信对账单">复制微信对账单</button>
    <a class="button export-button" href="/admin/statements/{{ $subject }}/export?period={{ $period }}">导出 Excel</a>
</div></div>
<section class="panel">
    <h2>实送与退货明细</h2>
    <p class="amount-box">
        {{ $pending ? '已计价含税部分' : '应收含税合计' }}　{{ \App\Services\Billing::show($amount) }}
        @if(($taxAmount ?? 0) > 0)
            <small class="muted">（不含税 {{ \App\Services\Billing::show($netAmount) }} · 税额 {{ \App\Services\Billing::show($taxAmount) }}）</small>
        @endif
    </p>
    <div class="table-wrap"><table>
        <thead><tr><th>日期</th><th>下单单位</th><th>类型 / 收货点</th><th>单号</th><th>商品 / 说明</th><th>数量</th><th>含税单价</th><th>税率</th><th>含税金额</th></tr></thead>
        <tbody>
        @forelse($rows as $row)
            @php $isRet = !empty($row['is_return']); @endphp
            <tr><td>{{ $row['day'] }}</td><td>{{ $row['unit'] }}</td><td>{{ $row['site'] ?: '单位默认地址' }}</td>
                <td>{{ $row['number'] }}</td><td>@if($isRet)<span class="tag cancelled" style="margin-right:4px">退货/折让</span>@endif{{ !empty($row['sku']) ? $row['sku'].' · ' : '' }}{{ $row['name'] }} · {{ $row['spec'] }}</td>
                <td>{{ $row['quantity']===null ? '—' : \App\Services\Quantity::show($row['quantity']).' '.$row['measure'] }}</td>
                <td>{{ $isRet ? '—' : \App\Services\Billing::show($row['price']) }}</td>
                <td>{{ \App\Services\Pricing::formatTaxRate((int) ($row['tax_rate_bp'] ?? 0)) }}</td>
                <td>{{ \App\Services\Billing::show($row['amount']) }}</td></tr>
        @empty<tr><td colspan="9">本期暂无已完成订单。</td></tr>@endforelse
        </tbody>
    </table></div>
</section>
@php $canManageStatement = in_array(auth()->user()?->role, ['admin', 'finance'], true); @endphp
<section class="panel no-print">
    @if($unitOnly)
        <p class="muted">仅显示本单位订单，合并对账及统一发票由供货方财务管理。</p>
    @elseif(!$statement)
        @if($canManageStatement)
        <form method="post" action="/admin/statements/{{ $subject }}/confirm?period={{ $period }}" data-confirm="确认该账期？确认后该主体本月订单会锁定。">@csrf
            <button class="primary" @disabled(!$rows || $pending)>确认对账</button>
        </form>
        @else
        <p class="muted">当前账期尚未确认对账，确认后可下载统一发票。</p>
        @endif
    @elseif($statement->invoice_path)
        <a href="/admin/statements/{{ $statement->id }}/invoice">下载统一发票 {{ $statement->invoice_number }}</a>
    @elseif($canManageStatement)
        <h2>关联统一发票</h2>
        <form method="post" action="/admin/statements/{{ $statement->id }}/invoice" enctype="multipart/form-data" class="form-grid">@csrf
            <label>发票号<input name="number" maxlength="80" value="{{ old('number') }}" required></label>
            <label>票面金额（元）<input name="amount" type="number" step="0.01" min="0" value="{{ old('amount', number_format($amount/100, 2, '.', '')) }}" required></label>
            <label>发票 PDF<input name="pdf" type="file" accept="application/pdf" required></label>
            <div><button class="primary">关联发票</button></div>
        </form>
        @if($receipts->whereNull('voided_at')->isEmpty())
        <hr>
        <form method="post" action="/admin/statements/{{ $statement->id }}/reopen" class="filter" data-confirm="确定重新打开该账期？">@csrf
            <label>重新打开原因<input name="reason" maxlength="200" value="{{ old('reason') }}" required></label>
            <button class="button">重新打开账期</button>
        </form>
        @endif
    @else
        <p class="muted">对账单已确认，等待供货方上传统一发票。</p>
    @endif
</section>

@if($statement)
<section class="panel"><h2>发票与回款核对</h2>
<p>应收 {{ \App\Services\Billing::show($amount) }} · 已结 {{ \App\Services\Billing::show($paid) }}@if(($writeOff ?? 0) > 0)（含抹零 {{ \App\Services\Billing::show($writeOff) }}）@endif · 待收 {{ \App\Services\Billing::show(max(0,$amount-$paid)) }}
@if($paid>$amount) · 超收 {{ \App\Services\Billing::show($paid-$amount) }} @endif</p>
@if($statement->invoice_amount_cents!==null)
<p>票面金额 {{ \App\Services\Billing::show($statement->invoice_amount_cents) }} · 开票差额 {{ \App\Services\Billing::show($statement->invoice_amount_cents-$amount) }}</p>
@endif
@if($canManageStatement)
<form method="post" action="/admin/receipts" class="filter">@csrf
<input type="hidden" name="statement_id" value="{{ $statement->id }}">
<input type="hidden" name="period" value="{{ $period }}">
<input type="hidden" name="token" value="{{ old('token', \Illuminate\Support\Str::uuid()) }}">
<label>本次线下到账（元）<input name="amount" type="number" step="0.01" min="0" value="{{ old('amount') }}" required></label>
<label>抹零（元，可选）<input name="write_off" type="number" step="0.01" min="0" value="{{ old('write_off') }}" placeholder="0.00"></label>
<label>备注<input name="note" maxlength="200" value="{{ old('note') }}"></label><button class="primary">登记到账</button>
</form>
@elseif(auth()->user()?->role === 'unit_finance' && $statement)
<form method="post" action="/invoices/statements/{{ $statement->id }}/proof" enctype="multipart/form-data" class="filter" style="margin-top:10px">@csrf
    <label>转账金额（元）<input name="amount" type="number" step="0.01" min="0.01" value="{{ old('amount', number_format(max(0, $amount - $paid) / 100, 2, '.', '')) }}" required></label>
    <label>转账水单照片<input name="proof" type="file" accept="image/jpeg,image/png,image/webp" required></label>
    <label>备注<input name="note" maxlength="200" value="{{ old('note') }}" placeholder="如：对公尾号8888"></label>
    <button class="primary">上传转账凭证</button>
</form>
@endif
@foreach($receipts as $receipt)
<div>{{ $receipt->created_at }} · {{ \App\Services\Billing::show($receipt->amount_cents) }}@if(($receipt->write_off_cents ?? 0) > 0)（抹零 {{ \App\Services\Billing::show($receipt->write_off_cents) }}）@endif · {{ $receipt->note }}
@if($receipt->voided_at) · 已作废
@elseif($canManageStatement)
<form method="post" action="/admin/receipts/{{ $receipt->id }}/void" class="filter" data-confirm="确定作废这笔收款记录？">@csrf
<label>作废原因<input name="reason" required maxlength="200"></label><button class="danger">作废</button>
</form>
@endif</div>
@endforeach
</section>
@endif
