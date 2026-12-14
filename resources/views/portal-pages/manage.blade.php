@php
use App\Services\Billing;
use App\Services\Pricing;
use App\Services\Quantity;
use App\Services\SystemSettings;
@endphp
<div class="page-head">
    <div><h1>基础设置</h1><p>管理系统行业模板、订货规则、客户单位、岗位账号与商品档案。</p></div>
</div>

<div class="settings-shortcuts">
    <a href="#settings"><span class="stat-icon" style="background:#e8f1ff;color:#1d64c8"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3.2"/><path d="M12 2.5v2.8M12 18.7v2.8M2.5 12h2.8M18.7 12h2.8M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/></svg></span><span>行业与规则</span><strong>{{ $presets[$settings['industry_preset']]['label'] ?? '通用商贸批发' }}</strong></a>
    <a href="#units"><span class="stat-icon" style="background:#e4f6ec;color:#0c8a44"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 21h18"/><path d="M5 21V8.5L12 4l7 4.5V21"/><path d="M9.5 21v-4.5h5V21"/></svg></span><span>客户单位</span><strong>{{ $units->count() }} 家</strong></a>
    <a href="#products"><span class="stat-icon" style="background:#fff3dd;color:#e8960a"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4.5 8.5 12 3l7.5 5.5V20a1 1 0 0 1-1 1h-13a1 1 0 0 1-1-1z"/><path d="M9 12h6"/></svg></span><span>商品档案</span><strong>{{ $products->total() }} 种{{ $query || $selectedCategory || $stock ? '符合筛选' : '' }}</strong></a>
</div>

<datalist id="preset-categories">
    @foreach($categories as $category)<option value="{{ $category }}"></option>@endforeach
</datalist>

<section class="panel settings-panel" id="settings">
    <header class="settings-panel-head">
        <h2>行业配置与订货规则</h2>
    </header>
    <form method="post" action="/admin/settings/preset" class="filter" style="margin-bottom:14px" data-confirm="应用行业模板将重置订货端标题、默认分类、费用科目与订货开关（不会删除已有商品与订单），是否继续？">@csrf
        <label>一键套用行业预设模板
            <select name="preset">
                @foreach($presets as $key => $meta)
                    <option value="{{ $key }}" @selected($settings['industry_preset'] === $key)>{{ $meta['label'] }}</option>
                @endforeach
            </select>
        </label>
        <button class="button">套用行业模板</button>
    </form>

    <form method="post" action="/admin/settings" class="form-grid">@csrf
        <label>订货端主标题<input name="catalog_title" maxlength="80" required value="{{ old('catalog_title', $settings['catalog_title']) }}"></label>
        <label>订货端副标题<input name="catalog_subtitle" maxlength="140" required value="{{ old('catalog_subtitle', $settings['catalog_subtitle']) }}"></label>
        <label class="span">横幅特色标签（逗号分隔，最多 6 个）<input name="catalog_tags" maxlength="200" required value="{{ old('catalog_tags', implode('，', $settings['catalog_tags'])) }}"></label>
        <label>采购端价格显示
            <select name="show_buyer_prices">
                <option value="1" @selected($settings['show_buyer_prices'])>显示客户执行单价与预估金额（通用批发推荐）</option>
                <option value="0" @selected(!$settings['show_buyer_prices'])>隐藏价格，仅按数量订货（食堂/团餐推荐）</option>
            </select>
        </label>
        <label>每日截单限制（截单时间 {{ config('procurement.cutoff') }}）
            <select name="cutoff_enabled">
                <option value="0" @selected(!$settings['cutoff_enabled'])>不限截单，允许随时下当日及后续订单</option>
                <option value="1" @selected($settings['cutoff_enabled'])>启用前一日定时截单（生鲜/次日配推荐）</option>
            </select>
        </label>
        <label>默认交付方式
            <select name="default_fulfillment">
                @foreach(SystemSettings::FULFILLMENT_METHODS as $mKey => $mLabel)
                    <option value="{{ $mKey }}" @selected($settings['default_fulfillment'] === $mKey)>{{ $mLabel }}</option>
                @endforeach
            </select>
        </label>
        <label>新商品默认税率（%）
            <input name="default_tax_rate" type="number" min="0" max="100" step="0.01" required value="{{ old('default_tax_rate', Quantity::show($settings['default_tax_rate_bp'])) }}">
        </label>
        <label>未建账商品交付
            <select name="require_stock_for_delivery">
                <option value="0" @selected(!($settings['require_stock_for_delivery'] ?? false))>允许交付，出库成本留待补录（默认）</option>
                <option value="1" @selected($settings['require_stock_for_delivery'] ?? false)>严格模式：未登记入库的商品禁止登记实送</option>
            </select>
        </label>
        <label class="span">商品分类排序（逗号或换行分隔，排在前面的优先展示）
            <textarea name="categories" rows="2" maxlength="1000" required>{{ old('categories', implode('，', $settings['categories'])) }}</textarea>
        </label>
        <label class="span">日常经营费用科目（逗号或换行分隔）
            <textarea name="expense_categories" rows="2" maxlength="1000" required>{{ old('expense_categories', implode('，', $settings['expense_categories'])) }}</textarea>
        </label>
        <div class="end"><button class="primary">保存系统配置</button></div>
    </form>
</section>

<section class="panel settings-panel" id="units">
    <header class="settings-panel-head">
        <h2>客户单位与订货账号</h2>
        <a class="primary button" href="#new-unit" data-open-details="new-unit">新增单位</a>
    </header>
    <details id="new-unit" class="settings-create">
        <summary>新增单位表单</summary>
        @include('unit-form',['u'=>null,'buyer'=>null])
    </details>
    @forelse($units as $u)
        @php
            $buyer = $buyers[$u->id] ?? null;
            $discountBp = (int) ($u->discount_bp ?? 10000);
        @endphp
        <details class="settings-entry">
            <summary>
                <span><strong>{{ $u->name }}</strong><small>{{ $buyer?->username ?? '未开户' }} · {{ Pricing::formatDiscount($discountBp) }}</small></span>
                <span class="tag {{ $buyer?->active ? 'delivered' : 'submitted' }}">{{ !$buyer ? '未开户' : ($buyer->active ? '已启用' : '已停用') }}</span>
                <span class="settings-edit">编辑</span>
            </summary>
            @include('unit-form',['buyer'=>$buyer])
        </details>
    @empty
        <p class="empty">暂无采购单位。</p>
    @endforelse
</section>

<section class="panel settings-panel" id="staff">
    <header class="settings-panel-head"><h2>岗位账号</h2><a class="primary button" href="#new-staff" data-open-details="new-staff">新增岗位账号</a></header>
    <details id="new-staff" class="settings-create"><summary>新增账号</summary>@include('staff-form', ['staff'=>null])</details>
    @foreach($staffAccounts as $staff)
        <details class="settings-entry">
            <summary><span><strong>{{ $staff->name }}</strong><small>{{ $staff->username }} · {{ \App\Models\User::STAFF_ROLES[$staff->role] }} {{ $units->firstWhere('id',$staff->unit_id)?->name }}</small></span>
                <span class="tag">{{ $staff->active?'已启用':'已停用' }}</span><span class="settings-edit">编辑</span></summary>
            @include('staff-form')
        </details>
    @endforeach
</section>
<section class="panel settings-panel" id="products">
    @php
        $exportQuery = array_filter(['q' => $query, 'category' => $selectedCategory, 'stock' => $stock]);
    @endphp
    <header class="settings-panel-head">
        <h2>商品管理</h2>
        <div class="settings-panel-actions">
            <a class="button" href="/admin/products/export{{ $exportQuery ? '?'.http_build_query($exportQuery) : '' }}">导出商品</a>
            <a class="button" href="#import-products" data-open-details="import-products">批量导入</a>
            <a class="primary button" href="#new-product" data-open-details="new-product">新增商品</a>
        </div>
    </header>
    <form class="filter settings-filter" method="get" action="/admin/manage#products">
        <label>名称 / SKU / 条码<input type="search" name="q" value="{{ $query }}" maxlength="80" placeholder="搜索名称、编码或扫码"></label>
        <label id="categories">分类<select name="category">
            <option value="">全部分类</option>
            @foreach($categories as $category)<option @selected($category===$selectedCategory)>{{ $category }}</option>@endforeach
        </select></label>
        <label>可订状态<select name="stock">
            <option value="">全部状态</option>
            <option value="available" @selected($stock==='available')>在售可订</option>
            <option value="unpriced" @selected($stock==='unpriced')>待定价</option>
            <option value="inactive" @selected($stock==='inactive')>已下架</option>
        </select></label>
        <label>每页显示<select name="per_page">
            @foreach([15,30,50] as $size)<option value="{{ $size }}" @selected($perPage===$size)>{{ $size }} 条</option>@endforeach
        </select></label>
        <button class="primary">筛选</button>
        <a href="/admin/manage#products">重置</a>
    </form>
    <details id="import-products" class="settings-create" @if($errors->has('file')) open @endif>
        <summary>批量导入 / 批量改价（Excel / CSV）</summary>
        <form method="post" action="/admin/products/import" class="form-grid" enctype="multipart/form-data">@csrf
            <label class="span">选择表格文件（.xlsx 或 .csv）
                <input type="file" name="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required>
            </label>
            <div class="span">
                <p class="muted" style="margin:0 0 10px">支持直接导出当前商品表修改单价、SKU、条形码、税率或状态后重新导入。优先按「商品ID」或「商品编码(SKU)」匹配，未填时按「商品名称 + 规格 + 计量单位」匹配更新或自动新增。<a href="/admin/products/export?template=1">下载导入模板 (.xlsx)</a></p>
                <button class="primary">开始导入</button>
            </div>
        </form>
    </details>
    <details id="new-product" class="settings-create">
        <summary>新增商品表单</summary>
        @include('product-form',['p'=>null])
    </details>
    @if($products->total())
        <p class="muted" style="font-size:13px;margin:0 0 10px">共 {{ $products->total() }} 种商品，当前显示第 {{ $products->firstItem() }}–{{ $products->lastItem() }} 种</p>
    @endif
    @forelse($products as $p)
        @php
            $availability = !$p->active ? '已下架' : ($p->price_cents===null ? '待定价' : '可订');
        @endphp
        <details class="settings-entry">
            <summary>
                <span><strong>{{ $p->name }}</strong><small>{{ $p->sku ? $p->sku.' · ' : '' }}{{ $p->category }} · {{ $p->spec }} · {{ Billing::show($p->price_cents) }}{{ ($p->tax_rate_bp ?? 0) > 0 ? ' (税率 '.Pricing::formatTaxRate((int)$p->tax_rate_bp).')' : '' }}</small></span>
                <span class="tag {{ $availability==='可订' ? 'delivered' : ($availability==='已下架' ? 'cancelled' : 'submitted') }}">{{ $availability }}</span>
                <span class="settings-edit">编辑</span>
            </summary>
            @include('product-form')
        </details>
    @empty
        <p class="empty">{{ $query || $selectedCategory || $stock ? '没有符合筛选条件的商品。' : '暂无商品。' }}</p>
    @endforelse
    @include('pagination', ['pager' => $products])
</section>

<div class="product-modal image-editor-modal" data-image-editor data-open="false" role="dialog" aria-modal="true" aria-labelledby="image-editor-title" hidden>
<div class="modal-card image-editor-card">
    <button type="button" class="modal-close" data-editor-close aria-label="关闭图片编辑器">×</button>
    <div class="image-editor-head">
        <h3 id="image-editor-title">编辑商品图片</h3>
        <p>拖拽调整位置，滚轮或滑块缩放，保存时自动压缩为 WebP。</p>
    </div>
    <div class="image-editor-stage">
        <canvas width="480" height="360" data-editor-canvas></canvas>
    </div>
    <div class="image-editor-controls">
        <div class="image-editor-buttons">
            <button type="button" class="button" data-editor-ratio="4:3" aria-pressed="true">4:3 推荐</button>
            <button type="button" class="button" data-editor-ratio="1:1" aria-pressed="false">1:1 方形</button>
            <button type="button" class="button" data-editor-rotate="-90">↺ 左转 90°</button>
            <button type="button" class="button" data-editor-rotate="90">↻ 右转 90°</button>
            <button type="button" class="quiet" data-editor-reset>重置</button>
        </div>
        <label class="image-editor-zoom">
            <span>缩放 <strong data-editor-zoom-label>100%</strong></span>
            <input type="range" min="1" max="3" step="0.02" value="1" data-editor-zoom>
        </label>
    </div>
    <div class="modal-foot image-editor-foot">
        <button type="button" class="button" data-editor-close>取消</button>
        <button type="button" class="primary" data-editor-apply>应用裁剪</button>
    </div>
</div>
</div>
