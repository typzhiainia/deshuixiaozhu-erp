@php
use App\Services\Billing;
use App\Services\Quantity;
$labels=['submitted'=>'待配送','dispatching'=>'配送中','delivered'=>'已配送','cancelled'=>'已撤销'];
$colors=['submitted'=>'#378add','dispatching'=>'#efa928','delivered'=>'#18a654','cancelled'=>'#a6afb5'];
$total=array_sum($progress);
$today = $trend ? array_key_last($trend) : now()->toDateString();
$latestTrend = $trend ? end($trend) : [0, 0];
$todayDeliveries = '/admin/deliveries?day='.$today;
$kpiLinks = [$todayDeliveries, '/admin/summary?day='.$today, $todayDeliveries.'&status=dispatching', $todayDeliveries.'&status=delivered'];
$coreLinks = ['/admin/manage#units', '/admin/upstream-suppliers', '/admin/manage?stock=available#products', '/admin/manage#categories'];
$stops=[];
$position=0;
foreach ($progress as $key=>$count) {
    if (!$count) continue;
    $next=$position+100*$count/$total;
    $stops[]=$colors[$key].' '.$position.'% '.$next.'%';
    $position=$next;
}
$trendValues=array_values($trend);
$peak=$trendValues ? max(1,...array_map('max',$trendValues)) : 1;
$yesterdayAmount=($trendValues[count($trendValues)-2]??[0])[0];
$pct=function($now,$before){return $before>0?(int)round(($now-$before)/$before*100):null;};
$kpiIcons=[
'cart'=>'<circle cx="9.2" cy="20" r="1.7"/><circle cx="17" cy="20" r="1.7"/><path d="M2.8 4h2.6l2.3 11h10.5l2.3-8H6.9"/>',
'yuan'=>'<circle cx="12" cy="12" r="8.5"/><path d="M8.5 8.5 12 12.5l3.5-4M12 12.5V17M9 14.5h6"/>',
'truck'=>'<path d="M2.5 6.5h11v9h-11z"/><path d="M13.5 10h3.8l3.2 3.2v2.3h-7"/><circle cx="6.8" cy="17.8" r="1.9"/><circle cx="17.2" cy="17.8" r="1.9"/>',
'check'=>'<circle cx="12" cy="12" r="8.5"/><path d="m8 12.3 2.7 2.7L16.2 9.4"/>',
];
$kpis=[
['label'=>'今日订单数','value'=>$total.' 单','delta'=>$pct($total,array_sum($prev)),'icon'=>'cart','tone'=>'tone-green'],
['label'=>'今日采购金额','value'=>Billing::show($latestTrend[0]),'delta'=>$pct($latestTrend[0],$yesterdayAmount),'icon'=>'yuan','tone'=>'tone-orange'],
['label'=>'今日配送中','value'=>$progress['dispatching'].' 单','delta'=>$pct($progress['dispatching'],$prev['dispatching']),'icon'=>'truck','tone'=>'tone-amber'],
['label'=>'今日已签收','value'=>$progress['delivered'].' 单','delta'=>$pct($progress['delivered'],$prev['delivered']),'icon'=>'check','tone'=>'tone-green'],
];
$taskIcons=[
'<path d="M6 2.8h8.5L19 7.3V21H6z"/><path d="M14.5 2.8v4.5H19"/><path d="m9 14.5 2.2 2.2 4.3-4.2"/>',
'<path d="M2.5 6.5h11v9h-11z"/><path d="M13.5 10h3.8l3.2 3.2v2.3h-7"/><circle cx="6.8" cy="17.8" r="1.9"/><circle cx="17.2" cy="17.8" r="1.9"/>',
'<rect x="4.5" y="2.8" width="15" height="18.4" rx="2"/><path d="M8.2 8h7.6M8.2 12h7.6M8.2 16h4.6"/>',
'<path d="M3 9l9-6 9 6v12H3z"/><path d="M12 10v4.5"/><circle cx="12" cy="17.5" r="0.8"/>',
'<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5v5l3.2 2"/>',
];
$taskLinks=[
'/admin/deliveries?status=submitted',
'/admin/deliveries?status=dispatching',
'/admin/deliveries?status=delivered&settlement=pending',
'/admin/inventory?low_stock=1',
'/admin/supplier?tab=batches&expiry=expiring',
];
$coreIcons=[
'<path d="M3 21h18"/><path d="M5 21V8.5L12 4l7 4.5V21"/><path d="M9.5 21v-4.5h5V21"/>',
'<path d="M2.5 6.5h11v9h-11z"/><path d="M13.5 10h3.8l3.2 3.2v2.3h-7"/><circle cx="6.8" cy="17.8" r="1.9"/><circle cx="17.2" cy="17.8" r="1.9"/>',
'<path d="M4.5 8.5 12 3l7.5 5.5V20a1 1 0 0 1-1 1h-13a1 1 0 0 1-1-1z"/><path d="M9 12h6"/>',
'<rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/>',
];
$iconSvg=function($paths){return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths.'</svg>';};
$dashSettings = \App\Services\SystemSettings::all();
$presetKey = $dashSettings['industry_preset'] ?? 'general';
$isFoodPreset = $presetKey === 'food';
$presetLabel = \App\Services\SystemSettings::PRESETS[$presetKey]['label'] ?? '通用商贸批发';
$welcomeTitle = $dashSettings['welcome_title'] ?: '您好，管理员';
$welcomeSubtitle = $dashSettings['welcome_subtitle'] !== ''
    ? $dashSettings['welcome_subtitle']
    : '欢迎使用'.$dashSettings['company_name'].' · '.$presetLabel.'（'.$dashSettings['catalog_subtitle'].'）';
@endphp
<div class="dashboard">
<div class="db-lead"><header @class(['db-banner', 'banner-plain' => !$isFoodPreset])><h1>{{ $welcomeTitle }}</h1><p>{{ $welcomeSubtitle }}</p></header>
<div class="db-kpis">
@foreach($kpis as $kpi)
<a class="db-kpi" href="{{ $kpiLinks[$loop->index] }}">
<span class="db-kpi-icon {{ $kpi['tone'] }}">{!! $iconSvg($kpiIcons[$kpi['icon']] ?? $kpiIcons['cart']) !!}</span>
<span class="db-kpi-body"><span class="db-kpi-label">{{ $kpi['label'] }}</span><strong>{{ $kpi['value'] }}</strong>
@if($kpi['delta']!==null)<small class="db-delta {{ $kpi['delta']>=0?'up':'down' }}">{{ $kpi['delta']>=0?'↑':'↓' }} 较昨日 {{ $kpi['delta']>=0?'+':'' }}{{ $kpi['delta'] }}%</small>@else<small class="db-delta flat">昨日暂无数据</small>@endif
</span></a>@endforeach
</div></div>
<section class="db-tasks"><header class="db-tasks-head"><h2>待处理事项</h2>@if(array_sum($tasks))<b class="db-task-badge">{{ array_sum($tasks) }}</b>@endif</header>
@foreach($tasks as $label=>$value)
<a href="{{ $taskLinks[$loop->index] ?? '/admin/dashboard' }}"><span class="db-task-icon">{!! $iconSvg($taskIcons[$loop->index] ?? $taskIcons[0]) !!}</span><span>{{ $label }}</span><b>{{ $value }}</b></a>
@endforeach</section>
<section class="db-trend"><div class="db-head"><h2>订购与实送趋势</h2><nav>@foreach([7,30,90] as $range)@php $rangeQuery = array_filter(['days' => $range, 'q' => $keyword !== '' ? $keyword : null, 'status' => request('status')]); @endphp<a href="/admin/dashboard?{{ http_build_query($rangeQuery) }}" @if($days===$range) aria-current="page" @endif>{{ $range }} 天</a>@endforeach</nav></div>
<p>绿色为原单订购金额，橙色为实送金额（含补送）{{ $missing?'（仅含已定价商品）':'' }}</p>
<div class="trend-bars" role="group" aria-label="按送货日期展示订购与实送金额">
@foreach($trend as $day=>$amounts)
<div data-day="{{ $day }}" data-ordered="{{ Billing::show($amounts[0]) }}" data-delivered="{{ Billing::show($amounts[1]) }}">
@foreach($amounts as $amount)<i style="height:{{ 100*$amount/$peak }}%"></i>@endforeach</div>
@endforeach</div><div class="db-axis"><span>{{ array_key_first($trend) ?: $today }}</span><span>{{ $today }}</span></div>
@if($trend)
<label class="trend-picker">查看日期<input type="range" min="0" max="{{ count($trend)-1 }}" value="{{ count($trend)-1 }}" aria-valuetext="{{ $today }}" data-trend-picker></label>
<p data-trend-readout>{{ $today }} · 订购 {{ Billing::show($latestTrend[0]) }} · 实送 {{ Billing::show($latestTrend[1]) }}</p>
<a data-trend-detail href="/admin/summary?day={{ $today }}">查看当日采购明细</a>
@endif</section>
<section><h2>今日配送状态</h2><div class="db-ring-layout"><div @class(['db-ring', 'db-ring-empty' => !$stops]) @if($stops) style="background:conic-gradient({{ implode(',',$stops) }})" @endif><strong>{{ $total }} 单</strong></div>
<div>@foreach($labels as $key=>$label)<p><a href="{{ $todayDeliveries.'&status='.$key }}"><i style="background:{{ $colors[$key] }}"></i>{{ $label }}　{{ $progress[$key] }}</a></p>@endforeach</div></div></section>
<section><h2>核心数据</h2><div class="db-core">@foreach($core as $label=>$value)<a href="{{ $coreLinks[$loop->index] }}"><span class="db-core-icon">{!! $iconSvg($coreIcons[$loop->index]) !!}</span><span>{{ $label }}</span><strong>{{ $value }}</strong></a>@endforeach</div></section>
<section><h2>热销商品排行</h2><p>近 30 天，按订购量</p>
@forelse($ranking as $item)<div class="db-rank"><b @class(['first'=>$loop->iteration<=3])>{{ $loop->iteration }}</b>{{ $item->name }} <span>{{ Quantity::show($item->quantity) }} {{ $item->measure }}</span></div>@empty<p class="empty">暂无订购记录。</p>@endforelse</section>
<section class="db-recent" id="recent"><div class="db-head"><h2>近期订单</h2><a href="/admin/deliveries">全部订单</a></div>
<div data-recent-content>@include('portal-pages.recent-orders')</div>
<p data-recent-message role="status" hidden></p></section></div>
