@php
use App\Services\Billing;
use App\Services\PayablesLedger;
$tabs = [
    'payables' => '应付账款',
    'aging' => '账龄分析',
    'expenses' => '费用管理',
];
@endphp
<div class="page-head">
    <div><h1>应付及费用</h1><p>核算上游供应商应付货款、跨期应收应付账龄与日常经营费用。</p></div>
    <div class="page-head-actions">
        <a class="button export-button" href="/admin/finance/export?period={{ $period }}&as_of={{ $asOf }}">导出 Excel</a>
    </div>
</div>

<nav class="supplier-tabs" aria-label="应付及费用模块">
    @foreach($tabs as $key => $label)
        <a href="/admin/finance?tab={{ $key }}&period={{ $period }}" @if($activeTab === $key) aria-current="page" @endif>
            <span>{{ $label }}</span>
            <small>{{ $tabCounts[$key] ?? 0 }}</small>
        </a>
    @endforeach
</nav>

@if($activeTab === 'payables')
    <form class="filter" method="get" action="/admin/finance">
        <input type="hidden" name="tab" value="payables">
        <label>账期<input name="period" type="month" value="{{ $period }}" required></label>
        <label>供应商<select name="supplier_id"><option value="">全部供应商</option>
            @foreach($suppliers as $s)<option value="{{ $s->id }}" @selected($selectedSupplier === (int)$s->id)>{{ $s->name }}</option>@endforeach
        </select></label>
        <button class="primary">查询</button>
    </form>

    @php $apTotals = $payables['totals']; @endphp
    <section class="panel">
        <h2>{{ $period }} 上游应付概览</h2>
        <div class="table-wrap"><table>
            <thead><tr><th>采购入库</th><th>采购退货</th><th>本期应付</th><th>本期已付</th><th>待付余额</th><th>超付余额</th></tr></thead>
            <tbody><tr>
                <td><strong>{{ Billing::show($apTotals['purchased']) }}</strong></td>
                <td><strong>{{ Billing::show($apTotals['returned']) }}</strong></td>
                <td><strong>{{ Billing::show($apTotals['due']) }}</strong></td>
                <td><strong>{{ Billing::show($apTotals['paid']) }}</strong></td>
                <td><strong>{{ Billing::show($apTotals['open']) }}</strong></td>
                <td><strong>{{ Billing::show($apTotals['over']) }}</strong></td>
            </tr></tbody>
        </table></div>
    </section>

    <section class="panel">
        <h2>供应商应付明细</h2>
        <div class="table-wrap"><table>
            <thead><tr><th>供应商</th><th>主营品类</th><th>采购入库</th><th>采购退货</th><th>本期应付</th><th>本期已付</th><th>待付余额</th></tr></thead>
            <tbody>
            @forelse($payables['rows'] as $row)
                @continue($selectedSupplier && $row['id'] !== $selectedSupplier)
                @php $balance = $row['due'] - $row['paid']; @endphp
                <tr>
                    <td>{{ $row['name'] }}@if(!$row['active']) <span class="tag cancelled">已停用</span>@endif</td>
                    <td>{{ $row['category'] }}</td>
                    <td>{{ Billing::show($row['purchased']) }}</td>
                    <td>{{ Billing::show($row['returned']) }}</td>
                    <td>{{ Billing::show($row['due']) }}</td>
                    <td>{{ Billing::show($row['paid']) }}</td>
                    <td>{{ $balance < 0 ? '超付 '.Billing::show(-$balance) : Billing::show($balance) }}</td>
                </tr>
            @empty
                <tr><td colspan="7">暂无上游供应商。</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    @if($suppliers->isNotEmpty())
    <section class="panel">
        <h2>登记供应商付款</h2>
        <form class="form-grid" method="post" action="/admin/supplier-payments">@csrf
            <input type="hidden" name="period" value="{{ $period }}">
            <input type="hidden" name="token" value="{{ old('token', $token) }}">
            <label>供应商<select name="supplier_id" required><option value="">选择供应商</option>
                @foreach($suppliers as $s)<option value="{{ $s->id }}" @selected(old('supplier_id', $selectedSupplier) == $s->id)>{{ $s->name }}</option>@endforeach
            </select></label>
            <label>付款日期<input type="date" name="paid_on" value="{{ old('paid_on', today()->toDateString()) }}" required></label>
            <label>付款金额（元）<input type="number" name="amount" min="0.01" max="999999.99" step="0.01" value="{{ old('amount') }}" required></label>
            <label>结算方式<select name="method" required>
                @foreach(PayablesLedger::PAYMENT_METHODS as $m)<option value="{{ $m }}" @selected(old('method') === $m)>{{ $m }}</option>@endforeach
            </select></label>
            <label class="span">备注或打款凭证号<input name="note" maxlength="200" value="{{ old('note') }}"></label>
            <div class="end"><button class="primary">登记付款至 {{ $period }}</button></div>
        </form>
    </section>
    @endif

    <section class="panel">
        <h2>{{ $period }} 付款记录</h2>
        <div class="table-wrap"><table>
            <thead><tr><th>付款日期</th><th>供应商</th><th>结算方式</th><th>实付金额</th><th>备注</th><th>操作</th></tr></thead>
            <tbody>
            @forelse($payments as $p)
                <tr>
                    <td>{{ $p->paid_on }} · #{{ $p->id }}</td>
                    <td>{{ $p->supplier_name }}</td>
                    <td>{{ $p->method }}</td>
                    <td>{{ Billing::show($p->amount_cents) }}</td>
                    <td>{{ $p->note }}</td>
                    <td>@if($p->voided_at)
                        <span class="tag cancelled">已作废</span> {{ $p->void_reason }}
                    @else
                        <form method="post" action="/admin/supplier-payments/{{ $p->id }}/void" class="filter" data-confirm="确定作废这笔付款记录？">@csrf
                            <input name="reason" required maxlength="200" aria-label="作废原因" placeholder="作废原因"><button class="danger">作废</button>
                        </form>
                    @endif</td>
                </tr>
            @empty
                <tr><td colspan="6">本期暂无付款记录。</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @include('pagination', ['pager' => $payments])
    </section>

@elseif($activeTab === 'aging')
    <form class="filter" method="get" action="/admin/finance">
        <input type="hidden" name="tab" value="aging">
        <input type="hidden" name="period" value="{{ $period }}">
        <label>截止日期<input type="date" name="as_of" value="{{ $asOf }}" required></label>
        <button class="primary">测算账龄</button>
    </form>
    <p class="muted" style="margin:10px 0 14px">按账期月末起算，富余回款/退货按先进先出（FIFO）自动冲抵最早未结清欠款。</p>

    @foreach([
        ['title' => '下游应收账款账龄（AR）', 'col' => '结算对象', 'data' => $aging['receivables'], 'isAr' => true],
        ['title' => '上游应付账款账龄（AP）', 'col' => '供应商', 'data' => $aging['payables'], 'isAr' => false],
    ] as $section)
        @php $t = $section['data']['totals']; @endphp
        <section class="panel">
            <h2>{{ $section['title'] }}</h2>
            <div class="table-wrap"><table>
                <thead><tr><th>{{ $section['col'] }}</th><th>累计发生</th><th>累计已结</th><th>未结余额</th><th>0–30天</th><th>31–60天</th><th>61–90天</th><th>90天以上</th><th>最早欠款账期</th></tr></thead>
                <tbody>
                @forelse($section['data']['rows'] as $r)
                    <tr>
                        <td><strong>{{ $r['name'] }}</strong>
                            @if($section['isAr'] && $r['merged']) <small class="muted">合并</small>@endif
                            @if($section['isAr'] && $r['pending_orders']) <small class="stock-warning">（{{ $r['pending_orders'] }}单待定价）</small>@endif
                        </td>
                        <td>{{ Billing::show($r['total_due']) }}</td>
                        <td>{{ Billing::show($r['total_paid']) }}</td>
                        <td><strong>{{ Billing::show($r['open']) }}</strong>@if($r['credit']) <small class="stock-up">（预付/超结 {{ Billing::show($r['credit']) }}）</small>@endif</td>
                        <td>{{ Billing::show($r['d0_30']) }}</td>
                        <td>{{ Billing::show($r['d31_60']) }}</td>
                        <td>{{ Billing::show($r['d61_90']) }}</td>
                        <td @class(['stock-warning' => $r['d90_plus'] > 0])><strong>{{ Billing::show($r['d90_plus']) }}</strong></td>
                        <td>{{ $r['oldest_period'] ?? '已结清' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9">暂无往来账款记录。</td></tr>
                @endforelse
                @if($section['data']['rows'])
                    <tr style="background:#f5faf6;font-weight:700">
                        <td>合计</td>
                        <td>{{ Billing::show($t['total_due']) }}</td>
                        <td>{{ Billing::show($t['total_paid']) }}</td>
                        <td>{{ Billing::show($t['open']) }}</td>
                        <td>{{ Billing::show($t['d0_30']) }}</td>
                        <td>{{ Billing::show($t['d31_60']) }}</td>
                        <td>{{ Billing::show($t['d61_90']) }}</td>
                        <td>{{ Billing::show($t['d90_plus']) }}</td>
                        <td>—</td>
                    </tr>
                @endif
                </tbody>
            </table></div>
        </section>
    @endforeach

@else
    <form class="filter" method="get" action="/admin/finance">
        <input type="hidden" name="tab" value="expenses">
        <label>月份<input name="period" type="month" value="{{ $period }}" required></label>
        <label>费用分类<select name="category"><option value="">全部分类</option>
            @foreach(PayablesLedger::expenseCategories() as $c)<option value="{{ $c }}" @selected($selectedCategory === $c)>{{ $c }}</option>@endforeach
        </select></label>
        <button class="primary">查询</button>
    </form>

    <section class="panel">
        <h2>{{ $period }} 费用汇总 · 合计 {{ Billing::show($expenseSummary['total_cents']) }}</h2>
        <div class="table-wrap"><table>
            <thead><tr>@foreach($expenseSummary['byCategory'] as $cat => $amt)<th>{{ $cat }}</th>@endforeach</tr></thead>
            <tbody><tr>@foreach($expenseSummary['byCategory'] as $amt)<td><strong>{{ Billing::show($amt) }}</strong></td>@endforeach</tr></tbody>
        </table></div>
    </section>

    <section class="panel">
        <h2>登记经营费用</h2>
        <form class="form-grid" method="post" action="/admin/expenses">@csrf
            <input type="hidden" name="token" value="{{ old('token', $token) }}">
            <label>费用分类<select name="category" required>
                @foreach(PayablesLedger::expenseCategories() as $c)<option value="{{ $c }}" @selected(old('category') === $c)>{{ $c }}</option>@endforeach
            </select></label>
            <label>发生日期<input type="date" name="occurred_on" value="{{ old('occurred_on', today()->toDateString()) }}" required></label>
            <label>金额（元）<input type="number" name="amount" min="0.01" max="999999.99" step="0.01" value="{{ old('amount') }}" required></label>
            <label>收款方 / 经手对象<input name="payee" maxlength="80" value="{{ old('payee') }}" placeholder="可选，如：中石化、房东"></label>
            <label class="span">费用说明<input name="note" maxlength="200" value="{{ old('note') }}" placeholder="如：配送车 12 月油费"></label>
            <div class="end"><button class="primary">保存费用</button></div>
        </form>
    </section>

    <section class="panel">
        <h2>{{ $period }} 费用明细</h2>
        <div class="table-wrap"><table>
            <thead><tr><th>发生日期</th><th>分类</th><th>金额</th><th>收款方</th><th>经办人</th><th>说明</th><th>操作</th></tr></thead>
            <tbody>
            @forelse($expenses as $e)
                <tr>
                    <td>{{ $e->occurred_on }} · #{{ $e->id }}</td>
                    <td>{{ $e->category }}</td>
                    <td>{{ Billing::show($e->amount_cents) }}</td>
                    <td>{{ $e->payee ?: '—' }}</td>
                    <td>{{ $e->actor }}</td>
                    <td>{{ $e->note }}</td>
                    <td>@if($e->voided_at)
                        <span class="tag cancelled">已作废</span> {{ $e->void_reason }}
                    @else
                        <form method="post" action="/admin/expenses/{{ $e->id }}/void" class="filter" data-confirm="确定作废这笔费用记录？">@csrf
                            <input name="reason" required maxlength="200" aria-label="作废原因" placeholder="作废原因"><button class="danger">作废</button>
                        </form>
                    @endif</td>
                </tr>
            @empty
                <tr><td colspan="7">本期暂无费用记录。</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @include('pagination', ['pager' => $expenses])
    </section>
@endif
