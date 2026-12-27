@php
$user = auth()->user();
$role = $user?->role;
$admin = in_array($role, ['admin','driver','finance'], true);
$canFulfill = $user?->canFulfill();
$canSeePrices = $user?->canSeePrices();
$canReadInvoices = $user?->canReadInvoices();
$roleLabel = \App\Models\User::STAFF_ROLES[$role] ?? ($admin?'管理员端':'单位采购端');
$status=['submitted'=>'已下单','delivered'=>'已完成','cancelled'=>'已撤单','dispatching'=>'配送中'];
$titles=['warehouses'=>'仓库调拨','processing'=>'加工拆零','returns'=>'售后退货','certificates'=>'供应商资质','api-tokens'=>'开放API','containers'=>'周转筐借还','updates'=>'版本更新','inventory'=>'进销存','management'=>'经营驾驶舱','finance'=>'应付及费用','admin-order'=>'代客下单','dashboard'=>'工作台','login'=>'账号登录','catalog'=>'商品采购','plans'=>'采购计划','deliveries'=>'配送管理','upstream'=>'供应商管理','statistics'=>'采购统计','orders'=>'订单管理','detail'=>'订货详情','summary'=>'采购汇总','manage'=>'基础设置','accounts'=>'对账结算','supplier'=>'合同与追溯','statement'=>'月度对账单','invoices'=>$admin?'发票管理':'我的发票'];
$navIcons=[
'仓库调拨'=>'<path d="M3 7l9-4 9 4v10l-9 4-9-4V7z"/><path d="M3 7l9 4 9-4M12 11v10"/>',
'加工拆零'=>'<path d="M14 7l3-3 3 3-3 3-3-3zM4 20l9-9M8 4l3 3M4 8l3 3M16 14l4 4M14 18l4-4"/>',
'版本更新'=>'<path d="M20 10a8 8 0 1 0 0 5M20 4v6h-6M12 16V8m-3 3 3-3 3 3"/>',
'经营驾驶舱'=>'<path d="M4 18V8"/><path d="M9 18V5"/><path d="M14 18v-7"/><path d="M19 18v-4"/><path d="M2 18h20"/>',
'应付及费用'=>'<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18"/><path d="M7 15h4"/>',
'进销存'=>'<path d="M3 9l9-6 9 6v12H3zM7 21V11h10v10M7 15h10"/>',
'周转筐借还'=>'<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M3 12h18M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
'工作台'=>'<path d="M3 11.5 12 4l9 7.5"/><path d="M5.5 10.5V20h13v-9.5"/><path d="M10 20v-5h4v5"/>',
'采购汇总'=>'<path d="M4.5 19.5V10"/><path d="M10 19.5V5"/><path d="M15.5 19.5v-6"/><path d="M2.5 19.5h19"/>',
'配送管理'=>'<path d="M2.5 6.5h11v9h-11z"/><path d="M13.5 10h3.8l3.2 3.2v2.3h-7"/><circle cx="6.8" cy="17.8" r="1.9"/><circle cx="17.2" cy="17.8" r="1.9"/>',
'发票管理'=>'<path d="M6 2.8h8.5L19 7.3V21H6z"/><path d="M14.5 2.8v4.5H19"/><path d="M9 12h6.5M9 15.8h6.5"/>',
'对账结算'=>'<rect x="4.5" y="2.8" width="15" height="18.4" rx="2"/><path d="M8.2 8h7.6M8.2 12h7.6M8.2 16h4.6"/>',
'供应商管理'=>'<path d="M3 21h18"/><path d="M5 21V8.5L12 4l7 4.5V21"/><path d="M9.5 21v-4.5h5V21"/>',
'采购统计'=>'<circle cx="12" cy="12" r="8.5"/><path d="M12 3.5V12h8.5"/>',
'合同与追溯'=>'<path d="M12 2.8 19 5.8v6c0 4.4-2.9 7.3-7 9.2-4.1-1.9-7-4.8-7-9.2v-6z"/><path d="M9 12l2.2 2.2L15.4 10"/>',
'基础设置'=>'<circle cx="12" cy="12" r="3.2"/><path d="M12 2.5v2.8M12 18.7v2.8M2.5 12h2.8M18.7 12h2.8M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/>',
'商品采购'=>'<circle cx="9.2" cy="20" r="1.7"/><circle cx="17" cy="20" r="1.7"/><path d="M2.8 4h2.6l2.3 11h10.5l2.3-8H6.9"/>',
'采购计划'=>'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10.2h18"/>',
'订单管理'=>'<path d="M8.5 6h12M8.5 12h12M8.5 18h12"/><path d="M3.6 6h.01M3.6 12h.01M3.6 18h.01"/>',
'配送跟踪'=>'<path d="M2.5 6.5h11v9h-11z"/><path d="M13.5 10h3.8l3.2 3.2v2.3h-7"/><circle cx="6.8" cy="17.8" r="1.9"/><circle cx="17.2" cy="17.8" r="1.9"/><path d="M9 11h6"/>',
'我的发票'=>'<path d="M6 2.8h8.5L19 7.3V21H6z"/><path d="M14.5 2.8v4.5H19"/><path d="M9 12h6.5M9 15.8h6.5"/>',
];
$navIcon=function($label)use($navIcons){
    $paths=$navIcons[$label]??'<circle cx="12" cy="12" r="8"/>';
    return '<svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths.'</svg>';
};
$chevron='<svg class="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>';
$navGroups=$admin
    ? [
        ['label'=>'概览','items'=>[['/admin/dashboard','工作台'],['/admin/management','经营驾驶舱']]],
        ['label'=>'采购与履约','items'=>[['/admin/summary','采购汇总'],['/admin/inventory','进销存'],['/admin/warehouses','仓库调拨'],['/admin/processing','加工拆零'],['/admin/deliveries','配送管理'],['/admin/containers','周转筐借还'],['/admin/returns','售后退货'],['/admin/supplier','合同与追溯']]],
        ['label'=>'结算中心','items'=>[['/invoices','发票管理'],['/admin/accounts','对账结算'],['/admin/finance','应付及费用']]],
        ['label'=>'资源管理','items'=>[['/admin/upstream-suppliers','供应商管理'],['/admin/certificates','供应商资质'],['/admin/api-tokens','开放API'],['/admin/manage','基础设置'],['/admin/updates','版本更新']]],
        ['label'=>'数据分析','items'=>[['/admin/statistics','采购统计']]],
    ]
    : [
        ['label'=>'商品采购','items'=>[
            ['/catalog','商品采购',['sub'=>['all'=>'全部商品','frequent'=>'常购清单','favorites'=>'我的收藏']]],
            ['/plans','采购计划'],
        ]],
        ['label'=>'订单履约','items'=>[
            ['/orders','订单管理'],
            ['/orders','配送跟踪',['status'=>'dispatching']],
        ]],

    ];
if ($role === 'driver') $navGroups = [['label'=>'采购与履约','items'=>[['/admin/deliveries','配送管理'],['/admin/containers','周转筐借还']]]];
if ($role === 'finance') $navGroups = [['label'=>'采购与履约','items'=>[['/admin/inventory','进销存'],['/admin/warehouses','仓库调拨'],['/admin/processing','加工拆零'],['/admin/containers','周转筐借还'],['/admin/returns','售后退货']]],['label'=>'结算中心','items'=>[['/admin/accounts','对账结算'],['/admin/finance','应付及费用'],['/invoices','发票管理']]]];
if ($role === 'unit_finance') $navGroups = [['label'=>'单位财务','items'=>[['/invoices','我的发票']]]];
$isActive=function(string $path,array $options)use($page,$admin){
    if (isset($options['status'])) {
        return request()->is(ltrim($path,'/')) && request('status')===$options['status'];
    }
    if (!request()->is(ltrim($path,'/'), ltrim($path,'/').'/*')) return false;
    if ($path==='/admin/accounts' && $page==='statement') return true;
    if ($admin && $path==='/admin/deliveries' && in_array($page,['detail','admin-order'],true)) return true;
    if ($path==='/orders' && request('status')) return false;
    return true;
};
$brandName = $workspace['brand']['name'] ?? config('app.name');
$brandLogo = $workspace['brand']['logo'] ?? null;
$brandTheme = $workspace['brand']['theme'] ?? 'emerald';
$brandSwatch = \App\Services\SystemSettings::THEMES[$brandTheme]['swatch'] ?? '#0b7a3c';
$buildInfo = $page !== 'login' ? \App\Http\Controllers\UpdateController::currentBuildInfo() : ['version' => '', 'build' => ''];
@endphp
<!doctype html>
<html lang="zh-CN" data-theme="{{ $brandTheme }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="csrf-token" content="{{ csrf_token() }}"><title>{{ $titles[$page] }} · {{ $brandName }}</title><link rel="icon" href="{{ $brandLogo ?: '/assets/favicon.svg' }}"@if(!$brandLogo) type="image/svg+xml"@endif><link rel="manifest" href="/manifest.webmanifest"><meta name="theme-color" content="{{ $brandSwatch }}"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-status-bar-style" content="default"><meta name="apple-mobile-web-app-title" content="{{ $brandName }}"><link rel="apple-touch-icon" href="{{ $brandLogo ?: '/assets/favicon.svg' }}"><link rel="stylesheet" href="/assets/app.css?v=38"><script src="/assets/app.js?v=27" defer></script><script>(function(){try{if(localStorage.getItem('erp_color_scheme')==='dark')document.documentElement.dataset.colorScheme='dark';}catch(e){}})();</script></head>
<body class="{{ $page==='login'?'login-page':($admin?'admin-page':'buyer-page') }}{{ $page==='catalog'?' catalog-page':'' }}"@if($page!=='login') data-app-version="{{ $buildInfo['version'] }}" data-app-build="{{ $buildInfo['build'] }}"@endif>
@if($page==='login')
@include('portal-pages.login')
@else
<aside class="workspace-sidebar" aria-label="系统导航">
<a class="brand" href="/">
<span @class(['brand-logo', 'has-image' => (bool) $brandLogo])>@if($brandLogo)<img src="{{ $brandLogo }}" alt="{{ $brandName }}">@else<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 19.5C5 9.8 12 4.2 20.5 4.2c0 8.3-5.3 15.3-15.5 15.3z"/><path d="M5 19.5c3-6.3 7.2-10.4 12.5-12.5"/></svg>@endif</span>
<span class="brand-text"><strong>{{ $brandName }}</strong><small>{{ $roleLabel }}</small></span>
</a>
<nav class="nav-groups" aria-label="主导航">
@foreach($navGroups as $group)
@php
    $groupActive=false;
    foreach ($group['items'] as $item) {
        if ($isActive($item[0], $item[2] ?? [])) { $groupActive=true; break; }
    }
@endphp
<section class="nav-group" data-nav-group data-open="true">
<button type="button" class="nav-group-title" aria-expanded="true" data-nav-toggle>{{ $group['label'] }}{!! $chevron !!}</button>
<div class="nav-group-items">
@foreach($group['items'] as $item)
@php
    $path=$item[0]; $label=$item[1]; $options=$item[2] ?? [];
    $active=$isActive($path,$options);
    $href=$path.(isset($options['status'])?'?status='.$options['status']:'');
@endphp
<a href="{{ $href }}" @class(['selected'=>$active]) @if($active) aria-current="page" @endif>{!! $navIcon($label) !!}<span>{{ $label }}</span></a>
@if(!empty($options['sub']))
<div class="nav-subnav">
    @foreach($options['sub'] as $key=>$title)
        <a href="{{ $key==='all'?'/catalog':'/catalog?view='.$key }}" data-collection="{{ $key }}"
            @if($page==='catalog' && ($collection??'all')===$key) aria-current="page" @endif>{{ $title }}</a>
    @endforeach
</div>
@endif
@endforeach
</div>
</section>
@endforeach
</nav>
<footer class="sidebar-foot">
@if($workspace['cutoffEnabled'])
<p class="foot-title">每日截单 {{ $workspace['cutoff'] }}</p>
<p>交付日前一天 {{ $workspace['cutoff'] }} 截止下单</p>
@else
<p class="foot-title">随时在线订货</p>
<p>支持当日及预约交付 · 对公月结</p>
@endif
</footer>
</aside>
<header class="workspace-header">
<div class="workspace-title">
<span class="title-main">{{ $brandName }}</span>
<svg class="title-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
<span class="title-sub">{{ trim(($workspace['unit'] ?? '').' '.$roleLabel) }}</span>
</div>
@if($role==='admin')
<form class="workspace-search" action="/admin/dashboard#recent" role="search"><span class="search-glyph" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4"/></svg></span><input type="search" name="q" placeholder="搜索订单号、客户单位" aria-label="搜索订单号或客户单位" value="{{ $page==='dashboard' ? request('q') : '' }}"><button class="primary">搜索</button></form>
@elseif($page==='catalog')
<form class="workspace-search" role="search" data-catalog-search>
    <span class="search-glyph" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4"/></svg></span>
    <input type="search" placeholder="搜索名称、分类、SKU 或扫条形码" aria-label="搜索商品名称、分类、编码或条码" data-search>
    <button class="primary">搜索</button>
</form>
@endif
<div class="header-tools">
<button type="button" class="icon-button dark-mode-toggle" data-dark-toggle aria-label="切换深浅色模式" title="切换深浅色模式">
<svg class="icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
<svg class="icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4.5"/><path d="M12 2.5v2.2M12 19.3v2.2M4.9 4.9l1.6 1.6M17.5 17.5l1.6 1.6M2.5 12h2.2M19.3 12h2.2M4.9 19.1l1.6-1.6M17.5 6.5l1.6-1.6"/></svg>
</button>
<details class="tool-pop" data-tool="notice">
<summary class="icon-button" aria-label="通知"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8.5a6 6 0 1 0-12 0c0 5-2 6.5-2 6.5h16s-2-1.5-2-6.5"/><path d="M13.7 19a2 2 0 0 1-3.4 0"/></svg>@if($workspace['pending'])<span class="dot" aria-hidden="true"></span>@endif</summary>
<div class="pop-body">
<h2>通知</h2>
@if($workspace['pending'])
<a class="pop-item" href="{{ $admin?'/admin/deliveries':'/orders' }}"><strong>{{ $workspace['pending'] }}</strong><span>{{ $workspace['pendingLabel'] }}</span></a>
@else
<p class="pop-empty">暂无待办。</p>
@endif
<p class="pop-note">{{ $workspace['cutoffEnabled'] ? '每日 '.$workspace['cutoff'].' 截单，交付日前一天截止下单。' : '全天开放订货，提交后由供货方安排发货或配送。' }}</p>
</div>
</details>
<details class="tool-pop" data-tool="help">
<summary class="icon-button" aria-label="帮助"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M9.6 9.6a2.5 2.5 0 1 1 3.3 2.4c-.6.2-.9.8-.9 1.4v.4"/><path d="M12 17h.01"/></svg></summary>
<div class="pop-body">
<h2>操作指引</h2>
<p class="pop-note">{{ match ($role) { 'driver'=>'从配送管理打开分配给你的订单，登记批次和实送数量。', 'finance','unit_finance'=>'从侧栏进入已授权的财务模块查看记录。', default=>'在商品目录填写订购数量，选定送货日期与收货点后提交采购清单。' } }}</p>
<p class="pop-note">实送数量以送货单登记为准。@if($canReadInvoices)发票在「{{ $admin?'发票管理':'我的发票' }}」下载。@endif</p>
</div>
</details>
<details class="tool-pop user-menu" data-tool="user" @if($errors->hasAny(['current_password','password'])) open @endif>
<summary class="user-trigger">
<span class="user-avatar"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4.5 20.5c1.4-3.6 4.2-5.5 7.5-5.5s6.1 1.9 7.5 5.5"/></svg></span>
<span class="user-name">{{ auth()->user()->name }}</span>
<svg class="title-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
</summary>
<div class="pop-body">
<h2>{{ auth()->user()->name }}</h2>
<p class="pop-note">{{ trim(($workspace['unit'] ?? '').' '.$roleLabel) }}</p>
<details class="pop-password" @if($errors->hasAny(['current_password','password'])) open @endif>
    <summary>修改登录密码</summary>
    <form method="post" action="/password">@csrf
        <label>当前密码<input type="password" name="current_password" autocomplete="current-password" required></label>
        <label>新密码<input type="password" name="password" autocomplete="new-password" placeholder="10 至 72 字节" required></label>
        <label>确认新密码<input type="password" name="password_confirmation" autocomplete="new-password" required></label>
        <button class="primary">保存新密码</button>
    </form>
</details>
<form method="post" action="/logout" class="pop-action">@csrf <button class="button wide">退出登录</button></form>
</div>
</details>
</div>
</header>
<main @class(['shell','admin-module'=>$admin && $page!=='dashboard'])>
<div class="toast-stack no-print" data-toast-stack aria-live="polite">
@if(session('message'))
<div class="toast toast-success" role="status" data-toast data-autohide="4500">
    <span class="toast-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.4 2.4 4.8-5.2"/></svg></span>
    <div class="toast-body">{{ session('message') }}</div>
    <button type="button" class="toast-close" data-toast-close aria-label="关闭提示">×</button>
</div>
@endif
@if($errors->any())
<div class="toast toast-error" role="alert" data-toast>
    <span class="toast-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 8v4.5M12 16h.01"/></svg></span>
    <div class="toast-body">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
    <button type="button" class="toast-close" data-toast-close aria-label="关闭提示">×</button>
</div>
@endif
</div>

@if($page==='catalog')
@include('portal-pages.catalog')
@elseif(in_array($page,['orders','summary','deliveries'],true))
@include('portal-pages.order-list')
@elseif($page==='detail')
@include('portal-pages.order-detail')
@elseif($page==='supplier')
@include('supplier')
@elseif($page==='statement')
@include('statement')
@elseif($page==='inventory')
@include('inventory')
@elseif($page==='warehouses')
@include('warehouses')
@elseif($page==='processing')
@include('processing')
@elseif($page==='containers')
@include('containers')
@elseif($page==='returns')
@include('returns')
@elseif($page==='certificates')
@include('certificates')
@elseif($page==='api-tokens')
@include('api-tokens')
@elseif($page==='management')
@include('portal-pages.management')
@elseif($page==='finance')
@include('finance')
@elseif($page==='admin-order')
@include('portal-pages.admin-order')
@elseif($page==='accounts')
@include('accounts')

@elseif($page==='invoices')
@include('portal-pages.invoices')
@elseif($page==='plans')
@include('portal-pages.plans')
@elseif($page==='upstream')
@include('portal-pages.upstream')
@elseif($page==='dashboard')
@include('portal-pages.dashboard')
@elseif($page==='statistics')
@include('portal-pages.statistics')
@elseif($page==='updates')
@include('updates')
@elseif($page==='manage')
@include('portal-pages.manage')
@endif
</main>
@php
    $mobileTabs = match ($role) {
        'admin' => [
            ['/admin/dashboard', '工作台', 'dashboard'],
            ['/admin/orders/new', '订货', 'admin-order'],
            ['/admin/deliveries', '配送', 'deliveries'],
            ['/admin/accounts', '对账', 'accounts'],
        ],
        'buyer' => [
            ['/catalog', '订货', 'catalog'],
            ['/plans', '计划', 'plans'],
            ['/orders', '订单', 'orders'],
        ],
        'driver' => [
            ['/admin/deliveries', '配送', 'deliveries'],
            ['/admin/containers', '周转筐', 'containers'],
        ],
        'finance' => [
            ['/admin/inventory', '库存', 'inventory'],
            ['/admin/accounts', '对账', 'accounts'],
            ['/admin/finance', '应付', 'finance'],
            ['/invoices', '发票', 'invoices'],
        ],
        default => [],
    };
    $mobileTabIcons = [
        '工作台' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h14V9.5"/>',
        '订货' => '<circle cx="9" cy="20" r="1.5"/><circle cx="17" cy="20" r="1.5"/><path d="M3 4h2.5l2.2 11h10.5l2-8H6.5"/>',
        '配送' => '<path d="M2 7h11v9H2z"/><path d="M13 10h4l3 3v3h-7"/><circle cx="6.5" cy="18" r="1.8"/><circle cx="16.5" cy="18" r="1.8"/>',
        '对账' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/>',
        '计划' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/>',
        '订单' => '<path d="M8 6h13M8 12h13M8 18h13"/><path d="M3 6h.01M3 12h.01M3 18h.01"/>',
        '周转筐' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M3 12h18M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
        '库存' => '<path d="M3 9l9-6 9 6v12H3zM7 21V11h10v10"/>',
        '应付' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18"/>',
        '发票' => '<path d="M6 2.8h8.5L19 7.3V21H6z"/><path d="M14.5 2.8v4.5H19"/>',
    ];
@endphp
@if(count($mobileTabs) > 1)
<nav class="mobile-app-tabs no-print" aria-label="移动端主导航">
    @foreach($mobileTabs as [$tabHref, $tabLabel, $tabPage])
        @php
            $tabActive = $page === $tabPage
                || ($tabPage === 'accounts' && $page === 'statement')
                || ($tabPage === 'deliveries' && $page === 'detail' && $role !== 'buyer')
                || ($tabPage === 'orders' && $page === 'detail' && $role === 'buyer');
        @endphp
        <a href="{{ $tabHref }}" @class(['is-active' => $tabActive]) @if($tabActive) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $mobileTabIcons[$tabLabel] ?? '' !!}</svg>
            <span>{{ $tabLabel }}</span>
        </a>
    @endforeach
</nav>
@endif
<div class="ui-confirm" data-ui-confirm hidden role="alertdialog" aria-modal="true" aria-labelledby="ui-confirm-title">
    <div class="ui-confirm-card">
        <h3 id="ui-confirm-title">确认操作</h3>
        <p data-ui-confirm-msg></p>
        <div class="ui-confirm-actions">
            <button type="button" class="button" data-ui-confirm-cancel>取消</button>
            <button type="button" class="primary" data-ui-confirm-ok>确认继续</button>
        </div>
    </div>
</div>
@endif
</body></html>
