@php
use App\Services\Billing;
use App\Services\BusinessAnalytics;
use App\Services\Quantity;
@endphp
<div class="page-head">
    <div>
        <h1>经营驾驶舱</h1>
        <p>汇总月度销售毛利、库存损耗、日常费用与净利，分析客户及单品盈利能力。</p>
    </div>
    <div class="page-head-actions">
        <a class="button export-button" href="/admin/management/export?period={{ $period }}">导出经营报表</a>
    </div>
</div>

<div data-pjax-zone="management">
    <form class="filter toolbar-inline" method="get" action="/admin/management" data-pjax-form>
        <label>统计月份<input name="period" type="month" value="{{ $period }}" required></label>
        <button class="primary">查询</button>
    </form>

    <section class="saas-kpi-grid is-6col" aria-label="经营损益概览">
        <div class="saas-kpi-card">
            <span>配比销售额</span>
            <strong>{{ Billing::show($summary['revenue_cents']) }}</strong>
            <small>含税 · 税额 {{ Billing::show($summary['tax_cents']) }} · {{ $summary['order_count'] }} 笔</small>
        </div>
        <div class="saas-kpi-card">
            <span>销售成本</span>
            <strong>{{ Billing::show($summary['cost_cents']) }}</strong>
            <small>配比出库成本（不含税）</small>
        </div>
        <div class="saas-kpi-card">
            <span>销售毛利</span>
            <strong>{{ Billing::show($summary['gross_profit_cents']) }}</strong>
            <small>毛利率 {{ BusinessAnalytics::formatMargin($summary['margin_bp']) }}</small>
        </div>
        <div class="saas-kpi-card">
            <span>库存净损耗</span>
            <strong>{{ Billing::show($summary['shrinkage_cents']) }}</strong>
            <small>损耗＋盘亏−盘盈</small>
        </div>
        <div class="saas-kpi-card">
            <span>经营费用</span>
            <strong>{{ Billing::show($summary['expense_cents']) }}</strong>
            <small><a href="/admin/finance?tab=expenses&period={{ $period }}">查看费用明细</a></small>
        </div>
        <div class="saas-kpi-card is-accent">
            <span>月度经营净利</span>
            <strong>{{ Billing::show($summary['net_profit_cents']) }}</strong>
            <small>毛利 − 损耗 − 费用</small>
        </div>
    </section>

    @if($summary['missing_lines'])
        <p class="stock-warning-banner">提示：本月有 {{ $summary['missing_lines'] }} 行实送明细缺少售价或出库成本（如未建账商品），已从配比毛利核算中排除；本月已定价实送总额为 {{ Billing::show($summary['priced_revenue_cents']) }}。</p>
    @endif

    @if($invertedPrices || $lossLines)
    <section class="panel">
        <header class="panel-head-row">
            <div>
                <h2>价格倒挂与亏本预警（{{ count($invertedPrices) + count($lossLines) }} 项）</h2>
                <p class="panel-sub">关注售价低于库存移动均价或实送亏损的异常明细。</p>
            </div>
        </header>
        @if($invertedPrices)
        <h3 style="font-size:14px;margin:0 0 8px;color:var(--ink-2)">当前报价倒挂（在售售价低于库存移动均价）</h3>
        <div class="table-wrap" style="margin-bottom:14px"><table>
            <thead><tr><th>商品</th><th>规格</th><th>报价范围</th><th>当前售价（不含税）</th><th>库存移动均价（不含税）</th><th>每单位倒挂</th></tr></thead>
            <tbody>
            @foreach($invertedPrices as $a)
                <tr>
                    <td><strong>{{ $a['product_name'] }}</strong></td>
                    <td>{{ $a['spec'] }} / {{ $a['measure'] }}</td>
                    <td>{{ $a['scope'] }}</td>
                    <td>{{ Billing::show($a['sell_cents']) }}</td>
                    <td>{{ Billing::show($a['avg_cost_cents']) }}</td>
                    <td class="biz-alert">−{{ Billing::show($a['diff_cents']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @endif

        @if($lossLines)
        <h3 style="font-size:14px;margin:4px 0 8px;color:var(--ink-2)">本月亏本实送明细（实送金额低于出库成本）</h3>
        <div class="table-wrap"><table>
            <thead><tr><th>订单号</th><th>送货日期</th><th>采购单位</th><th>商品</th><th>实送量</th><th>实送含税金额</th><th>实送不含税金额</th><th>出库成本</th><th>亏损额</th></tr></thead>
            <tbody>
            @foreach($lossLines as $l)
                <tr>
                    <td><a href="/orders/{{ $l['order_id'] }}">{{ $l['number'] }}</a></td>
                    <td>{{ $l['delivery_date'] }}</td>
                    <td>{{ $l['unit_name'] }}</td>
                    <td>{{ $l['product_name'] }}</td>
                    <td>{{ Quantity::show($l['actual']) }} {{ $l['measure'] }}</td>
                    <td>{{ Billing::show($l['revenue_cents']) }}</td>
                    <td>{{ Billing::show($l['net_revenue_cents']) }}</td>
                    <td>{{ Billing::show($l['cost_cents']) }}</td>
                    <td class="biz-alert">−{{ Billing::show($l['loss_cents']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
    </section>
    @endif

    <section class="panel">
        <header class="panel-head-row">
            <div><h2>近 6 个月经营损益趋势</h2></div>
        </header>
        <div class="table-wrap"><table>
            <thead><tr><th>月份</th><th>配比销售额</th><th>其中税额</th><th>销售成本</th><th>销售毛利</th><th>库存净损耗</th><th>经营费用</th><th>经营净利</th></tr></thead>
            <tbody>
            @foreach($trend as $m => $row)
                <tr @if($m === $period) style="background:#f4faf6;font-weight:700" @endif>
                    <td>{{ $m }}</td>
                    <td>{{ Billing::show($row['revenue_cents']) }}</td>
                    <td>{{ Billing::show($row['tax_cents']) }}</td>
                    <td>{{ Billing::show($row['cost_cents']) }}</td>
                    <td>{{ Billing::show($row['gross_profit_cents']) }}</td>
                    <td>{{ Billing::show($row['shrinkage_cents']) }}</td>
                    <td>{{ Billing::show($row['expense_cents']) }}</td>
                    <td @class(['biz-alert' => $row['net_profit_cents'] < 0])>{{ Billing::show($row['net_profit_cents']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </section>

    <section class="panel">
        <header class="panel-head-row">
            <div><h2>{{ $period }} 客户利润排行</h2></div>
        </header>
        <div class="table-wrap"><table>
            <thead><tr><th>排名</th><th>客户单位</th><th>已配送单数</th><th>已定价实送额</th><th>配比销售额</th><th>其中税额</th><th>出库成本</th><th>销售毛利</th><th>毛利率</th><th>缺成本/售价行</th></tr></thead>
            <tbody>
            @forelse($customers as $c)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td><strong>{{ $c['unit_name'] }}</strong></td>
                    <td>{{ $c['order_count'] }}</td>
                    <td>{{ Billing::show($c['billed_cents']) }}</td>
                    <td>{{ Billing::show($c['revenue_cents']) }}</td>
                    <td>{{ Billing::show($c['tax_cents']) }}</td>
                    <td>{{ Billing::show($c['cost_cents']) }}</td>
                    <td @class(['biz-alert' => $c['profit_cents'] < 0])><strong>{{ Billing::show($c['profit_cents']) }}</strong></td>
                    <td>{{ BusinessAnalytics::formatMargin($c['margin_bp']) }}</td>
                    <td class="muted">{{ $c['missing_lines'] ?: '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="10">本月暂无客户销售数据。</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    <section class="panel">
        <header class="panel-head-row">
            <div><h2>{{ $period }} 商品利润与损耗排行</h2></div>
        </header>
        <div class="table-wrap"><table>
            <thead><tr><th>排名</th><th>商品</th><th>规格</th><th>实送销量</th><th>配比销售额</th><th>其中税额</th><th>出库成本</th><th>销售毛利</th><th>净损耗量</th><th>净损耗额</th><th>扣损净毛利</th><th>净毛利率</th></tr></thead>
            <tbody>
            @forelse($products as $p)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td><strong>{{ $p['name'] }}</strong></td>
                    <td>{{ $p['spec'] }}</td>
                    <td>{{ Quantity::show($p['sold_qty']) }} {{ $p['measure'] }}</td>
                    <td>{{ Billing::show($p['revenue_cents']) }}</td>
                    <td>{{ Billing::show($p['tax_cents']) }}</td>
                    <td>{{ Billing::show($p['cost_cents']) }}</td>
                    <td>{{ Billing::show($p['gross_profit_cents']) }}</td>
                    <td class="muted">{{ $p['shrinkage_qty'] ? Quantity::show($p['shrinkage_qty']).' '.$p['measure'] : '—' }}</td>
                    <td class="muted">{{ $p['shrinkage_cents'] ? Billing::show($p['shrinkage_cents']) : '—' }}</td>
                    <td @class(['biz-alert' => $p['net_profit_cents'] < 0])><strong>{{ Billing::show($p['net_profit_cents']) }}</strong></td>
                    <td>{{ BusinessAnalytics::formatMargin($p['margin_bp']) }}</td>
                </tr>
            @empty
                <tr><td colspan="12">本月暂无商品销售或损耗数据。</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    <section class="panel">
        <header class="panel-head-row">
            <div><h2>经营风控雷达（沉睡客户 / 滞销库存 / 进价暴涨）</h2><p class="panel-sub">自动识别超 14 天未下单客户、近 30 天零出库正库存商品及进价涨幅超 20% 的商品。</p></div>
        </header>
        <div class="table-wrap"><table>
            <thead><tr><th>预警类型</th><th>对象 / 商品</th><th>关键指标</th><th>建议动作</th></tr></thead>
            <tbody>
            @foreach($sleepingCustomers ?? [] as $sc)
                <tr>
                    <td><span class="tag submitted">沉睡客户</span></td>
                    <td><strong>{{ $sc->name }}</strong><br><small class="muted">{{ $sc->contact }} {{ $sc->phone }}</small></td>
                    <td>{{ $sc->last_date ? "上次下单 {$sc->last_date}（已 {$sc->idle_days} 天）" : '暂无历史下单' }}</td>
                    <td class="muted">电话/微信回访激活</td>
                </tr>
            @endforeach
            @foreach($slowStock ?? [] as $ss)
                <tr>
                    <td><span class="tag neutral">滞销库存</span></td>
                    <td><strong>{{ $ss->name }}</strong> <small class="muted">{{ $ss->spec }}</small></td>
                    <td>结存 {{ Quantity::show($ss->balance) }} {{ $ss->measure }} · 货值 {{ Billing::show($ss->balance_cents) }}</td>
                    <td class="muted">促销清仓或控采</td>
                </tr>
            @endforeach
            @foreach($priceSpikes ?? [] as $ps)
                <tr>
                    <td><span class="tag cancelled">进价暴涨</span></td>
                    <td><strong>{{ $ps['name'] }}</strong> <small class="muted">{{ $ps['date'] }}</small></td>
                    <td class="biz-alert">{{ Billing::show($ps['latest_cents']) }}/{{ $ps['measure'] }}（较均价 {{ Billing::show($ps['avg_cents']) }} +{{ $ps['pct'] }}%）</td>
                    <td class="muted">核查供应商报价或调售价</td>
                </tr>
            @endforeach
            @if(empty($sleepingCustomers?->count()) && empty($slowStock?->count()) && empty($priceSpikes))
                <tr><td colspan="4" class="empty">当前未检测到沉睡客户、滞销库存或进价暴涨异常。</td></tr>
            @endif
            </tbody>
        </table></div>
    </section>
</div>
