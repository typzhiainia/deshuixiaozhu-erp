@php
use App\Services\Billing;
use App\Services\PayablesLedger;
$tabs = [
    'payables' => '应付账款',
    'aging' => '账龄分析',
    'expenses' => '费用管理',
];
@endphp
<div data-pjax-zone="finance">
<div class="page-head">
    <div>
        <h1>应付及费用</h1>
        <p>核算上游供应商应付货款、跨期应收应付账龄与日常经营费用。</p>
    </div>
    <div class="page-head-actions">
        <a class="button export-button" href="/admin/finance/export?period={{ $period }}&as_of={{ $asOf }}">导出 Excel</a>
        @if($activeTab === 'payables' && $suppliers->isNotEmpty())
            <button type="button" class="primary"
                    data-drawer-open="drawer-supplier-payment"
                    data-drawer-title="登记供应商付款（{{ $period }}）">+ 登记付款</button>
        @elseif($activeTab === 'expenses')
            <button type="button" class="primary"
                    data-drawer-open="drawer-expense"
                    data-drawer-title="登记经营费用">+ 登记费用</button>
        @endif
    </div>
</div>

    <nav class="supplier-tabs" aria-label="应付及费用模块">
        @foreach($tabs as $key => $label)
            <a href="/admin/finance?tab={{ $key }}&period={{ $period }}" data-pjax @if($activeTab === $key) aria-current="page" @endif>
                <span>{{ $label }}</span>
                <small>{{ $tabCounts[$key] ?? 0 }}</small>
            </a>
        @endforeach
    </nav>

    @if($activeTab === 'payables')
        <form class="filter toolbar-inline" method="get" action="/admin/finance" data-pjax-form>
            <input type="hidden" name="tab" value="payables">
            <label>账期<input name="period" type="month" value="{{ $period }}" required></label>
            <label>供应商<select name="supplier_id"><option value="">全部供应商</option>
                @foreach($suppliers as $s)<option value="{{ $s->id }}" @selected($selectedSupplier === (int)$s->id)>{{ $s->name }}</option>@endforeach
            </select></label>
            <button class="primary">查询</button>
            @if($selectedSupplier)<a href="/admin/finance?tab=payables&period={{ $period }}" data-pjax>重置</a>@endif
        </form>

        @php $apTotals = $payables['totals']; @endphp
        <section class="saas-kpi-grid" aria-label="{{ $period }} 上游应付概览">
            <div class="saas-kpi-card">
                <span>采购入库</span>
                <strong>{{ Billing::show($apTotals['purchased']) }}</strong>
                <small>退货 {{ Billing::show($apTotals['returned']) }}</small>
            </div>
            <div class="saas-kpi-card">
                <span>本期应付</span>
                <strong>{{ Billing::show($apTotals['due']) }}</strong>
                <small>入库 − 退货</small>
            </div>
            <div class="saas-kpi-card">
                <span>本期已付</span>
                <strong class="is-positive">{{ Billing::show($apTotals['paid']) }}</strong>
                <small>有效付款合计</small>
            </div>
            <div class="saas-kpi-card is-accent">
                <span>待付余额</span>
                <strong>{{ Billing::show($apTotals['open']) }}</strong>
                <small>超付 {{ Billing::show($apTotals['over']) }}</small>
            </div>
        </section>

        <section class="panel">
            <header class="panel-head-row">
                <div>
                    <h2>供应商应付明细</h2>
                    <p class="panel-sub">{{ $period }} 账期按上游供应商汇总的采购入库、退货与待付余额。</p>
                </div>
                @if($suppliers->isNotEmpty())
                    <button type="button" class="button"
                            data-drawer-open="drawer-supplier-payment"
                            data-drawer-title="登记供应商付款（{{ $period }}）">+ 登记供应商付款</button>
                @endif
            </header>
            <div class="table-wrap"><table>
                <thead><tr><th>供应商</th><th>主营品类</th><th>采购入库</th><th>采购退货</th><th>本期应付</th><th>本期已付</th><th>待付余额</th><th style="width:150px">对账明细</th></tr></thead>
                <tbody>
                @forelse($payables['rows'] as $row)
                    @continue($selectedSupplier && $row['id'] !== $selectedSupplier)
                    @php $balance = $row['due'] - $row['paid']; @endphp
                    <tr>
                        <td><a href="/admin/finance?tab=payables&period={{ $period }}&supplier_id={{ $row['id'] }}" data-pjax><strong>{{ $row['name'] }}</strong></a>@if(!$row['active']) <span class="tag cancelled">已停用</span>@endif</td>
                        <td>{{ $row['category'] }}</td>
                        <td>{{ Billing::show($row['purchased']) }}</td>
                        <td>{{ Billing::show($row['returned']) }}</td>
                        <td>{{ Billing::show($row['due']) }}</td>
                        <td>{{ Billing::show($row['paid']) }}</td>
                        <td>@if($balance < 0)<span class="stock-up">超付 {{ Billing::show(-$balance) }}</span>@else<strong>{{ Billing::show($balance) }}</strong>@endif</td>
                        <td>
                            <a class="row-action-btn" href="/admin/finance/suppliers/{{ $row['id'] }}/export?period={{ $period }}">导出对账单</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8">暂无上游供应商。</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>

        @if(!empty($supplierStatement))
        <section class="panel">
            <header class="panel-head-row">
                <div>
                    <h2>{{ $supplierStatement['supplier']->name }} · {{ $period }} 入库与退货往来明细</h2>
                    <p class="panel-sub">期初未结 {{ Billing::show($supplierStatement['opening_cents']) }} ＋ 本期净应付 {{ Billing::show($supplierStatement['due_cents']) }} − 本期已付 {{ Billing::show($supplierStatement['paid_cents']) }} ＝ 期末未结 <strong>{{ Billing::show($supplierStatement['closing_cents']) }}</strong></p>
                </div>
                <a class="button export-button" href="/admin/finance/suppliers/{{ $supplierStatement['supplier']->id }}/export?period={{ $period }}">导出该供应商对账单 (.xlsx)</a>
            </header>
            <div class="table-wrap"><table>
                <thead><tr><th>登记时间</th><th>类型</th><th>商品</th><th>数量</th><th>入库单价</th><th>应付变动</th><th>经办人</th><th>备注</th></tr></thead>
                <tbody>
                @forelse($supplierStatement['movements'] as $m)
                    <tr>
                        <td>{{ $m->created_at }} · #{{ $m->id }}</td>
                        <td><span class="tag {{ $m->kind === 'purchase' ? 'delivered' : 'submitted' }}">{{ $m->kind === 'purchase' ? '采购入库' : '采购退货' }}</span></td>
                        <td><strong>{{ $m->name }}</strong> <small class="muted">{{ $m->spec }}</small></td>
                        <td>{{ \App\Services\Quantity::show($m->quantity) }} {{ $m->measure }}</td>
                        <td>{{ $m->unit_cost_cents !== null ? Billing::show($m->unit_cost_cents).'/'.$m->measure : '均价冲减' }}</td>
                        <td class="{{ $m->value_cents >= 0 ? '' : 'stock-up' }}"><strong>{{ Billing::show($m->value_cents) }}</strong></td>
                        <td>{{ $m->actor }}</td>
                        <td class="muted">{{ $m->note ?: '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8">该供应商本月暂无入库或退货流水。</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
        @endif

        <section class="panel">
            <header class="panel-head-row">
                <div>
                    <h2>{{ $period }} 付款记录</h2>
                    <p class="panel-sub">已登记的供应商货款打款流水。</p>
                </div>
            </header>
            <div class="table-wrap"><table>
                <thead><tr><th>付款日期</th><th>供应商</th><th>结算方式</th><th>实付金额</th><th>备注</th><th style="width:120px">状态 / 操作</th></tr></thead>
                <tbody>
                @forelse($payments as $p)
                    <tr>
                        <td>{{ $p->paid_on }} · #{{ $p->id }}</td>
                        <td><strong>{{ $p->supplier_name }}</strong></td>
                        <td>{{ $p->method }}</td>
                        <td><strong>{{ Billing::show($p->amount_cents) }}</strong></td>
                        <td class="muted">{{ $p->note ?: '—' }}</td>
                        <td>@if($p->voided_at)
                            <span class="tag cancelled">已作废</span> <small class="muted">{{ $p->void_reason }}</small>
                        @else
                            <button type="button" class="row-action-btn is-danger"
                                    data-drawer-open="drawer-void-finance"
                                    data-drawer-title="作废付款记录"
                                    data-drawer-action="/admin/supplier-payments/{{ $p->id }}/void"
                                    data-drawer-meta="{{ $p->supplier_name }} · {{ $p->method }} {{ Billing::show($p->amount_cents) }}（{{ $p->paid_on }}）"
                                    data-drawer-reset>作废</button>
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
        <form class="filter toolbar-inline" method="get" action="/admin/finance" data-pjax-form>
            <input type="hidden" name="tab" value="aging">
            <input type="hidden" name="period" value="{{ $period }}">
            <label>截止日期<input type="date" name="as_of" value="{{ $asOf }}" required></label>
            <button class="primary">测算账龄</button>
            <span class="muted" style="font-size:13px">按账期月末起算，富余回款/退货按先进先出（FIFO）自动冲抵最早未结清欠款。</span>
        </form>

        @foreach([
            ['title' => '下游应收账款账龄（AR）', 'col' => '结算对象', 'data' => $aging['receivables'], 'isAr' => true],
            ['title' => '上游应付账款账龄（AP）', 'col' => '供应商', 'data' => $aging['payables'], 'isAr' => false],
        ] as $section)
            @php $t = $section['data']['totals']; @endphp
            <section class="panel">
                <header class="panel-head-row">
                    <div><h2>{{ $section['title'] }}</h2></div>
                </header>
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
                        <tr class="current-period-row">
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
        <form class="filter toolbar-inline" method="get" action="/admin/finance" data-pjax-form>
            <input type="hidden" name="tab" value="expenses">
            <label>月份<input name="period" type="month" value="{{ $period }}" required></label>
            <label>费用分类<select name="category"><option value="">全部分类</option>
                @foreach(PayablesLedger::expenseCategories() as $c)<option value="{{ $c }}" @selected($selectedCategory === $c)>{{ $c }}</option>@endforeach
            </select></label>
            <button class="primary">查询</button>
            @if($selectedCategory)<a href="/admin/finance?tab=expenses&period={{ $period }}" data-pjax>重置</a>@endif
        </form>

        <section class="panel">
            <header class="panel-head-row">
                <div>
                    <h2>{{ $period }} 费用汇总 · 合计 {{ Billing::show($expenseSummary['total_cents']) }}</h2>
                    <p class="panel-sub">按经营费用科目汇总的当月支出分布。</p>
                </div>
                <button type="button" class="primary"
                        data-drawer-open="drawer-expense"
                        data-drawer-title="登记经营费用">+ 登记费用</button>
            </header>
            <div class="table-wrap"><table>
                <thead><tr>@foreach($expenseSummary['byCategory'] as $cat => $amt)<th>{{ $cat }}</th>@endforeach</tr></thead>
                <tbody><tr>@foreach($expenseSummary['byCategory'] as $amt)<td><strong>{{ Billing::show($amt) }}</strong></td>@endforeach</tr></tbody>
            </table></div>
        </section>

        <section class="panel">
            <header class="panel-head-row">
                <div>
                    <h2>{{ $period }} 费用明细</h2>
                    <p class="panel-sub">登记的日常经营支出流水。</p>
                </div>
            </header>
            <div class="table-wrap"><table>
                <thead><tr><th>发生日期</th><th>分类</th><th>金额</th><th>收款方</th><th>经办人</th><th>说明</th><th style="width:120px">状态 / 操作</th></tr></thead>
                <tbody>
                @forelse($expenses as $e)
                    <tr>
                        <td>{{ $e->occurred_on }} · #{{ $e->id }}</td>
                        <td><span class="tag">{{ $e->category }}</span></td>
                        <td><strong>{{ Billing::show($e->amount_cents) }}</strong></td>
                        <td>{{ $e->payee ?: '—' }}</td>
                        <td>{{ $e->actor }}</td>
                        <td class="muted">{{ $e->note ?: '—' }}</td>
                        <td>@if($e->voided_at)
                            <span class="tag cancelled">已作废</span> <small class="muted">{{ $e->void_reason }}</small>
                        @else
                            <button type="button" class="row-action-btn is-danger"
                                    data-drawer-open="drawer-void-finance"
                                    data-drawer-title="作废费用记录"
                                    data-drawer-action="/admin/expenses/{{ $e->id }}/void"
                                    data-drawer-meta="{{ $e->category }} · {{ Billing::show($e->amount_cents) }}（{{ $e->occurred_on }}）"
                                    data-drawer-reset>作废</button>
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

@if($suppliers->isNotEmpty())
<div class="ui-drawer" id="drawer-supplier-payment" @if($activeTab === 'payables' && $errors->hasAny(['supplier_id','paid_on','amount','method','period','note'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-sp-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-sp-title">登记供应商付款（{{ $period }}）</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form class="ui-drawer-body" method="post" action="/admin/supplier-payments">@csrf
            <input type="hidden" name="period" value="{{ $period }}">
            <input type="hidden" name="token" value="{{ old('token', $token) }}">
            <div class="ui-drawer-fields">
                <label>供应商<select name="supplier_id" required><option value="">选择供应商</option>
                    @foreach($suppliers as $s)<option value="{{ $s->id }}" @selected(old('supplier_id', $selectedSupplier) == $s->id)>{{ $s->name }}</option>@endforeach
                </select></label>
                <label>付款日期<input type="date" name="paid_on" value="{{ old('paid_on', today()->toDateString()) }}" required></label>
                <label>付款金额（元）<input type="number" name="amount" min="0.01" max="999999.99" step="0.01" value="{{ old('amount') }}" required placeholder="0.00"></label>
                <label>结算方式<select name="method" required>
                    @foreach(PayablesLedger::PAYMENT_METHODS as $m)<option value="{{ $m }}" @selected(old('method') === $m)>{{ $m }}</option>@endforeach
                </select></label>
                <label>备注或打款凭证号<input name="note" maxlength="200" value="{{ old('note') }}" placeholder="可选"></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">登记付款至 {{ $period }}</button>
            </footer>
        </form>
    </div>
</div>
@endif

<div class="ui-drawer" id="drawer-expense" @if($activeTab === 'expenses' && $errors->hasAny(['category','occurred_on','amount','payee','note'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-exp-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-exp-title">登记经营费用</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form class="ui-drawer-body" method="post" action="/admin/expenses">@csrf
            <input type="hidden" name="token" value="{{ old('token', $token) }}">
            <div class="ui-drawer-fields">
                <label>费用分类<select name="category" required>
                    @foreach(PayablesLedger::expenseCategories() as $c)<option value="{{ $c }}" @selected(old('category') === $c)>{{ $c }}</option>@endforeach
                </select></label>
                <label>发生日期<input type="date" name="occurred_on" value="{{ old('occurred_on', today()->toDateString()) }}" required></label>
                <label>金额（元）<input type="number" name="amount" min="0.01" max="999999.99" step="0.01" value="{{ old('amount') }}" required placeholder="0.00"></label>
                <label>收款方 / 经手对象<input name="payee" maxlength="80" value="{{ old('payee') }}" placeholder="可选，如：中石化、房东"></label>
                <label>费用说明<textarea name="note" maxlength="200" rows="3" placeholder="如：配送车 12 月油费">{{ old('note') }}</textarea></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">保存费用</button>
            </footer>
        </form>
    </div>
</div>
</div>

<div class="ui-drawer" id="drawer-void-finance" hidden role="dialog" aria-modal="true" aria-labelledby="drawer-vf-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-vf-title">作废记录</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/expenses/0/void" class="ui-drawer-body" data-confirm="确定作废这笔记录？">@csrf
            <div class="ui-drawer-fields">
                <p class="drawer-meta" data-drawer-meta-target></p>
                <label>作废原因<textarea name="reason" required maxlength="200" rows="3" placeholder="请填写作废原因"></textarea></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="danger">确认作废</button>
            </footer>
        </form>
    </div>
</div>
