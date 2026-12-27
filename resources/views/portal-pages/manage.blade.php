@php
use App\Services\Billing;
use App\Services\Pricing;
use App\Services\Quantity;
use App\Services\SystemSettings;
$currentLogoUrl = SystemSettings::logoUrl($settings['company_logo'] ?? '');
$defaultTax = Quantity::show($settings['default_tax_rate_bp'] ?? 0);
@endphp
<div class="page-head">
    <div>
        <h1>基础设置</h1>
        <p>管理企业品牌与欢迎页、行业模板、订货规则、客户单位、岗位账号与商品档案。</p>
    </div>
</div>

<div class="settings-shortcuts">
    <a href="#branding"><span class="stat-icon tone-green"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m21 16-5-5-4 4-2-2-7 7"/></svg></span><span>企业信息与 Logo</span><strong>{{ $settings['company_name'] }}</strong></a>
    <a href="#settings"><span class="stat-icon tone-blue"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3.2"/><path d="M12 2.5v2.8M12 18.7v2.8M2.5 12h2.8M18.7 12h2.8M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/></svg></span><span>行业与规则</span><strong>{{ $presets[$settings['industry_preset']]['label'] ?? '通用商贸批发' }}</strong></a>
    <a href="#units"><span class="stat-icon tone-green"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 21h18"/><path d="M5 21V8.5L12 4l7 4.5V21"/><path d="M9.5 21v-4.5h5V21"/></svg></span><span>客户单位</span><strong>{{ $units->count() }} 家</strong></a>
    <a href="#products"><span class="stat-icon tone-amber"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4.5 8.5 12 3l7.5 5.5V20a1 1 0 0 1-1 1h-13a1 1 0 0 1-1-1z"/><path d="M9 12h6"/></svg></span><span>商品档案</span><strong>{{ $products->total() }} 种{{ $query || $selectedCategory || $stock ? '符合筛选' : '' }}</strong></a>
</div>

<datalist id="preset-categories">
    @foreach($categories as $category)<option value="{{ $category }}"></option>@endforeach
</datalist>

<section class="panel settings-panel" id="branding">
    <header class="panel-head-row">
        <div>
            <h2>企业信息与品牌展示</h2>
            <p class="panel-sub">自定义企业名称、Logo、工作台欢迎语与登录页文案，保存后全站即时生效。</p>
        </div>
    </header>
    <form method="post" action="/admin/settings/branding" class="form-grid" enctype="multipart/form-data">@csrf
        <div class="span brand-logo-field">
            <div class="brand-logo-preview">
                <span @class(['brand-logo', 'has-image' => (bool) $currentLogoUrl])>
                    @if($currentLogoUrl)
                        <img src="{{ $currentLogoUrl }}" alt="{{ $settings['company_name'] }}">
                    @else
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 19.5C5 9.8 12 4.2 20.5 4.2c0 8.3-5.3 15.3-15.5 15.3z"/><path d="M5 19.5c3-6.3 7.2-10.4 12.5-12.5"/></svg>
                    @endif
                </span>
                <div>
                    <strong>企业 Logo（同步应用于侧边栏、登录页与浏览器图标）</strong>
                    <small>支持 PNG / JPG / WebP，建议正方形透明底图标，单张不超过 2MB，分辨率不超过 2048×2048。</small>
                </div>
            </div>
            <div class="brand-logo-inputs">
                <input type="file" name="logo" accept="image/png,image/jpeg,image/webp">
                @if($currentLogoUrl)
                    <label><input type="checkbox" name="remove_logo" value="1"> 恢复默认图标</label>
                @endif
            </div>
        </div>
        <label>企业 / 平台名称
            <input name="company_name" maxlength="40" required value="{{ old('company_name', $settings['company_name']) }}">
        </label>
        <label>工作台欢迎主标题
            <input name="welcome_title" maxlength="60" required placeholder="如：您好，管理员" value="{{ old('welcome_title', $settings['welcome_title']) }}">
        </label>
        <label class="span">工作台欢迎副标题（留空则自动展示当前行业简介）
            <input name="welcome_subtitle" maxlength="180" placeholder="如：欢迎使用 XX 供应链管理系统 · 高效协同 · 精准履约" value="{{ old('welcome_subtitle', $settings['welcome_subtitle']) }}">
        </label>
        <label class="span">登录页提示语
            <input name="login_tip" maxlength="120" required value="{{ old('login_tip', $settings['login_tip']) }}">
        </label>
        <label class="span">登录页特色亮点（换行或逗号分隔，最多 4 条）
            <textarea name="login_points" rows="2" maxlength="400">{{ old('login_points', implode("\n", $settings['login_points'])) }}</textarea>
        </label>
        <div class="span">
            <span class="field-group-label">全站主题配色（点击可实时预览，保存后同步至侧边栏、按钮与登录页）</span>
            <div class="theme-picker" role="radiogroup" aria-label="全站主题配色">
                @php
                    $selectedTheme = old('theme_color', $settings['theme_color'] ?? 'emerald');
                @endphp
                @foreach(SystemSettings::THEMES as $tKey => $tMeta)
                    <label class="theme-option">
                        <input type="radio" name="theme_color" value="{{ $tKey }}" @checked($selectedTheme === $tKey) data-theme-preview="{{ $tKey }}">
                        <span class="theme-swatch" style="background:{{ $tMeta['swatch'] }}" aria-hidden="true"></span>
                        <span class="theme-meta">
                            <strong>{{ $tMeta['label'] }}</strong>
                            <small>{{ $tMeta['desc'] }}</small>
                        </span>
                    </label>
                @endforeach
            </div>
        </div>
        <div class="end"><button class="primary">保存企业信息</button></div>
    </form>
</section>

<section class="panel settings-panel" id="settings">
    <header class="panel-head-row">
        <div>
            <h2>行业配置与订货规则</h2>
            <p class="panel-sub">快速切换行业模板，或精细调整价格展示、截单时间、税率、效期回溯与默认分类。</p>
        </div>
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
                <option value="1" @selected((string) old('show_buyer_prices', $settings['show_buyer_prices'] ? '1' : '0') === '1')>显示客户执行单价与预估金额（通用批发推荐）</option>
                <option value="0" @selected((string) old('show_buyer_prices', $settings['show_buyer_prices'] ? '1' : '0') === '0')>隐藏价格，仅按数量订货（食堂/团餐推荐）</option>
            </select>
        </label>
        <label>每日截单限制（当前 {{ $settings['order_cutoff'] ?? config('procurement.cutoff') }}）
            <select name="cutoff_enabled">
                <option value="0" @selected((string) old('cutoff_enabled', $settings['cutoff_enabled'] ? '1' : '0') === '0')>不限截单，允许随时下当日及后续订单</option>
                <option value="1" @selected((string) old('cutoff_enabled', $settings['cutoff_enabled'] ? '1' : '0') === '1')>启用前一日定时截单（生鲜/次日配推荐）</option>
            </select>
        </label>
        <label>每日截单时刻
            <input name="order_cutoff" type="time" required value="{{ old('order_cutoff', $settings['order_cutoff'] ?? config('procurement.cutoff')) }}">
        </label>
        <label>临期批次统计回溯天数
            <input name="batch_lookback_days" type="number" min="30" max="1095" step="1" required value="{{ old('batch_lookback_days', $settings['batch_lookback_days'] ?? 365) }}">
        </label>
        <label>默认交付方式
            <select name="default_fulfillment">
                @foreach(SystemSettings::FULFILLMENT_METHODS as $mKey => $mLabel)
                    <option value="{{ $mKey }}" @selected(old('default_fulfillment', $settings['default_fulfillment']) === $mKey)>{{ $mLabel }}</option>
                @endforeach
            </select>
        </label>
        <label>新商品默认税率（%）
            <input name="default_tax_rate" type="number" min="0" max="100" step="0.01" required value="{{ old('default_tax_rate', Quantity::show($settings['default_tax_rate_bp'])) }}">
        </label>
        <label>未建账商品交付
            <select name="require_stock_for_delivery">
                <option value="0" @selected((string) old('require_stock_for_delivery', ($settings['require_stock_for_delivery'] ?? false) ? '1' : '0') === '0')>允许交付，出库成本留待补录（默认）</option>
                <option value="1" @selected((string) old('require_stock_for_delivery', ($settings['require_stock_for_delivery'] ?? false) ? '1' : '0') === '1')>严格模式：未登记入库的商品禁止登记实送</option>
            </select>
        </label>
        <label class="span">商品分类排序（逗号或换行分隔，排在前面的优先展示）
            <textarea name="categories" rows="2" maxlength="1000" required>{{ old('categories', implode('，', $settings['categories'])) }}</textarea>
        </label>
        <label class="span">日常经营费用科目（逗号或换行分隔）
            <textarea name="expense_categories" rows="2" maxlength="1000" required>{{ old('expense_categories', implode('，', $settings['expense_categories'])) }}</textarea>
        </label>
        <label>Webhook 消息推送
            <select name="webhook_enabled">
                <option value="0" @selected((string) old('webhook_enabled', ($settings['webhook_enabled'] ?? false) ? '1' : '0') === '0')>关闭</option>
                <option value="1" @selected((string) old('webhook_enabled', ($settings['webhook_enabled'] ?? false) ? '1' : '0') === '1')>开启（支持企微 / 钉钉 / 飞书）</option>
            </select>
        </label>
        <label class="span">Webhook 群机器人地址（开启推送时必填）
            <input name="webhook_url" type="url" maxlength="300" value="{{ old('webhook_url', $settings['webhook_url'] ?? '') }}" placeholder="https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=...">
        </label>
        <div class="end"><button class="primary">保存系统配置</button></div>
    </form>
    @if(!empty($settings['webhook_url']))
    <div class="settings-inline-actions">
        <form method="post" action="/admin/settings/webhook-test">@csrf
            <button class="button">发送测试消息</button>
        </form>
        <form method="post" action="/admin/settings/webhook-alerts">@csrf
            <button class="button">立即推送今日预警播报</button>
        </form>
    </div>
    @endif
</section>

<section class="panel settings-panel" id="units">
    <header class="panel-head-row">
        <div>
            <h2>客户单位与订货账号</h2>
            <p class="panel-sub">共 {{ $units->count() }} 家采购单位，点击右侧「编辑」可修改折扣、收货地址或重设密码。</p>
        </div>
        <button type="button" class="primary"
                data-drawer-open="drawer-unit"
                data-drawer-title="新增客户单位"
                data-drawer-pwd-required="1"
                data-drawer-reset>+ 新增单位</button>
    </header>
    <div class="table-wrap"><table>
        <thead><tr><th>单位名称</th><th>订货账号</th><th>联系人 / 电话</th><th>客户折扣</th><th>收货地址</th><th>状态</th><th style="width:90px">操作</th></tr></thead>
        <tbody>
        @forelse($units as $u)
            @php
                $buyer = $buyers[$u->id] ?? null;
                $discountBp = (int) ($u->discount_bp ?? 10000);
                $fill = json_encode([
                    'id' => $u->id,
                    'name' => $u->name,
                    'username' => $buyer?->username ?? '',
                    'contact' => $u->contact ?? '',
                    'phone' => $u->phone ?? '',
                    'discount' => Quantity::show($discountBp),
                    'credit_limit' => ((int) ($u->credit_limit_cents ?? 0)) > 0 ? number_format(((int) $u->credit_limit_cents) / 100, 2, '.', '') : '0',
                    'credit_days' => (int) ($u->credit_days ?? 0),
                    'route_name' => $u->route_name ?? '',
                    'active' => ($buyer?->active ?? true) ? '1' : '0',
                    'address' => $u->address ?? '',
                ], JSON_UNESCAPED_UNICODE);
            @endphp
            <tr>
                <td><strong>{{ $u->name }}</strong></td>
                <td><code>{{ $buyer?->username ?? '未开户' }}</code></td>
                <td>{{ $u->contact }} <small class="muted">{{ $u->phone }}</small></td>
                <td>{{ Pricing::formatDiscount($discountBp) }}</td>
                <td class="muted">{{ $u->address }}</td>
                <td><span class="tag {{ $buyer?->active ? 'delivered' : 'submitted' }}">{{ !$buyer ? '未开户' : ($buyer->active ? '已启用' : '已停用') }}</span></td>
                <td>
                    <button type="button" class="row-action-btn"
                            data-drawer-open="drawer-unit"
                            data-drawer-title="编辑客户单位：{{ $u->name }}"
                            data-drawer-pwd-required="{{ $buyer ? '0' : '1' }}"
                            data-drawer-fill="{{ $fill }}">编辑</button>
                </td>
            </tr>
        @empty
            <tr><td colspan="7">暂无采购单位。</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>

<section class="panel settings-panel" id="staff">
    <header class="panel-head-row">
        <div>
            <h2>岗位账号</h2>
            <p class="panel-sub">管理配送员、财务、单位财务等内部协作岗位账号。</p>
        </div>
        <button type="button" class="primary"
                data-drawer-open="drawer-staff"
                data-drawer-title="新增岗位账号"
                data-drawer-pwd-required="1"
                data-drawer-lock-role="0"
                data-drawer-reset>+ 新增岗位账号</button>
    </header>
    <div class="table-wrap"><table>
        <thead><tr><th>姓名</th><th>登录账号</th><th>岗位角色</th><th>归属单位</th><th>状态</th><th style="width:90px">操作</th></tr></thead>
        <tbody>
        @forelse($staffAccounts as $staff)
            @php
                $fill = json_encode([
                    'id' => $staff->id,
                    'role' => $staff->role,
                    'unit_id' => $staff->unit_id ?? '',
                    'name' => $staff->name,
                    'username' => $staff->username,
                    'active' => $staff->active ? '1' : '0',
                ], JSON_UNESCAPED_UNICODE);
            @endphp
            <tr>
                <td><strong>{{ $staff->name }}</strong></td>
                <td><code>{{ $staff->username }}</code></td>
                <td><span class="tag">{{ \App\Models\User::STAFF_ROLES[$staff->role] ?? $staff->role }}</span></td>
                <td class="muted">{{ $units->firstWhere('id',$staff->unit_id)?->name ?? '平台总部' }}</td>
                <td><span class="tag {{ $staff->active ? 'delivered' : 'submitted' }}">{{ $staff->active?'已启用':'已停用' }}</span></td>
                <td>
                    <button type="button" class="row-action-btn"
                            data-drawer-open="drawer-staff"
                            data-drawer-title="编辑岗位账号：{{ $staff->name }}"
                            data-drawer-pwd-required="0"
                            data-drawer-lock-role="1"
                            data-drawer-fill="{{ $fill }}">编辑</button>
                </td>
            </tr>
        @empty
            <tr><td colspan="6">暂无岗位账号。</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>

<section class="panel settings-panel" id="products" data-pjax-zone="manage-products">
    @php
        $exportQuery = array_filter(['q' => $query, 'category' => $selectedCategory, 'stock' => $stock]);
    @endphp
    <header class="panel-head-row">
        <div>
            <h2>商品档案</h2>
            <p class="panel-sub">共 {{ $products->total() }} 种商品{{ $products->total() ? '，当前第 '.$products->firstItem().'–'.$products->lastItem().' 种' : '' }}。</p>
        </div>
        <div class="settings-panel-actions">
            <a class="button" href="/admin/products/export{{ $exportQuery ? '?'.http_build_query($exportQuery) : '' }}">导出商品</a>
            <button type="button" class="button"
                    data-drawer-open="drawer-import-products"
                    data-drawer-title="批量导入 / 批量改价">批量导入</button>
            <button type="button" class="primary"
                    data-drawer-open="drawer-product"
                    data-drawer-title="新增商品"
                    data-drawer-image=""
                    data-drawer-reset>+ 新增商品</button>
        </div>
    </header>
    <form class="filter settings-filter" method="get" action="/admin/manage" data-pjax-form>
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
        @if($query || $selectedCategory || $stock)<a href="/admin/manage#products" data-pjax>重置</a>@endif
    </form>

    <div class="table-wrap"><table>
        <thead><tr><th>商品</th><th>编码 / 分类</th><th>规格 / 单位</th><th>含税单价</th><th>税率</th><th>追溯</th><th>状态</th><th style="width:90px">操作</th></tr></thead>
        <tbody>
        @forelse($products as $p)
            @php
                $availability = !$p->active ? '已下架' : ($p->price_cents===null ? '待定价' : '可订');
                $imgSrc = !empty($p->image)
                    ? (str_starts_with($p->image, 'product-images/') ? '/'.$p->image : '/assets/produce/'.$p->image.'.webp')
                    : '';
                $fill = json_encode([
                    'id' => $p->id,
                    'name' => $p->name,
                    'sku' => $p->sku ?? '',
                    'barcode' => $p->barcode ?? '',
                    'category' => $p->category,
                    'spec' => $p->spec,
                    'measure' => $p->measure,
                    'price' => isset($p->price_cents) ? Quantity::show($p->price_cents) : '',
                    'tax_rate' => Quantity::show($p->tax_rate_bp ?? ($settings['default_tax_rate_bp'] ?? 0)),
                    'safety_stock' => (($p->safety_stock ?? 0) > 0) ? Quantity::show($p->safety_stock) : '',
                    'default_supplier_id' => $p->default_supplier_id ? (string) $p->default_supplier_id : '',
                    'active' => $p->active ? '1' : '0',
                    'trace_required' => ($p->trace_required ?? false) ? '1' : '0',
                    'expiry_required' => ($p->expiry_required ?? false) ? '1' : '0',
                ], JSON_UNESCAPED_UNICODE);
            @endphp
            <tr>
                <td>
                    <div class="table-product-cell">
                        @if($imgSrc)
                            <img class="table-thumb" src="{{ $imgSrc }}" alt="" width="36" height="36" loading="lazy">
                        @else
                            <span class="table-thumb-placeholder">{{ mb_substr($p->name, 0, 1) }}</span>
                        @endif
                        <div><strong>{{ $p->name }}</strong></div>
                    </div>
                </td>
                <td>{{ $p->category }}@if($p->sku) <small class="muted">· {{ $p->sku }}</small>@endif</td>
                <td>{{ $p->spec }} / {{ $p->measure }}</td>
                <td><strong>{{ Billing::show($p->price_cents) }}</strong></td>
                <td class="muted">{{ ($p->tax_rate_bp ?? 0) > 0 ? Pricing::formatTaxRate((int)$p->tax_rate_bp) : '0%' }}</td>
                <td class="muted">{{ ($p->trace_required ?? false) ? '必填批次' : '按需' }}{{ ($p->expiry_required ?? false) ? ' · 效期' : '' }}</td>
                <td><span class="tag {{ $availability==='可订' ? 'delivered' : ($availability==='已下架' ? 'cancelled' : 'submitted') }}">{{ $availability }}</span></td>
                <td>
                    <button type="button" class="row-action-btn"
                            data-drawer-open="drawer-product"
                            data-drawer-title="编辑商品：{{ $p->name }}"
                            data-drawer-image="{{ $imgSrc }}"
                            data-drawer-fill="{{ $fill }}">编辑</button>
                </td>
            </tr>
        @empty
            <tr><td colspan="8">{{ $query || $selectedCategory || $stock ? '没有符合筛选条件的商品。' : '暂无商品。' }}</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @include('pagination', ['pager' => $products])
</section>

@php
    $unitFailed = $errors->hasAny(['id','name','username','account_password','active','contact','phone','discount','credit_limit','credit_days','route_name','address']);
    $staffFailed = $errors->hasAny(['id','name','username','account_password','active','role','unit_id']);
    $productFailed = $errors->hasAny(['id','name','active','sku','barcode','category','spec','measure','price','tax_rate','safety_stock','default_supplier_id','trace_required','expiry_required','image']);
@endphp
<!-- 客户单位抽屉 -->
<div class="ui-drawer" id="drawer-unit" @if($unitFailed) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-unit-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-unit-title">新增客户单位</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/units" class="ui-drawer-body">@csrf
            <input type="hidden" name="id" value="{{ $unitFailed ? old('id') : '' }}">
            <div class="ui-drawer-fields">
                <label>单位名称<input name="name" required maxlength="100" value="{{ $unitFailed ? old('name') : '' }}"></label>
                <label>登录账号<input name="username" required maxlength="60" autocomplete="off" value="{{ $unitFailed ? old('username') : '' }}"></label>
                <label>联系人<input name="contact" required maxlength="60" value="{{ $unitFailed ? old('contact') : '' }}"></label>
                <label>联系电话<input name="phone" required maxlength="40" value="{{ $unitFailed ? old('phone') : '' }}"></label>
                <label>客户价格折扣（%，100 为标准价，95 为 95 折）<input name="discount" type="number" min="1" max="200" step="0.01" value="{{ $unitFailed ? old('discount', '100') : '100' }}"></label>
                <label>信用额度上限（元，0 为不限）<input name="credit_limit" type="number" min="0" max="9999999.99" step="0.01" value="{{ $unitFailed ? old('credit_limit', '0') : '0' }}"></label>
                <label>最大授信账期（天，0 为不限）<input name="credit_days" type="number" min="0" max="365" step="1" value="{{ $unitFailed ? old('credit_days', '0') : '0' }}"></label>
                <label>配送路线 / 片区（选填）<input name="route_name" maxlength="60" placeholder="如：东线、南线、校园专线" value="{{ $unitFailed ? old('route_name') : '' }}"></label>
                <label>账号状态<select name="active"><option value="1" @selected(!$unitFailed || (string) old('active', '1') === '1')>启用</option><option value="0" @selected($unitFailed && (string) old('active') === '0')>停用</option></select></label>
                <label>收货地址<input name="address" required maxlength="220" value="{{ $unitFailed ? old('address') : '' }}"></label>
                <label><span data-pwd-label>初始密码</span><input type="password" name="account_password" minlength="10" maxlength="72" autocomplete="new-password" @if(!$unitFailed || !old('id')) required @endif></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">保存单位</button>
            </footer>
        </form>
    </div>
</div>

<!-- 岗位账号抽屉 -->
<div class="ui-drawer" id="drawer-staff" @if($staffFailed) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-staff-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-staff-title">新增岗位账号</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/staff" class="ui-drawer-body" data-staff-form>@csrf
            <input type="hidden" name="id" value="{{ $staffFailed ? old('id') : '' }}">
            <input type="hidden" name="role" data-shadow="role" disabled>
            <input type="hidden" name="unit_id" data-shadow="unit_id" disabled>
            <div class="ui-drawer-fields">
                <label>岗位<select name="role" data-staff-role>@foreach(\App\Models\User::STAFF_ROLES as $value=>$label)<option value="{{ $value }}" @selected($staffFailed && old('role') === $value)>{{ $label }}</option>@endforeach</select></label>
                <label>所属采购单位（单位财务必选）<select name="unit_id" data-staff-unit><option value="">请选择</option>@foreach($units as $unit)<option value="{{ $unit->id }}" @selected($staffFailed && (string) old('unit_id') === (string) $unit->id)>{{ $unit->name }}</option>@endforeach</select></label>
                <label>姓名<input name="name" required maxlength="60" value="{{ $staffFailed ? old('name') : '' }}"></label>
                <label>登录账号<input name="username" required maxlength="60" autocomplete="off" value="{{ $staffFailed ? old('username') : '' }}"></label>
                <label><span data-pwd-label>初始密码</span><input name="account_password" type="password" minlength="10" maxlength="72" autocomplete="new-password" @if(!$staffFailed || !old('id')) required @endif></label>
                <label>账号状态<select name="active"><option value="1" @selected(!$staffFailed || (string) old('active', '1') === '1')>启用</option><option value="0" @selected($staffFailed && (string) old('active') === '0')>停用</option></select></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">保存账号</button>
            </footer>
        </form>
    </div>
</div>
<script>
(() => {
    const form = document.querySelector('[data-staff-form]');
    if (!form) return;
    const roleSel = form.querySelector('[data-staff-role]');
    const unitSel = form.querySelector('[data-staff-unit]');
    function syncUnitRequired() {
        const isUnitFinance = roleSel?.value === 'unit_finance';
        if (unitSel && !unitSel.disabled) unitSel.required = isUnitFinance;
    }
    roleSel?.addEventListener('change', syncUnitRequired);
    syncUnitRequired();
})();
</script>

<!-- 商品抽屉 -->
<div class="ui-drawer" id="drawer-product" @if($productFailed) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-product-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel" style="width:min(540px,100vw)">
        <header class="ui-drawer-head">
            <h3 id="drawer-product-title">新增商品</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/products" class="ui-drawer-body" enctype="multipart/form-data">@csrf
            <input type="hidden" name="id" value="{{ $productFailed ? old('id') : '' }}">
            <div class="ui-drawer-fields">
                <label>商品名称<input name="name" maxlength="80" required value="{{ $productFailed ? old('name') : '' }}"></label>
                <div class="drawer-two-col">
                    <label>商品编码（SKU）<input name="sku" maxlength="40" placeholder="如：SKU-1001" value="{{ $productFailed ? old('sku') : '' }}"></label>
                    <label>商品条形码<input name="barcode" maxlength="40" placeholder="支持扫码" value="{{ $productFailed ? old('barcode') : '' }}"></label>
                </div>
                <div class="drawer-two-col">
                    <label>分类<input name="category" maxlength="40" list="preset-categories" required value="{{ $productFailed ? old('category') : '' }}"></label>
                    <label>计量单位<input name="measure" maxlength="12" required placeholder="斤 / 箱 / 袋" value="{{ $productFailed ? old('measure') : '' }}"></label>
                </div>
                <label>规格型号<input name="spec" maxlength="80" required placeholder="如：500g/份 或 净菜箱装" value="{{ $productFailed ? old('spec') : '' }}"></label>
                <div class="drawer-two-col">
                    <label>含税单价（元，留空待定价）<input name="price" type="number" min="0" max="999999.99" step="0.01" placeholder="留空表示待定价" value="{{ $productFailed ? old('price') : '' }}"></label>
                    <label>税率（%）<input name="tax_rate" type="number" min="0" max="100" step="0.01" value="{{ $productFailed ? old('tax_rate', $defaultTax) : $defaultTax }}"></label>
                </div>
                <div class="drawer-two-col">
                    <label>安全库存（低于此值预警）<input name="safety_stock" type="number" min="0" max="999999.99" step="0.01" placeholder="0 表示不预警" value="{{ $productFailed ? old('safety_stock') : '' }}"></label>
                    <label>默认供应商（选填）<select name="default_supplier_id"><option value="">未绑定供应商</option>
                        @foreach(($suppliers ?? collect()) as $sup)<option value="{{ $sup->id }}" @selected($productFailed && (string) old('default_supplier_id') === (string) $sup->id)>{{ $sup->name }}{{ $sup->active ? '' : '（已停用）' }}</option>@endforeach
                    </select></label>
                </div>
                <div class="drawer-two-col">
                    <label>可订状态<select name="active"><option value="1" @selected(!$productFailed || (string) old('active', '1') === '1')>可订</option><option value="0" @selected($productFailed && (string) old('active') === '0')>下架</option></select></label>
                    <label>批次追溯<select name="trace_required"><option value="0" @selected(!$productFailed || (string) old('trace_required', '0') === '0')>按需登记</option><option value="1" @selected($productFailed && (string) old('trace_required') === '1')>实送时必填</option></select></label>
                </div>
                <label>效期 / 保质期管理<select name="expiry_required"><option value="0" @selected(!$productFailed || (string) old('expiry_required', '0') === '0')>不限效期（批次有效期选填）</option><option value="1" @selected($productFailed && (string) old('expiry_required') === '1')>必填效期（食品/医用等有保质期）</option></select></label>
                <div class="image-field" data-image-field>
                    <label>商品图片
                        <input type="file" name="image" accept="image/jpeg,image/png,image/webp" data-image-input>
                    </label>
                    <input type="hidden" name="remove_image" value="0" data-image-remove-input>
                    <small data-image-status>JPG、PNG 或 WebP，最大 {{ rtrim(rtrim(number_format(min(5, \Illuminate\Http\UploadedFile::getMaxFilesize() / 1048576), 2, '.', ''), '0'), '.') }} MB，分辨率不超过 4096×4096，选图后可在线裁剪、旋转并自动压缩。</small>
                    <div class="image-preview-row">
                        <img data-image-preview hidden alt="商品图片预览" width="120" height="90">
                        <div class="image-preview-actions">
                            <button type="button" class="button" data-image-edit hidden>裁剪 / 旋转</button>
                            <button type="button" class="danger" data-image-remove hidden>移除图片</button>
                        </div>
                    </div>
                </div>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">保存商品</button>
            </footer>
        </form>
    </div>
</div>

<!-- 批量导入抽屉 -->
<div class="ui-drawer" id="drawer-import-products" @if($errors->has('file')) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-import-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-import-title">批量导入 / 批量改价</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/products/import" class="ui-drawer-body" enctype="multipart/form-data">@csrf
            <div class="ui-drawer-fields">
                <label>选择表格文件（.xlsx 或 .csv）
                    <input type="file" name="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required>
                </label>
                <p class="drawer-tip">支持直接导出当前商品表修改单价、SKU、条形码、税率或状态后重新导入。优先按「商品ID」或「商品编码(SKU)」匹配，未填时按「商品名称 + 规格 + 计量单位」匹配更新或自动新增。<a href="/admin/products/export?template=1">下载导入模板 (.xlsx)</a></p>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">开始导入</button>
            </footer>
        </form>
    </div>
</div>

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
