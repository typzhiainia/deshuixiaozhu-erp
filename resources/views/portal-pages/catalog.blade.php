@php
use App\Services\Billing;
use App\Services\Pricing;
use App\Services\Schedule;
use App\Services\SystemSettings;
$collections = ['all'=>'全部商品','frequent'=>'常购商品','favorites'=>'我的收藏'];
$visibleProducts = $products->filter(fn ($p) => match ($collection) {
    'frequent' => $frequencies->has($p->id),
    'favorites' => $favorites->has($p->id),
    default => true,
});
$actionIcon = function (string $paths) {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths.'</svg>';
};
$shortcutIcon = function (string $paths) {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths.'</svg>';
};
@endphp
@if($repeat)<div class="alert">已带入订单 {{ $repeat->number }} 中仍可订购的商品。</div>@endif
@if($plan)
    <div class="alert">{{ $editingPlan ? '正在编辑计划' : '已套用计划' }}「{{ $plan->name }}」，已带入仍可订购的商品。</div>
@endif
<form action="/orders" method="post" class="catalog" data-catalog data-collection-current="{{ $collection }}" data-show-prices="{{ $showBuyerPrices ? '1' : '0' }}">
@csrf<input type="hidden" name="token" value="{{ old('token', (string) Illuminate\Support\Str::uuid()) }}">
<section class="catalog-main">
<header @class(['catalog-banner', 'banner-plain' => ($settings['industry_preset'] ?? 'general') !== 'food'])>
    <div><h1>{{ $settings['catalog_title'] }}</h1><p>{{ $settings['catalog_subtitle'] }}</p>
        <div class="banner-tags">
            @foreach($settings['catalog_tags'] as $tag)<span>{{ $tag }}</span>@endforeach
        </div>
    </div>
</header>
<div class="catalog-actions">
    <a href="#order-basket"><span class="action-icon">{!! $actionIcon('<circle cx="9.2" cy="20" r="1.7"/><circle cx="17" cy="20" r="1.7"/><path d="M2.8 4h2.6l2.3 11h10.5l2.3-8H6.9"/>') !!}</span><span><strong>一键订货</strong><small>扫码或搜索快速加购</small></span></a>
    <a href="/plans"><span class="action-icon">{!! $actionIcon('<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10.2h18"/>') !!}</span><span><strong>常订计划</strong><small>套用已保存的订货清单</small></span></a>
    <a href="/orders"><span class="action-icon">{!! $actionIcon('<path d="M2.5 6.5h11v9h-11z"/><path d="M13.5 10h3.8l3.2 3.2v2.3h-7"/><circle cx="6.8" cy="17.8" r="1.9"/><circle cx="17.2" cy="17.8" r="1.9"/>') !!}</span><span><strong>订单与物流</strong><small>查看履约进度与运单号</small></span></a>
</div>
@php
$categoryIcons = [
    '' => '<rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/>',
    '大米' => '<path d="M12 21V9"/><path d="M12 13c-3 0-5-2-5-5 3 0 5 2 5 5z"/><path d="M12 13c3 0 5-2 5-5-3 0-5 2-5 5z"/><path d="M12 8.5c-2.2-1-3.5-2.8-3.5-5 2.2 1 3.5 2.8 3.5 5z"/><path d="M12 8.5c2.2-1 3.5-2.8 3.5-5-2.2 1-3.5 2.8-3.5 5z"/>',
    '面粉' => '<path d="M7.5 7.5h9l2 12a1.5 1.5 0 0 1-1.5 1.5H7a1.5 1.5 0 0 1-1.5-1.5z"/><path d="M9 7.5 7.5 4h9L15 7.5"/><path d="M9 13.5h6"/>',
    '食用油' => '<path d="M12 3.5C9 7.5 6.5 11 6.5 14.5a5.5 5.5 0 0 0 11 0C17.5 11 15 7.5 12 3.5z"/><path d="M10 15.5a2.2 2.2 0 0 0 2.2 2"/>',
    '调味品' => '<path d="M9 4h6v3H9z"/><path d="M8 7h8l1 3v9a1.5 1.5 0 0 1-1.5 1.5h-7A1.5 1.5 0 0 1 7 19v-9z"/><path d="M9.5 13h5"/>',
    '干货' => '<path d="M4.5 8.5 12 4l7.5 4.5v7L12 20l-7.5-4.5z"/><path d="M4.5 8.5 12 13l7.5-4.5"/><path d="M12 13v7"/>',
    '杂粮' => '<circle cx="8.5" cy="9" r="2.2"/><circle cx="15.5" cy="9" r="2.2"/><circle cx="12" cy="14.5" r="2.2"/><circle cx="7" cy="16.5" r="1.8"/><circle cx="17" cy="16.5" r="1.8"/>',
    '蔬菜' => '<path d="M5 19.5C5 10.5 11.5 5 19.5 5c0 8-5 14.5-14.5 14.5z"/><path d="M5 19.5c2.8-5.5 6.5-9.2 11.2-11.2"/>',
    '蛋类' => '<path d="M12 3.8c3.6 0 6.2 5.4 6.2 10a6.2 6.2 0 1 1-12.4 0c0-4.6 2.6-10 6.2-10z"/>',
];
$defaultCategoryIcon = '<path d="M4.5 8.5 12 3.5l7.5 5v11a1 1 0 0 1-1 1h-13a1 1 0 0 1-1-1z"/><path d="M9 12.5h6"/>';
@endphp
<div class="catalog-categories" aria-label="商品分类">
    <button type="button" class="category-button" data-category="" aria-pressed="true">
        <span class="category-icon">{!! $actionIcon($categoryIcons['']) !!}</span>
        <span>全部分类</span>
    </button>
    @foreach($products->groupBy('category') as $category=>$group)
        <button type="button" class="category-button" data-category="{{ $category }}" aria-pressed="false">
            <span class="category-icon">{!! $actionIcon($categoryIcons[$category] ?? $defaultCategoryIcon) !!}</span>
            <span>{{ $category }}</span>
        </button>
    @endforeach
</div>
<section class="catalog-products" aria-label="商品">
<div class="section-head">
    <nav class="catalog-tabs" aria-label="商品清单">
        @foreach($collections as $key=>$title)
            <a href="{{ $key==='all'?'/catalog':'/catalog?view='.$key }}" data-collection="{{ $key }}" @if($collection===$key) aria-current="page" @endif>{{ $title }}</a>
        @endforeach
    </nav>
    <p data-visible-count>{{ $visibleProducts->count() }} 种可订</p>
</div>
<div class="catalog-grid">
@forelse($products as $p)
@php
    $searchTokens = trim(implode(' ', array_filter([$p->name, $p->category, $p->spec, $p->sku ?? '', $p->barcode ?? ''])));
@endphp
<article class="produce" data-frequency="{{ $frequencies->get($p->id,0) }}" data-product-id="{{ $p->id }}" @if(!$visibleProducts->has($loop->index)) hidden @endif data-product-category="{{ $p->category }}" data-product-spec="{{ $p->spec }}" data-product-sku="{{ $p->sku ?? '' }}" data-product-barcode="{{ $p->barcode ?? '' }}" data-product="{{ $searchTokens }}">
<div class="produce-image" data-product-detail="{{ $p->id }}">
@if($p->image)<img src="{{ str_starts_with($p->image, 'product-images/') ? '/'.$p->image : '/assets/produce/'.$p->image.'.webp' }}" alt="" loading="lazy">@else<span aria-hidden="true">{{ mb_substr($p->name,0,1) }}</span>@endif
@if($frequencies->get($p->id,0))<span class="produce-badge">常购 {{ $frequencies->get($p->id,0) }} 次</span>@endif
<button class="favorite-control" type="button" data-favorite-url="/catalog/{{ $p->id }}/favorite"
    aria-label="收藏 {{ $p->name }}" aria-pressed="{{ $favorites->has($p->id)?'true':'false' }}"><span aria-hidden="true">{{ $favorites->has($p->id)?'★':'☆' }}</span></button>
</div>
<div class="produce-body">
    <h3><button type="button" class="produce-name" data-product-detail="{{ $p->id }}">{{ $p->name }}</button></h3>
    <p>{{ $p->sku ? $p->sku.' · ' : '' }}{{ $p->spec }} · {{ $p->measure }}</p>
    @if($showBuyerPrices)
        <p class="produce-price" style="font-weight:700;color:#0c8a44;margin:2px 0 6px">{{ Billing::show($p->effective_price_cents) }} <small style="font-weight:400;color:#52675b">/ {{ $p->measure }}</small></p>
    @endif
<label class="stepper"><span class="sr">订购 {{ $p->name }} 数量（{{ $p->measure }}）</span><button type="button" data-step="-1" aria-label="减少 {{ $p->name }}">−</button><input name="items[{{ $p->id }}]" type="number" min="0" max="999999.99" step="0.01" value="{{ old('items.'.$p->id,$quantities[$p->id]??'') }}" placeholder="0" inputmode="decimal" data-item="{{ $p->name }}" data-price-cents="{{ $showBuyerPrices ? (int) $p->effective_price_cents : '' }}" data-image="{{ $p->image ? (str_starts_with($p->image,'product-images/') ? '/'.$p->image : '/assets/produce/'.$p->image.'.webp') : '' }}" data-measure="{{ $p->measure }}"><button type="button" data-step="1" aria-label="增加 {{ $p->name }}">+</button></label>
</div></article>
@empty<div class="empty">暂无可订商品。</div>@endforelse
</div><p class="empty" data-empty @if($products->isEmpty() || $visibleProducts->isNotEmpty()) hidden @endif>当前清单暂无商品。</p>
<p class="alert error" role="alert" data-favorite-error hidden>收藏未保存，请刷新页面或重新登录后重试。</p>
</section>
</section>
<div class="catalog-aside">
<aside id="order-basket" class="panel basket" tabindex="-1">
<div class="basket-title"><h2>订货清单 <span class="tag" data-count>0 种</span></h2><button type="button" class="quiet" data-clear disabled>清空</button></div>
<div class="picked" data-picked>请在商品目录填写订购数量。</div>
@if($showBuyerPrices)
<p class="amount-box" data-basket-total hidden style="margin:8px 0">预估合计　<strong data-total-amount>¥0.00</strong></p>
@endif
<p class="sr" role="status" data-selection-status></p>
<label>期望交付日期<input type="date" required name="delivery_date" min="{{ Schedule::firstDay() }}" max="{{ now()->addDays(60)->toDateString() }}" value="{{ old('delivery_date',$suggestedDate) }}"></label>
<label>交付方式<select name="fulfillment_method">
@foreach(SystemSettings::FULFILLMENT_METHODS as $mKey => $mLabel)
    <option value="{{ $mKey }}" @selected(old('fulfillment_method', $settings['default_fulfillment']) === $mKey)>{{ $mLabel }}</option>
@endforeach
</select></label>
@if($sites->isNotEmpty())
<label>收货点<select name="site_id"><option value="">单位默认地址</option>
@foreach($sites as $site)<option value="{{ $site->id }}" @selected(old('site_id') == $site->id)>{{ $site->name }} · {{ $site->address }}</option>@endforeach
</select></label>
@endif
<div class="address"><strong>{{ $unit->contact }} · {{ $unit->phone }}</strong><p>{{ $unit->address }}</p></div>
<label>备注（选填）<textarea name="note" maxlength="500" rows="2" placeholder="填写发货、打托或收货要求">{{ old('note') }}</textarea></label>
<p class="payment">无需在线付款 · 按单位对公结算</p>
<button class="primary wide" @disabled($products->isEmpty())>提交订货清单</button>
<details class="plan-from-cart" @if($editingPlan || old('plan_name')) open @endif>
    <summary>{{ $editingPlan?'修改常订计划':'保存为常订计划' }}</summary>
    @if($editingPlan)<input type="hidden" name="plan_id" value="{{ $plan->id }}">@endif
    <label>计划名称<input name="plan_name" maxlength="80" value="{{ old('plan_name',$editingPlan?$plan->name:'') }}"></label>
    <label>建议交付日<select name="weekday">
        <option value="">每次确认时选择</option>
        @foreach(['周一','周二','周三','周四','周五','周六','周日'] as $index=>$weekday)
            <option value="{{ $index+1 }}" @selected((int)old('weekday',$editingPlan?$plan->weekday:0)===$index+1)>{{ $weekday }}</option>
        @endforeach
    </select></label>
    <button class="button wide" formaction="/plans" @disabled($products->isEmpty())>保存计划</button>
</details>
</aside>
<section class="panel shortcuts"><h2>快捷入口</h2><div>
    <a href="/orders">{!! $shortcutIcon('<path d="M8.5 6h12M8.5 12h12M8.5 18h12"/><path d="M3.6 6h.01M3.6 12h.01M3.6 18h.01"/>') !!}订货明细</a>
    <a href="/plans">{!! $shortcutIcon('<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10.2h18"/>') !!}常订计划</a>
    <a href="/orders?status=dispatching">{!! $shortcutIcon('<path d="M2.5 6.5h11v9h-11z"/><path d="M13.5 10h3.8l3.2 3.2v2.3h-7"/><circle cx="6.8" cy="17.8" r="1.9"/><circle cx="17.2" cy="17.8" r="1.9"/>') !!}物流跟踪</a>
    <a href="/catalog?view=frequent">{!! $shortcutIcon('<path d="M12 4.5 14.4 9l5 .5-3.8 3.4 1.1 4.9L12 15.3 7.3 17.8l1.1-4.9L4.6 9.5l5-.5z"/>') !!}常购清单</a>
    <a href="/catalog?view=favorites">{!! $shortcutIcon('<path d="M12 3.6 14.5 9l5.9.6-4.5 3.9 1.3 5.8L12 16.3 6.8 19.3l1.3-5.8L3.6 9.6 9.5 9z"/>') !!}我的收藏</a>
</div></section>
@if(!empty($latestOrder))
<section class="panel track-card">
    <h2>{!! $shortcutIcon('<path d="M2.5 6.5h11v9h-11z"/><path d="M13.5 10h3.8l3.2 3.2v2.3h-7"/><circle cx="6.8" cy="17.8" r="1.9"/><circle cx="17.2" cy="17.8" r="1.9"/>') !!}履约跟踪</h2>
    <ul class="track-steps">
        <li class="done"><span class="step-dot">1</span><span><strong>已下单</strong><br>{{ $latestOrder->number }}</span></li>
        <li @class(['done'=>$latestOrder->dispatched_at,'current'=>!$latestOrder->dispatched_at && $latestOrder->status!=='cancelled'])><span class="step-dot">2</span><span><strong>发货 / 配送中</strong><br>{{ $latestOrder->dispatched_at ? ($latestOrder->tracking_number ? ($latestOrder->carrier ? $latestOrder->carrier.' ' : '').$latestOrder->tracking_number : '供货方已安排发货') : '等待供货方发货' }}</span></li>
        <li @class(['done'=>$latestOrder->status==='delivered','current'=>\App\Services\OrderRecords::progress($latestOrder)==='dispatching'])><span class="step-dot">3</span><span><strong>已交付签收</strong><br>{{ $latestOrder->status==='delivered'?'实送数量已登记':'交付后由供货方登记实收' }}</span></li>
    </ul>
    <p class="pop-note">{{ SystemSettings::FULFILLMENT_METHODS[$latestOrder->fulfillment_method ?? 'delivery'] ?? '配送' }} · 交付日 {{ $latestOrder->delivery_date }}</p>
    <a class="button wide" href="/orders/{{ $latestOrder->id }}">查看订单详情</a>
</section>
@endif
<section class="panel feature-card">
    <h2>平台说明</h2>
    <ul>
        <li><span>1</span>企业专属 · 全品类在线订货</li>
        <li><span>2</span>扫码速查 · 支持编码与条码检索</li>
        <li><span>3</span>灵活履约 · 车队配送、物流或自提</li>
        <li><span>4</span>对公结算 · 月度统一对账</li>
        <li><span>5</span>批次可查 · 质检凭证可追溯</li>
        <li><span>6</span>电子发票 · 含税明细线上归档</li>
    </ul>
</section>
</div>
<div class="mobile-order-bar"><span data-count>0 种</span><a class="primary button" href="#order-basket">查看订货清单</a></div>
</form>

<div class="product-modal" data-product-modal data-open="false" role="dialog" aria-modal="true" aria-labelledby="product-modal-title" hidden>
<div class="modal-card">
    <button type="button" class="modal-close" data-product-modal-close aria-label="关闭商品详情">×</button>
    <div class="modal-head">
        <img data-modal-image src="" alt="" hidden>
        <span class="modal-placeholder" data-modal-placeholder aria-hidden="true" hidden></span>
        <div><h3 id="product-modal-title" data-modal-title>商品</h3><p data-modal-subtitle></p></div>
    </div>
    <div class="modal-body">
        <dl class="modal-meta">
            <div><dt>计量单位</dt><dd data-modal-measure>—</dd></div>
            <div><dt>所属分类</dt><dd data-modal-category>—</dd></div>
            <div><dt>商品编码</dt><dd data-modal-sku>—</dd></div>
            <div><dt>当前数量</dt><dd data-modal-quantity>0</dd></div>
        </dl>
    </div>
    <div class="modal-foot">
        <label class="stepper"><span class="sr">填写订购数量</span><button type="button" data-step="-1" aria-label="减少数量">−</button><input type="number" min="0" max="999999.99" step="0.01" value="0" inputmode="decimal" data-modal-input><button type="button" data-step="1" aria-label="增加数量">+</button></label>
        <button type="button" class="primary" data-product-modal-add>加入清单</button>
    </div>
</div>
</div>
