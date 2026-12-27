@php
use App\Services\Billing;
use App\Services\Quantity;
$canEdit = auth()->user()?->role === 'admin';
$activeWhs = $warehouses->where('active', true);
@endphp
<div class="page-head">
    <div>
        <h1>仓库调拨</h1>
        <p>管理总仓、分仓、冷库与不良品仓；仓间调拨按调出仓移动加权均价等额转移成本，不虚增毛利与损耗。</p>
    </div>
    <div class="page-head-actions">
        @if($canEdit)
            <button type="button" class="button" data-drawer-open="drawer-warehouse" data-drawer-title="新增仓库">+ 新增仓库</button>
            <button type="button" class="primary" data-drawer-open="drawer-transfer" data-drawer-title="新建仓间调拨单">+ 新建调拨单</button>
        @endif
    </div>
</div>

<section class="saas-kpi-grid" aria-label="仓库总览">
    <div class="saas-kpi-card">
        <span>启用仓库</span>
        <strong>{{ $activeWarehouses }}</strong>
        <small>总计 {{ $warehouses->count() }} 个仓库</small>
    </div>
    <div class="saas-kpi-card">
        <span>全仓总库存价值</span>
        <strong>{{ Billing::show($totalStockValue) }}</strong>
        <small>按各仓结存实时汇总</small>
    </div>
    <div class="saas-kpi-card is-accent">
        <span>有效调拨单</span>
        <strong>{{ $totalTransfers }}</strong>
        <small>支持作废反向冲回</small>
    </div>
</section>

<section class="panel table-card">
    <div class="panel-head"><h2>仓库档案</h2></div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>编码</th><th>仓库名称</th><th>地址</th><th>在库 SKU</th><th class="num">库存价值</th><th>状态</th>@if($canEdit)<th>操作</th>@endif</tr>
            </thead>
            <tbody>
                @foreach($warehouses as $wh)
                @php
                    $st = $whStats[$wh->id] ?? ['skus' => 0, 'value_cents' => 0];
                @endphp
                <tr>
                    <td>{{ $wh->code ?: '—' }}</td>
                    <td><strong>{{ $wh->name }}</strong>@if($wh->is_default) <span class="tag delivered">默认主仓</span>@endif</td>
                    <td>{{ $wh->address ?: '—' }}</td>
                    <td>{{ $st['skus'] }}</td>
                    <td class="num">{{ Billing::show($st['value_cents']) }}</td>
                    <td><span @class(['tag', 'delivered' => $wh->active, 'cancelled' => !$wh->active])>{{ $wh->active ? '启用' : '停用' }}</span></td>
                    @if($canEdit)
                    <td>
                        <div class="row-actions">
                            <a href="/admin/inventory?warehouse={{ $wh->id }}" class="button">查库存</a>
                            <button type="button" class="button"
                                    data-drawer-open="drawer-wh-edit-{{ $wh->id }}"
                                    data-drawer-title="编辑仓库 · {{ $wh->name }}">编辑</button>
                        </div>
                    </td>
                    @endif
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>

<section class="panel table-card" id="transfers">
    <div class="panel-head"><h2>调拨单记录</h2></div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>调拨单号</th><th>日期</th><th>调出 → 调入</th><th>明细与转移成本</th><th>经办人</th><th>状态</th>@if($canEdit)<th>操作</th>@endif</tr>
            </thead>
            <tbody>
                @forelse($transfers as $tr)
                @php $lines = $transferLines->get($tr->id, collect()); @endphp
                <tr>
                    <td><strong>{{ $tr->number }}</strong>@if($tr->note)<div class="muted">{{ $tr->note }}</div>@endif</td>
                    <td>{{ $tr->occurred_on }}</td>
                    <td>{{ $tr->from_name }} → {{ $tr->to_name }}</td>
                    <td>
                        @foreach($lines as $l)
                            <div>{{ $l->name }} × {{ Quantity::show($l->quantity) }}{{ $l->measure }}（{{ Billing::show($l->cost_cents) }}）</div>
                        @endforeach
                    </td>
                    <td>{{ $tr->actor }}</td>
                    <td>
                        @if($tr->voided_at)
                            <span class="tag cancelled">已作废</span>
                            <div class="muted">{{ $tr->void_reason }}</div>
                        @else
                            <span class="tag delivered">已完成</span>
                        @endif
                    </td>
                    @if($canEdit)
                    <td>
                        @if(!$tr->voided_at)
                        <form method="post" action="/admin/warehouses/transfers/{{ $tr->id }}/void" class="inline-void-form" data-confirm="确认作废该调拨单并冲回双方仓库库存？">
                            @csrf
                            <input type="text" name="reason" placeholder="作废原因" required maxlength="200">
                            <button class="button danger">作废</button>
                        </form>
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                    @endif
                </tr>
                @empty
                <tr><td colspan="{{ $canEdit ? 7 : 6 }}" class="empty-cell">暂无调拨记录。</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('pagination', ['pager' => $transfers])
</section>

@if($canEdit)
<div class="ui-drawer" id="drawer-warehouse" hidden>
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="drawer-wh-title">
        <div class="ui-drawer-head">
            <h2 id="drawer-wh-title">新增仓库</h2>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </div>
        <form method="post" action="/admin/warehouses" class="ui-drawer-body stack">
            @csrf
            <label>仓库名称<input name="name" required maxlength="60" value="{{ old('name') }}" placeholder="如：城北冷库、二号分仓、不良品仓"></label>
            <label>仓库编码<input name="code" maxlength="30" value="{{ old('code') }}" placeholder="选填，如：COLD-01"></label>
            <label>地址<input name="address" maxlength="200" value="{{ old('address') }}" placeholder="选填"></label>
            <input type="hidden" name="active" value="1">
            <div class="ui-drawer-foot"><button type="button" class="button" data-drawer-close>取消</button><button class="primary">保存仓库</button></div>
        </form>
    </div>
</div>

@foreach($warehouses as $wh)
<div class="ui-drawer" id="drawer-wh-edit-{{ $wh->id }}" hidden>
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel" role="dialog" aria-modal="true">
        <div class="ui-drawer-head">
            <h2>编辑仓库 · {{ $wh->name }}</h2>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </div>
        <form method="post" action="/admin/warehouses/{{ $wh->id }}" class="ui-drawer-body stack">
            @csrf
            <label>仓库名称<input name="name" required maxlength="60" value="{{ $wh->name }}"></label>
            <label>仓库编码<input name="code" maxlength="30" value="{{ $wh->code }}"></label>
            <label>地址<input name="address" maxlength="200" value="{{ $wh->address }}"></label>
            <label>状态<select name="active">
                <option value="1" @selected($wh->active)>启用</option>
                <option value="0" @selected(!$wh->active) @disabled($wh->is_default)>停用</option>
            </select></label>
            <div class="ui-drawer-foot"><button type="button" class="button" data-drawer-close>取消</button><button class="primary">保存修改</button></div>
        </form>
    </div>
</div>
@endforeach

<div class="ui-drawer" id="drawer-transfer" hidden>
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="drawer-transfer-title">
        <div class="ui-drawer-head">
            <h2 id="drawer-transfer-title">新建仓间调拨单</h2>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </div>
        <form method="post" action="/admin/warehouses/transfers" class="ui-drawer-body stack">
            @csrf
            <input type="hidden" name="token" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="grid-2">
                <label>调出仓库<select name="from_warehouse_id" required>
                    @foreach($activeWhs as $wh)<option value="{{ $wh->id }}">{{ $wh->name }}</option>@endforeach
                </select></label>
                <label>调入仓库<select name="to_warehouse_id" required>
                    @foreach($activeWhs as $wh)<option value="{{ $wh->id }}" @selected($loop->index === 1)>{{ $wh->name }}</option>@endforeach
                </select></label>
            </div>
            <label>调拨日期<input type="date" name="occurred_on" required value="{{ now()->toDateString() }}"></label>
            <div id="transfer-lines" class="stack">
                <div class="grid-2 transfer-line">
                    <label>商品<select name="items[0][product_id]" required>
                        @foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }} · {{ $p->spec }} / {{ $p->measure }}</option>@endforeach
                    </select></label>
                    <label>数量<input type="number" name="items[0][quantity]" step="0.01" min="0.01" max="999999.99" required placeholder="0.00"></label>
                </div>
            </div>
            <button type="button" class="button" id="add-transfer-line">+ 添加商品行</button>
            <label>备注<input name="note" maxlength="200" placeholder="选填，如：门店补货 / 退货隔离"></label>
            <div class="ui-drawer-foot"><button type="button" class="button" data-drawer-close>取消</button><button class="primary">确认调拨</button></div>
        </form>
    </div>
</div>
<script>
(function () {
    const btn = document.getElementById('add-transfer-line');
    const wrap = document.getElementById('transfer-lines');
    if (!btn || !wrap) return;
    btn.addEventListener('click', () => {
        const idx = wrap.querySelectorAll('.transfer-line').length;
        const first = wrap.querySelector('.transfer-line');
        const clone = first.cloneNode(true);
        clone.querySelector('select').name = `items[${idx}][product_id]`;
        const input = clone.querySelector('input');
        input.name = `items[${idx}][quantity]`;
        input.value = '';
        wrap.appendChild(clone);
    });
})();
</script>
@endif
