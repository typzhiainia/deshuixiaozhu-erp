@php use App\Services\Billing; @endphp
<div class="page-head">
    <div>
        <h1>对账结算</h1>
        <p>按送货月份汇总已完成订单的实送金额，线下收款归入所选账期。</p>
    </div>
    <div class="page-head-actions">
        <a class="button" href="/admin/finance?tab=aging">跨期账龄分析</a>
        @if($units->isNotEmpty())
            <button type="button" class="primary"
                    data-drawer-open="drawer-receipt"
                    data-drawer-title="登记线下收款（{{ $period }}）">+ 登记线下收款</button>
        @endif
    </div>
</div>

<div data-pjax-zone="accounts">
    <form class="filter toolbar-inline" method="get" action="/admin/accounts" data-pjax-form>
        <label>账期<input name="period" type="month" value="{{ $period }}" required></label>
        <button class="primary">切换账期</button>
    </form>

    @php $summary = $ledger['totals']; @endphp
    <section class="saas-kpi-grid" aria-label="{{ $period }} 回款概览">
        <div class="saas-kpi-card">
            <span>已计价应收</span>
            <strong>{{ Billing::show($summary['due']) }}</strong>
            <small>{{ $period }} 账期</small>
        </div>
        <div class="saas-kpi-card">
            <span>有效回款</span>
            <strong class="is-positive">{{ Billing::show($summary['paid']) }}</strong>
            <small>对账单回款 {{ Billing::show($statementPaid) }}</small>
        </div>
        <div class="saas-kpi-card is-accent">
            <span>待收余额</span>
            <strong>{{ Billing::show($summary['open']) }}</strong>
            <small>按结算对象独立计算</small>
        </div>
        <div class="saas-kpi-card">
            <span>超收金额</span>
            <strong>{{ Billing::show($summary['over']) }}</strong>
            <small>互不抵扣</small>
        </div>
        <div class="saas-kpi-card">
            <span>待核算订单</span>
            <strong>{{ $summary['pending'] }} 单</strong>
            <small>暂不计入待收/超收</small>
        </div>
    </section>

    <section class="panel">
        <header class="panel-head-row">
            <div>
                <h2>结算明细</h2>
                <p class="panel-sub">按下单时的结算归属汇总。单位直接收款只计入独立账，合并回款请进入合并对账单登记。</p>
            </div>
        </header>
        <div class="table-wrap"><table>
            <thead><tr><th>结算对象</th><th>已计价应收</th><th>已收</th><th>待收</th><th>待核算订单</th><th style="width:140px">对账</th></tr></thead>
            <tbody>
            @forelse($ledger['rows'] as $subject => $row)
                @php $balance = $row['due'] - $row['paid']; @endphp
                <tr>
                    <td><strong>{{ $row['name'] }}</strong></td>
                    <td>{{ Billing::show($row['due']) }}</td>
                    <td>{{ Billing::show($row['paid']) }}</td>
                    <td>
                        @if($row['pending'])
                            <span class="tag submitted">待核算</span>
                        @elseif($balance < 0)
                            <span class="stock-up">超收 {{ Billing::show(-$balance) }}</span>
                        @else
                            <strong>{{ Billing::show($balance) }}</strong>
                        @endif
                    </td>
                    <td>
                        @forelse($row['pending'] as $orderId => $flag)
                            <a href="/orders/{{ $orderId }}">订单 #{{ $orderId }}</a>
                        @empty
                            <span class="muted">—</span>
                        @endforelse
                    </td>
                    <td><a class="row-action-btn" href="/admin/statements/{{ $subject }}?period={{ $period }}">{{ $row['merged'] ? '合并对账单' : '独立对账单' }}</a></td>
                </tr>
            @empty
                <tr><td colspan="6">暂无结算对象。</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    <section class="panel">
        <header class="panel-head-row">
            <div>
                <h2>收款记录</h2>
                <p class="panel-sub">{{ $period }} 账期已登记的线下收款与冲正记录。</p>
            </div>
            @if($units->isNotEmpty())
                <button type="button" class="button"
                        data-drawer-open="drawer-receipt"
                        data-drawer-title="登记线下收款（{{ $period }}）">+ 登记收款</button>
            @endif
        </header>
        <div class="table-wrap"><table>
            <thead><tr><th>登记时间</th><th>结算对象</th><th>实收金额</th><th>备注</th><th style="width:110px">状态 / 操作</th></tr></thead>
            <tbody>
            @forelse($receipts as $receipt)
                <tr>
                    <td>{{ $receipt->created_at }}</td>
                    <td>@if($receipt->subject)
                        <a href="/admin/statements/{{ $receipt->subject }}?period={{ $period }}">{{ $receipt->statement_name }}</a> <small class="muted">· 对账单</small>
                    @else
                        {{ $receipt->unit_name }} <small class="muted">· 直接收款</small>
                    @endif</td>
                    <td><strong>{{ Billing::show($receipt->amount_cents) }}</strong>@if(($receipt->write_off_cents ?? 0) > 0)<br><small class="muted">抹零 {{ Billing::show($receipt->write_off_cents) }}</small>@endif</td>
                    <td class="muted">{{ $receipt->note ?: '—' }}</td>
                    <td>@if($receipt->voided_at)
                        <span class="tag cancelled">已作废</span>
                    @else
                        <button type="button" class="row-action-btn is-danger"
                                data-drawer-open="drawer-void-receipt"
                                data-drawer-title="作废收款记录"
                                data-drawer-action="/admin/receipts/{{ $receipt->id }}/void"
                                data-drawer-meta="{{ ($receipt->subject ? $receipt->statement_name : $receipt->unit_name) }} · 实收 {{ Billing::show($receipt->amount_cents) }}{{ ($receipt->write_off_cents ?? 0) > 0 ? '（抹零 '.Billing::show($receipt->write_off_cents).'）' : '' }}（{{ $receipt->created_at }}）"
                                data-drawer-reset>作废</button>
                    @endif</td>
                </tr>
            @empty
                <tr><td colspan="5">本期暂无收款记录。</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @include('pagination', ['pager' => $receipts])
    </section>
</div>

@if($units->isNotEmpty())
<div class="ui-drawer" id="drawer-receipt" @if($errors->hasAny(['unit_id','amount','period'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-receipt-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-receipt-title">登记线下收款（{{ $period }}）</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/receipts" class="ui-drawer-body">@csrf
            <input type="hidden" name="period" value="{{ $period }}">
            <input type="hidden" name="token" value="{{ old('token', $token) }}">
            <div class="ui-drawer-fields">
                <p class="drawer-tip">已有确认对账单的回款请在对应账单登记。本月按对账单登记合计 {{ Billing::show($statementPaid) }}。</p>
                <label>客户单位<select name="unit_id" required>
                    <option value="">选择单位</option>
                    @foreach($units as $unit)
                        <option value="{{ $unit->id }}" @selected(old('unit_id') == $unit->id)>{{ $unit->name }}</option>
                    @endforeach
                </select></label>
                <label>实收金额（元）<input type="number" name="amount" min="0" max="999999.99" step="0.01" value="{{ old('amount') }}" required placeholder="0.00"></label>
                <label>抹零金额（元，可选）<input type="number" name="write_off" min="0" max="99999.99" step="0.01" value="{{ old('write_off') }}" placeholder="0.00"></label>
                <label>备注<input name="note" maxlength="200" value="{{ old('note') }}" placeholder="可选，如对公转账流水号"></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">登记至 {{ $period }}</button>
            </footer>
        </form>
    </div>
</div>
@endif

<div class="ui-drawer" id="drawer-void-receipt" hidden role="dialog" aria-modal="true" aria-labelledby="drawer-void-receipt-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-void-receipt-title">作废收款记录</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/receipts/0/void" class="ui-drawer-body" data-confirm="确定作废这笔收款记录？">@csrf
            <div class="ui-drawer-fields">
                <p class="drawer-meta" data-drawer-meta-target></p>
                <label>作废原因<textarea name="reason" required maxlength="200" rows="3" placeholder="请填写作废原因，作废后将从已收金额中扣除"></textarea></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="danger">确认作废</button>
            </footer>
        </form>
    </div>
</div>
