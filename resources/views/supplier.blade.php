@php
$supplierTabs = [
    'entities' => '结算主体',
    'sites' => '收货点',
    'prices' => '单位合同价',
    'batches' => '批次追溯',
    'logs' => '操作日志',
];
@endphp
<div class="page-head"><div><h1>供货管理</h1><p>维护结算主体、收货点、单位合同价，并按批次号追溯配送记录。</p></div></div>
<nav class="supplier-tabs" aria-label="供货管理模块">
    @foreach($supplierTabs as $key => $label)
        <a href="/admin/supplier?tab={{ $key }}" @if($activeTab === $key) aria-current="page" @endif>
            <span>{{ $label }}</span>
            <small>{{ $tabCounts[$key] ?? 0 }}</small>
        </a>
    @endforeach
</nav>

@if($activeTab === 'entities')
<section class="panel">
    <h2>结算主体</h2>
    <form class="filter" method="post" action="/admin/supplier/entities">@csrf
        <label>结算抬头<input name="name" maxlength="120" required></label><button class="primary">新增主体</button>
    </form>
    @if($units->isNotEmpty())
    <form class="form-grid" method="post" action="/admin/supplier/assign">@csrf
        <label>下单单位<select name="unit_id" required>
            @foreach($units as $unit)
                <option value="{{ $unit->id }}">{{ $unit->name }}（{{ $entities->firstWhere('id',$unit->billing_entity_id)?->name ?? '独立结算' }}）</option>
            @endforeach
        </select></label>
        <label>后续订单结算主体<select name="billing_entity_id">
            <option value="">单位独立结算</option>
            @foreach($entities as $entity)<option value="{{ $entity->id }}">{{ $entity->name }}</option>@endforeach
        </select></label>
        <div class="end"><button class="button">保存归属</button></div>
    </form>
    @endif
</section>
@elseif($activeTab === 'sites')
<section class="panel">
    <h2>收货点</h2>
    @if($units->isNotEmpty())
        <details class="settings-create"><summary>新增收货点</summary>@include('site-form',['site'=>null])</details>
    @endif
    @forelse($sites as $site)
        <details class="settings-entry"><summary><span><strong>{{ $site->unit_name }} · {{ $site->name }}</strong><small>{{ $site->contact }} · {{ $site->phone }} · {{ $site->address }}</small></span>
            <span class="tag {{ $site->active ? 'delivered' : 'cancelled' }}">{{ $site->active ? '已启用' : '已停用' }}</span>
            <span class="settings-edit">编辑</span></summary>
            @include('site-form',['site'=>$site])
        </details>
    @empty
        <p class="empty">暂无收货点。</p>
    @endforelse
</section>
@elseif($activeTab === 'prices')
<section class="panel">
    <header class="settings-panel-head">
        <h2>单位合同价</h2>
        <div class="settings-panel-actions">
            <a class="button" href="/admin/supplier/prices/export{{ $selectedUnit ? '?unit_id='.$selectedUnit : '' }}">导出合同价</a>
            <a class="button" href="#import-prices" data-open-details="import-prices">批量导入</a>
        </div>
    </header>
    <p>按送货日期选取已生效的最新合同价，同一单位、商品和生效日可更正。订单提交时锁定单价。</p>
    <form class="filter" method="get" action="/admin/supplier" style="margin:12px 0">
        <input type="hidden" name="tab" value="prices">
        <label>筛选单位<select name="unit_id"><option value="">全部单位</option>
            @foreach($units as $unit)<option value="{{ $unit->id }}" @selected($selectedUnit === (int)$unit->id)>{{ $unit->name }}</option>@endforeach
        </select></label>
        <button class="primary">筛选</button>
        @if($selectedUnit)<a href="/admin/supplier?tab=prices">重置</a>@endif
    </form>
    <details id="import-prices" class="settings-create" @if($errors->has('file')) open @endif>
        <summary>批量导入合同价（Excel / CSV）</summary>
        <form class="form-grid" method="post" action="/admin/supplier/prices/import" enctype="multipart/form-data">@csrf
            <label>默认单位（表内未填单位时使用）<select name="unit_id"><option value="">按表格内单位名称匹配</option>
                @foreach($units as $unit)<option value="{{ $unit->id }}" @selected(old('unit_id', $selectedUnit) == $unit->id)>{{ $unit->name }}</option>@endforeach
            </select></label>
            <label>默认生效日期（表内未填日期时使用）<input name="effective_on" type="date" value="{{ old('effective_on', now()->toDateString()) }}"></label>
            <label>维护原因<input name="reason" maxlength="200" required value="{{ old('reason', '批量调整合同报价') }}"></label>
            <label>选择表格文件（.xlsx 或 .csv）<input type="file" name="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required></label>
            <div class="span">
                <p class="muted" style="margin:0 0 10px">模板已列出全部在售商品及基础价，只需在「合同单价（元）」列填写要设价的商品即可（留空行自动跳过）。<a href="/admin/supplier/prices/export?template=1{{ $selectedUnit ? '&unit_id='.$selectedUnit : '' }}">下载报价模板 (.xlsx)</a></p>
                <button class="primary">开始导入</button>
            </div>
        </form>
    </details>
    @if($units->isNotEmpty() && $products->isNotEmpty())
    <form class="form-grid" method="post" action="/admin/supplier/prices" style="margin:12px 0 16px">@csrf
        <label>单位<select name="unit_id" required>@foreach($units as $unit)<option value="{{ $unit->id }}" @selected($selectedUnit === (int)$unit->id)>{{ $unit->name }}</option>@endforeach</select></label>
        <label>商品<select name="product_id" required>@foreach($products as $product)<option value="{{ $product->id }}">{{ $product->name }} · {{ $product->spec }} · {{ $product->measure }}</option>@endforeach</select></label>
        <label>生效日期<input name="effective_on" type="date" required></label>
        <label>每计量单位单价（元）<input name="price" type="number" min="0" max="999999.99" step="0.01" required></label>
        <label>维护原因<input name="reason" maxlength="200" required></label>
        <div class="end"><button class="primary">保存合同价</button></div>
    </form>
    @endif
    <div class="table-wrap"><table>
        <thead><tr><th>单位</th><th>商品</th><th>规格</th><th>生效日期</th><th>单价</th></tr></thead>
        <tbody>@forelse($prices as $price)
            <tr><td>{{ $price->unit_name }}</td><td>{{ $price->product_name }}</td><td>{{ $price->spec }} / {{ $price->measure }}</td><td>{{ $price->effective_on }}</td><td>{{ \App\Services\Billing::show($price->price_cents) }}</td></tr>
        @empty<tr><td colspan="5">暂无合同价。</td></tr>@endforelse</tbody>
    </table></div>
    @include('pagination',['pager'=>$prices])
</section>
@elseif($activeTab === 'batches')
<section class="panel">
    <h2>批次追溯</h2>
    <form class="filter" method="get" action="/admin/supplier">
        <input type="hidden" name="tab" value="batches">
        <label>批次号<input type="search" name="lot" maxlength="80" value="{{ $lot }}" placeholder="输入完整批次号"></label>
        <button class="primary">查询</button>
        @if($lot)<a href="/admin/supplier?tab=batches">重置</a>@endif
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>批次号</th><th>商品</th><th>配送单位</th><th>送货日期</th><th>数量</th><th>有效期至</th><th>订单号</th><th>凭证</th></tr></thead>
        <tbody>@forelse($batches as $batch)
            <tr><td>{{ $batch->lot }}</td><td>{{ $batch->name }}</td><td>{{ $batch->unit_name }}</td><td>{{ $batch->delivery_date }}</td>
                <td>{{ \App\Services\Quantity::show($batch->quantity) }} {{ $batch->measure }}</td><td>{{ $batch->expires_on ?: '长期 / 不限' }}</td>
                <td><a href="/orders/{{ $batch->order_id }}">{{ $batch->number }}</a></td>
                <td>@if($batch->document_path)<a href="/admin/supplier/batches/{{ $batch->id }}/document">下载</a>@else—@endif</td></tr>
        @empty<tr><td colspan="8">没有匹配的配送批次。</td></tr>@endforelse</tbody>
    </table></div>
    @include('pagination',['pager'=>$batches])
</section>
@elseif($activeTab === 'logs')
<section class="panel">
    <h2>操作日志</h2>
    <form method="get" class="filter" action="/admin/supplier">
        <input type="hidden" name="tab" value="logs">
        <label>操作人<input name="actor" maxlength="80" placeholder="姓名或账号" value="{{ request('actor') }}"></label>
        <label>业务对象<input name="target" maxlength="120" placeholder="订单号、收款编号等" value="{{ request('target') }}"></label>
        <button class="primary">查询</button><a href="/admin/supplier?tab=logs">清空筛选</a>
    </form>
    <div class="table-wrap"><table>
        <thead><tr><th>时间</th><th>操作人</th><th>操作</th><th>对象</th><th>内容</th></tr></thead>
        <tbody>@forelse($logs as $entry)
            <tr><td>{{ $entry->created_at }}</td><td>{{ $entry->actor }}（{{ $entry->username }}）</td><td>{{ $entry->action }}</td><td>{{ $entry->target }}</td>
                <td><details><summary>查看内容</summary><pre class="log-content">{{ json_encode(json_decode($entry->changes), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) }}</pre></details></td></tr>
        @empty<tr><td colspan="5">暂无操作记录。</td></tr>@endforelse</tbody>
    </table></div>
    @include('pagination',['pager'=>$logs])
</section>
@endif
