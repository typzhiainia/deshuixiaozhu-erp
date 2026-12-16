@php use App\Services\Billing; @endphp
<div class="page-head">
    <div>
        <h1>采购统计</h1>
        <p>按月份和订货单位查看实送金额、订单数与商品品种。</p>
    </div>
</div>

<div data-pjax-zone="statistics">
    <form class="filter toolbar-inline" method="get" action="/admin/statistics" data-pjax-form>
        <label>统计月份<input name="period" type="month" value="{{ $period }}" required></label>
        <label>订货单位<select name="unit_id">
            <option value="">全部单位</option>
            @foreach($units as $unit)<option value="{{ $unit->id }}" @selected($unitId==$unit->id)>{{ $unit->name }}</option>@endforeach
        </select></label>
        <button class="primary">查询</button>
        @if($unitId)<a href="/admin/statistics?period={{ $period }}" data-pjax>重置</a>@endif
    </form>

    @php
    $statIcon=function($paths){return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths.'</svg>';};
    @endphp
    <dl class="statistics-totals" aria-label="本期采购汇总">
        <div><span class="stat-icon" style="background:#e4f6ec;color:#0c8a44">{!! $statIcon('<circle cx="12" cy="12" r="8.5"/><path d="M8.5 8.5 12 12.5l3.5-4M12 12.5V17M9 14.5h6"/>') !!}</span><span><dt>实送金额</dt><dd>{{ Billing::show($months[$period]) }}</dd>
            @if(!empty($unknownByMonth[$period]))<small>{{ count($unknownByMonth[$period]) }} 笔含待定价商品，金额为已计价部分</small>@endif
        </span></div>
        <div><span class="stat-icon" style="background:#fff3dd;color:#e8960a">{!! $statIcon('<path d="M2.5 6.5h11v9h-11z"/><path d="M13.5 10h3.8l3.2 3.2v2.3h-7"/><circle cx="6.8" cy="17.8" r="1.9"/><circle cx="17.2" cy="17.8" r="1.9"/>') !!}</span><span><dt>已配送订单</dt><dd>{{ $orderCount }} <small>笔</small></dd></span></div>
        <div><span class="stat-icon" style="background:#e8f0fc;color:#2b6cb0">{!! $statIcon('<path d="M4.5 8.5 12 3l7.5 5.5V20a1 1 0 0 1-1 1h-13a1 1 0 0 1-1-1z"/><path d="M9 12h6"/>') !!}</span><span><dt>实送商品品种</dt><dd>{{ $productCount }} <small>种</small></dd></span></div>
    </dl>

    <section class="panel">
        <header class="panel-head-row">
            <div><h2>近六个月实送金额</h2></div>
        </header>
        <div class="statistics-chart">
            @foreach($months as $label=>$value)
                <div class="statistics-bar">
                    <span>{{ $label }}</span>
                    <meter aria-label="{{ $label }}实送金额" min="0" max="{{ $scale }}" value="{{ $value }}"></meter>
                    <strong>{{ Billing::show($value) }}</strong>
                    @if(!empty($unknownByMonth[$label]))<small>部分待定价</small>@endif
                </div>
            @endforeach
        </div>
    </section>

    <section class="panel">
        <header class="panel-head-row">
            <div><h2>按单位统计</h2></div>
        </header>
        <div class="table-wrap"><table>
            <thead><tr><th>订货单位</th><th>已配送订单</th><th>实送金额</th><th>待定价订单</th></tr></thead>
            <tbody>
            @forelse($byUnit as $unit)
                <tr><td><strong>{{ $unit['name'] }}</strong></td><td>{{ count($unit['orders']) }}</td><td><strong>{{ Billing::show($unit['amount']) }}</strong></td><td class="muted">{{ count($unit['unpriced']) ?: '—' }}</td></tr>
            @empty<tr><td colspan="4">本月暂无已配送订单。</td></tr>@endforelse
            </tbody>
        </table></div>
    </section>
</div>
