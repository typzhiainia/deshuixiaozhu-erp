@php
$supplierTabs = [
    'entities' => '结算主体',
    'sites' => '收货点',
    'prices' => '单位合同价',
    'batches' => '批次追溯',
    'logs' => '操作日志',
];
@endphp
<div data-pjax-zone="supplier">
<div class="page-head">
    <div>
        <h1>合同与追溯</h1>
        <p>维护结算主体、收货点、单位合同价，并按批次号追溯配送记录。</p>
    </div>
    <div class="page-head-actions">
        @if($activeTab === 'entities')
            <button type="button" class="primary" data-drawer-open="drawer-new-entity">+ 新增结算主体</button>
        @elseif($activeTab === 'sites' && $units->isNotEmpty())
            <button type="button" class="primary" data-drawer-open="drawer-site" data-drawer-title="新增收货点" data-drawer-reset>+ 新增收货点</button>
        @elseif($activeTab === 'prices')
            @if($selectedUnit)
                <a class="button" href="/admin/supplier/prices/quote?unit_id={{ $selectedUnit }}" target="_blank">打印专属报价单</a>
            @endif
            <a class="button" href="/admin/supplier/prices/export{{ $selectedUnit ? '?unit_id='.$selectedUnit : '' }}">导出合同价</a>
            <button type="button" class="button" data-drawer-open="drawer-import-prices">批量导入</button>
            @if($units->isNotEmpty() && $products->isNotEmpty())
                <button type="button" class="primary" data-drawer-open="drawer-new-price">+ 维护合同价</button>
            @endif
        @endif
    </div>
</div>

<nav class="supplier-tabs" aria-label="供货管理模块">
    @foreach($supplierTabs as $key => $label)
        <a href="/admin/supplier?tab={{ $key }}" data-pjax @if($activeTab === $key) aria-current="page" @endif>
            <span>{{ $label }}</span>
            <small>{{ $tabCounts[$key] ?? 0 }}</small>
        </a>
    @endforeach
</nav>

@if($activeTab === 'entities')
<section class="panel">
    <header class="settings-panel-head">
        <h2>已建结算主体</h2>
        <span class="muted" style="font-size:13px">共 {{ $entities->count() }} 个结算抬头，支持多个下单单位合并对账</span>
    </header>
    @if($entities->isNotEmpty())
        <div class="entity-chips">
            @foreach($entities as $entity)
                @php $boundCount = $units->where('billing_entity_id', $entity->id)->count(); @endphp
                <div class="entity-chip">
                    <span class="entity-chip-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18"/><path d="M5 21V8.5L12 4l7 4.5V21"/><path d="M9.5 21v-4.5h5V21"/></svg></span>
                    <div>
                        <strong>{{ $entity->name }}</strong>
                        <small>已关联 {{ $boundCount }} 家下单单位</small>
                    </div>
                </div>
            @endforeach
        </div>
    @else
        <div class="empty-state">
            <strong>暂无结算主体</strong>
            <p>当多家门店或下属单位需要统一开票、合并月结时，可先新增结算主体再设置归属。</p>
            <button type="button" class="primary" data-drawer-open="drawer-new-entity">+ 新增结算主体</button>
        </div>
    @endif
</section>

<section class="panel">
    <header class="settings-panel-head">
        <h2>客户单位结算归属</h2>
        <span class="muted" style="font-size:13px">修改归属后仅对后续新提交订单生效</span>
    </header>
    <div class="table-wrap"><table>
        <thead><tr><th>下单单位</th><th>当前结算方式</th><th>联系人</th><th>操作</th></tr></thead>
        <tbody>
        @forelse($units as $unit)
            @php $entityName = $entities->firstWhere('id', $unit->billing_entity_id)?->name; @endphp
            <tr>
                <td><strong>{{ $unit->name }}</strong></td>
                <td>
                    @if($entityName)
                        <span class="tag delivered">{{ $entityName }}</span>
                    @else
                        <span class="tag neutral">单位独立结算</span>
                    @endif
                </td>
                <td class="muted">{{ $unit->contact ?? '—' }} {{ $unit->phone ?? '' }}</td>
                <td>
                    <button type="button" class="row-action-btn"
                        data-drawer-open="drawer-assign-entity"
                        data-drawer-title="调整结算归属 · {{ $unit->name }}"
                        data-drawer-fill="{{ json_encode(['unit_id' => $unit->id, 'billing_entity_id' => $unit->billing_entity_id ?? ''], JSON_UNESCAPED_UNICODE) }}">调整归属</button>
                </td>
            </tr>
        @empty
            <tr><td colspan="4" class="empty">暂无客户单位。</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>

<div class="ui-drawer" id="drawer-new-entity" @if($errors->has('name')) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-new-entity-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-new-entity-title">新增结算主体</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form class="ui-drawer-body" method="post" action="/admin/supplier/entities">@csrf
            <label>结算抬头名称
                <input name="name" maxlength="120" required value="{{ old('name') }}" placeholder="如：某某集团财务结算中心">
                <small>用于合并对账单和统一开票抬头。</small>
            </label>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">确认新增</button>
            </footer>
        </form>
    </div>
</div>

@if($units->isNotEmpty())
<div class="ui-drawer" id="drawer-assign-entity" @if($errors->hasAny(['unit_id','billing_entity_id'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-assign-entity-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-assign-entity-title">调整结算归属</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form class="ui-drawer-body" method="post" action="/admin/supplier/assign">@csrf
            <label>下单单位
                <select name="unit_id" required>
                    @foreach($units as $unit)
                        <option value="{{ $unit->id }}" @selected((string) old('unit_id') === (string) $unit->id)>{{ $unit->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>后续订单结算主体
                <select name="billing_entity_id">
                    <option value="">单位独立结算</option>
                    @foreach($entities as $entity)<option value="{{ $entity->id }}" @selected((string) old('billing_entity_id') === (string) $entity->id)>{{ $entity->name }}</option>@endforeach
                </select>
                <small>变更后不影响历史已下单记录，仅适用于后续新订单。</small>
            </label>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">保存归属</button>
            </footer>
        </form>
    </div>
</div>
@endif

@elseif($activeTab === 'sites')
<section class="panel">
    <header class="settings-panel-head">
        <h2>收货点列表</h2>
        <span class="muted" style="font-size:13px">共 {{ $sites->count() }} 个收货点</span>
    </header>
    <div class="table-wrap"><table>
        <thead><tr><th>客户单位</th><th>收货点名称</th><th>联系人与电话</th><th>详细地址</th><th>状态</th><th>操作</th></tr></thead>
        <tbody>
        @forelse($sites as $site)
            <tr>
                <td><strong>{{ $site->unit_name }}</strong></td>
                <td>{{ $site->name }}</td>
                <td>{{ $site->contact }} <span class="muted">{{ $site->phone }}</span></td>
                <td style="white-space:normal;min-width:180px">{{ $site->address }}</td>
                <td><span class="tag {{ $site->active ? 'delivered' : 'cancelled' }}">{{ $site->active ? '已启用' : '已停用' }}</span></td>
                <td>
                    <button type="button" class="row-action-btn"
                        data-drawer-open="drawer-site"
                        data-drawer-title="编辑收货点 · {{ $site->unit_name }}"
                        data-drawer-fill="{{ json_encode(['id' => $site->id, 'unit_id' => $site->unit_id, 'name' => $site->name, 'contact' => $site->contact, 'phone' => $site->phone, 'address' => $site->address, 'active' => $site->active ? '1' : '0'], JSON_UNESCAPED_UNICODE) }}">编辑</button>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">暂无收货点，点击右上角「新增收货点」添加。</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>

@if($units->isNotEmpty())
<div class="ui-drawer" id="drawer-site" @if($errors->hasAny(['unit_id','name','contact','phone','address','active'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-site-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-site-title">新增收货点</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form class="ui-drawer-body" method="post" action="/admin/supplier/sites">@csrf
            <input type="hidden" name="id" value="{{ old('id') }}">
            <label>所属客户单位
                <select name="unit_id" required>
                    @foreach($units as $unit)<option value="{{ $unit->id }}" @selected((string) old('unit_id') === (string) $unit->id)>{{ $unit->name }}</option>@endforeach
                </select>
            </label>
            <label>收货点名称<input name="name" maxlength="100" required value="{{ old('name') }}" placeholder="如：东区总仓 / 二食堂后厨"></label>
            <label>联系人<input name="contact" maxlength="60" required value="{{ old('contact') }}"></label>
            <label>联系电话<input name="phone" maxlength="40" required value="{{ old('phone') }}"></label>
            <label>详细收货地址<input name="address" maxlength="220" required value="{{ old('address') }}"></label>
            <label>状态
                <select name="active">
                    <option value="1" @selected((string) old('active', '1') === '1')>启用</option>
                    <option value="0" @selected((string) old('active') === '0')>停用</option>
                </select>
            </label>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">保存收货点</button>
            </footer>
        </form>
    </div>
</div>
@endif

@elseif($activeTab === 'prices')
<section class="panel">
    <form class="filter" method="get" action="/admin/supplier" data-pjax-form>
        <input type="hidden" name="tab" value="prices">
        <label>按客户单位筛选
            <select name="unit_id">
                <option value="">全部单位</option>
                @foreach($units as $unit)<option value="{{ $unit->id }}" @selected($selectedUnit === (int)$unit->id)>{{ $unit->name }}</option>@endforeach
            </select>
        </label>
        <button class="primary">筛选</button>
        @if($selectedUnit)<a href="/admin/supplier?tab=prices" data-pjax>重置</a>@endif
        <span class="muted" style="margin-left:auto;font-size:12.5px">按送货日期选取最新生效合同价，下单时自动锁定</span>
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>客户单位</th><th>商品名称</th><th>规格 / 单位</th><th>生效日期</th><th>合同单价</th></tr></thead>
        <tbody>@forelse($prices as $price)
            <tr>
                <td><strong>{{ $price->unit_name }}</strong></td>
                <td>{{ $price->product_name }}</td>
                <td class="muted">{{ $price->spec }} / {{ $price->measure }}</td>
                <td>{{ $price->effective_on }}</td>
                <td><strong>{{ \App\Services\Billing::show($price->price_cents) }}</strong></td>
            </tr>
        @empty<tr><td colspan="5" class="empty">暂无合同价记录。</td></tr>@endforelse</tbody>
    </table></div>
    @include('pagination',['pager'=>$prices])
</section>

@if($units->isNotEmpty() && $products->isNotEmpty())
<div class="ui-drawer" id="drawer-new-price" @if($errors->hasAny(['unit_id','product_id','effective_on','price','reason'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-new-price-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-new-price-title">维护单位合同价</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form class="ui-drawer-body" method="post" action="/admin/supplier/prices">@csrf
            <label>客户单位
                <select name="unit_id" required>
                    @foreach($units as $unit)<option value="{{ $unit->id }}" @selected((string) old('unit_id', $selectedUnit) === (string) $unit->id)>{{ $unit->name }}</option>@endforeach
                </select>
            </label>
            <label>商品
                <select name="product_id" required>
                    @foreach($products as $product)<option value="{{ $product->id }}" @selected((string) old('product_id') === (string) $product->id)>{{ $product->name }} · {{ $product->spec }} · {{ $product->measure }}</option>@endforeach
                </select>
            </label>
            <label>生效日期<input name="effective_on" type="date" value="{{ old('effective_on', now()->toDateString()) }}" required></label>
            <label>每计量单位单价（元）<input name="price" type="number" min="0" max="999999.99" step="0.01" value="{{ old('price') }}" required placeholder="0.00"></label>
            <label>维护原因<input name="reason" maxlength="200" value="{{ old('reason') }}" required placeholder="如：季度协议调价"></label>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">保存合同价</button>
            </footer>
        </form>
    </div>
</div>
@endif

<div class="ui-drawer" id="drawer-import-prices" @if(!$errors->has('file')) hidden @endif data-open="{{ $errors->has('file') ? 'true' : 'false' }}" role="dialog" aria-modal="true" aria-labelledby="drawer-import-prices-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-import-prices-title">批量导入合同价</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form class="ui-drawer-body" method="post" action="/admin/supplier/prices/import" enctype="multipart/form-data">@csrf
            <p class="muted" style="font-size:13px;margin:0">模板已列出全部在售商品及基础价，填写「合同单价（元）」列即可（留空行自动跳过）。<a href="/admin/supplier/prices/export?template=1{{ $selectedUnit ? '&unit_id='.$selectedUnit : '' }}">下载报价模板 (.xlsx)</a></p>
            <label>默认单位（表内未填单位时使用）
                <select name="unit_id"><option value="">按表格内单位名称匹配</option>
                    @foreach($units as $unit)<option value="{{ $unit->id }}" @selected(old('unit_id', $selectedUnit) == $unit->id)>{{ $unit->name }}</option>@endforeach
                </select>
            </label>
            <label>默认生效日期（表内未填日期时使用）<input name="effective_on" type="date" value="{{ old('effective_on', now()->toDateString()) }}"></label>
            <label>维护原因<input name="reason" maxlength="200" required value="{{ old('reason', '批量调整合同报价') }}"></label>
            <label>选择表格文件（.xlsx 或 .csv）<input type="file" name="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required></label>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">开始导入</button>
            </footer>
        </form>
    </div>
</div>

@elseif($activeTab === 'batches')
@php
    $expiryFilter = $expiryFilter ?? '';
    $expiringCount = $expiringCount ?? 0;
    $expiredCount = $expiredCount ?? 0;
    $todayDate = today()->toDateString();
    $soonDate = today()->addDays(30)->toDateString();
@endphp
<section class="panel">
    @if($expiringCount > 0 || $expiredCount > 0)
        <p class="stock-warning-banner" style="margin-bottom:12px">
            效期提醒：
            @if($expiringCount > 0)<a href="/admin/supplier?tab=batches&expiry=expiring" data-pjax><strong>{{ $expiringCount }} 个批次将在 30 天内到期</strong></a>@endif
            @if($expiringCount > 0 && $expiredCount > 0) · @endif
            @if($expiredCount > 0)<a href="/admin/supplier?tab=batches&expiry=expired" data-pjax><strong>{{ $expiredCount }} 个批次已过有效期</strong></a>@endif
        </p>
    @endif
    <form class="filter" method="get" action="/admin/supplier" data-pjax-form>
        <input type="hidden" name="tab" value="batches">
        <label>按批次号追溯<input type="search" name="lot" maxlength="80" value="{{ $lot }}" placeholder="输入完整批次号"></label>
        <label>效期状态<select name="expiry">
            <option value="">全部批次</option>
            <option value="expiring" @selected($expiryFilter === 'expiring')>30天内临期（{{ $expiringCount }}）</option>
            <option value="expired" @selected($expiryFilter === 'expired')>已过有效期（{{ $expiredCount }}）</option>
        </select></label>
        <button class="primary">查询</button>
        @if($lot || $expiryFilter)<a href="/admin/supplier?tab=batches" data-pjax>重置</a>@endif
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>批次号</th><th>商品</th><th>配送单位</th><th>送货日期</th><th>数量</th><th>有效期至</th><th>订单号</th><th>凭证</th></tr></thead>
        <tbody>@forelse($batches as $batch)
            @php
                $isExpired = $batch->expires_on && $batch->expires_on < $todayDate;
                $isExpiring = $batch->expires_on && !$isExpired && $batch->expires_on <= $soonDate;
            @endphp
            <tr>
                <td><code>{{ $batch->lot }}</code></td>
                <td><strong>{{ $batch->name }}</strong></td>
                <td>{{ $batch->unit_name }}</td>
                <td>{{ $batch->delivery_date }}</td>
                <td>{{ \App\Services\Quantity::show($batch->quantity) }} {{ $batch->measure }}</td>
                <td @class(['muted' => !$isExpired && !$isExpiring, 'stock-warning' => $isExpired || $isExpiring])>
                    {{ $batch->expires_on ?: '长期 / 不限' }}
                    @if($isExpired) <span class="tag cancelled">已过期</span>@elseif($isExpiring) <span class="tag submitted">临期</span>@endif
                </td>
                <td><a href="/orders/{{ $batch->order_id }}">{{ $batch->number }}</a></td>
                <td>@if($batch->document_path)<a href="/admin/supplier/batches/{{ $batch->id }}/document">下载</a>@else<span class="muted">—</span>@endif</td>
            </tr>
        @empty<tr><td colspan="8" class="empty">没有匹配的配送批次。</td></tr>@endforelse</tbody>
    </table></div>
    @include('pagination',['pager'=>$batches])
</section>

@elseif($activeTab === 'logs')
<section class="panel">
    <form method="get" class="filter" action="/admin/supplier" data-pjax-form>
        <input type="hidden" name="tab" value="logs">
        <label>操作人<input name="actor" maxlength="80" placeholder="姓名或账号" value="{{ request('actor') }}"></label>
        <label>业务对象<input name="target" maxlength="120" placeholder="订单号、收款编号等" value="{{ request('target') }}"></label>
        <button class="primary">查询</button>
        @if(request('actor') || request('target'))<a href="/admin/supplier?tab=logs" data-pjax>清空筛选</a>@endif
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>时间</th><th>操作人</th><th>操作动作</th><th>业务对象</th><th>变更详情</th></tr></thead>
        <tbody>@forelse($logs as $entry)
            @php $prettyJson = json_encode(json_decode($entry->changes), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT); @endphp
            <tr>
                <td class="muted">{{ $entry->created_at }}</td>
                <td>{{ $entry->actor }} <small class="muted">({{ $entry->username }})</small></td>
                <td><span class="tag neutral">{{ $entry->action }}</span></td>
                <td><strong>{{ $entry->target }}</strong></td>
                <td>
                    <button type="button" class="row-action-btn"
                        data-drawer-open="drawer-log-detail"
                        data-drawer-title="{{ $entry->action }} · {{ $entry->target }}"
                        data-drawer-meta="{{ $entry->created_at }} · 操作人：{{ $entry->actor }}（{{ $entry->username }}）"
                        data-drawer-json="{{ $prettyJson }}">查看详情</button>
                </td>
            </tr>
        @empty<tr><td colspan="5" class="empty">暂无操作记录。</td></tr>@endforelse</tbody>
    </table></div>
    @include('pagination',['pager'=>$logs])
</section>

<div class="ui-drawer" id="drawer-log-detail" hidden role="dialog" aria-modal="true" aria-labelledby="drawer-log-detail-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-log-detail-title">操作日志详情</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <div class="ui-drawer-body">
            <p class="muted" style="font-size:13px;margin:0" data-drawer-meta-target></p>
            <pre class="log-content log-content-full" data-drawer-json-target></pre>
            <footer class="ui-drawer-foot">
                <button type="button" class="primary" data-drawer-close>关闭</button>
            </footer>
        </div>
    </div>
</div>
@endif
</div>
