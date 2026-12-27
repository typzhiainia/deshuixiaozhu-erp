@php
use App\Services\Billing;
use App\Services\Quantity;
use App\Services\Inventory;
$shrinkage = $shrinkage ?? 0;
$netRevenue = $netRevenue ?? $revenue;
$taxAmount = $taxAmount ?? 0;
$totalTracked = $totalTracked ?? $stock->count();
$allStock = $allStock ?? $stock;
$lowStockCount = $lowStockCount ?? 0;
$onlyLowStock = $onlyLowStock ?? false;
$canEditStock = !auth()->check() || auth()->user()->role === 'admin';
$grossProfit = $netRevenue - $cost;
$netProfit = $grossProfit - $shrinkage;
$trackedProducts = $products->filter(fn ($p) => $allStock->has($p->id));
@endphp
<div data-pjax-zone="inventory">
<div class="page-head">
    <div>
        <h1>进销存</h1>
        <p>首次入库后，商品按实送数量自动出库；支持安全库存预警与可视化批量盘点平账。</p>
    </div>
    <div class="page-head-actions">
        <a class="button export-button" href="/admin/inventory/export?month={{ $month }}{{ $selected ? '&product='.$selected : '' }}{{ !empty($selectedWarehouse) ? '&warehouse='.$selectedWarehouse : '' }}">导出 Excel</a>
        @if($canEditStock && $trackedProducts->isNotEmpty())
            <button type="button" class="button"
                    data-drawer-open="drawer-stocktake"
                    data-drawer-title="库存批量盘点平账">库存盘点</button>
        @endif
        @if($canEditStock)
            <button type="button" class="primary"
                    data-drawer-open="drawer-stock"
                    data-drawer-title="登记入库、退货或库存调整">+ 登记出入库</button>
        @endif
    </div>
</div>

    <form class="filter toolbar-inline stock-filter" method="get" action="/admin/inventory" data-pjax-form>
        <label>月份<input type="month" name="month" required value="{{ $month }}"></label>
        @if(isset($warehouses) && $warehouses->count() > 1)
        <label>仓库<select name="warehouse"><option value="">全部仓库汇总</option>
        @foreach($warehouses as $wh)<option value="{{ $wh->id }}" @selected($wh->id==($selectedWarehouse ?? null))>{{ $wh->name }}{{ $wh->active ? '' : '（已停用）' }}</option>@endforeach
        </select></label>
        @endif
        <label>商品<select name="product"><option value="">全部商品</option>
        @foreach($products as $p)<option value="{{ $p->id }}" @selected($p->id==$selected)>{{ $p->name }} · {{ $p->spec }} / {{ $p->measure }}{{ $p->active ? '' : '（已下架）' }}</option>@endforeach
        </select></label>
        <label>库存预警<select name="low_stock">
            <option value="">全部结存</option>
            <option value="1" @selected($onlyLowStock)>仅看低于安全库存（{{ $lowStockCount }}）</option>
        </select></label>
        <button class="primary">查询</button>
        @if($selected || $onlyLowStock || !empty($selectedWarehouse))<a href="/admin/inventory?month={{ $month }}" data-pjax>重置</a>@endif
    </form>

    <section class="saas-kpi-grid" aria-label="库存与毛利">
        <div class="saas-kpi-card">
            <span>{{ $selected ? '所选商品库存价值' : '当前库存价值' }}</span>
            <strong>{{ Billing::show($stock->sum('balance_cents')) }}</strong>
            <small>已建账 {{ $totalTracked }} 种@if($lowStockCount > 0) · <a href="/admin/inventory?month={{ $month }}&low_stock=1" class="stock-warning" data-pjax>{{ $lowStockCount }} 种低于安全库存</a>@endif</small>
        </div>
        <div class="saas-kpi-card">
            <span>当月不含税销售额</span>
            <strong>{{ Billing::show($netRevenue) }}</strong>
            <small>含税 {{ Billing::show($revenue) }} · 税 {{ Billing::show($taxAmount) }}</small>
        </div>
        <div class="saas-kpi-card">
            <span>当月销售成本</span>
            <strong>{{ Billing::show($cost) }}</strong>
            <small>不含税出库成本</small>
        </div>
        <div class="saas-kpi-card">
            <span>当月库存净损耗</span>
            <strong>{{ Billing::show($shrinkage) }}</strong>
            <small>损耗＋盘亏−盘盈</small>
        </div>
        <div class="saas-kpi-card is-accent">
            <span>当月销售毛利</span>
            <strong>{{ Billing::show($grossProfit) }}</strong>
            <small>扣损耗后参考 {{ Billing::show($netProfit) }}</small>
        </div>
    </section>

    @if($missing)
        <p class="stock-warning-banner">提示：当月有 {{ $missing }} 行实送明细缺少售价或成本，已从销售额、销售成本和毛利中排除。</p>
    @endif

    <section class="panel">
        <header class="panel-head-row">
            <div>
                <h2>{{ $selected ? '当前结存 · 所选商品（全库共 '.$totalTracked.' 种已建账）' : '当前结存 · '.$totalTracked.' 种已建账' }}</h2>
                <p class="panel-sub">点击商品名称可聚焦查看该商品的月度库存流水与移动均价。</p>
            </div>
            @if($lowStockCount > 0)
                <a class="button" href="/admin/summary">查看采购补货缺口 →</a>
            @endif
        </header>
        <div class="table-wrap"><table>
            <thead><tr><th>商品</th><th>规格</th><th>可用库存</th><th>安全库存</th><th>移动均价</th><th>库存价值</th></tr></thead>
            <tbody>
            @php $visibleStockRows = 0; @endphp
            @foreach($products as $p)
                @continue($selected && $p->id!=$selected)
                @php
                    $row = $stock->get($p->id);
                    $bal = (int) ($row->balance ?? 0);
                    $safety = (int) ($p->safety_stock ?? 0);
                    $isLow = $p->active && $safety > 0 && $bal < $safety;
                @endphp
                @continue($onlyLowStock && !$isLow)
                @continue(!$selected && !$onlyLowStock && !$p->active && (!$row || !$row->balance))
                @php $visibleStockRows++; @endphp
                <tr>
                    <td>
                        <a href="/admin/inventory?month={{ $month }}&product={{ $p->id }}" data-pjax><strong>{{ $p->name }}</strong></a>
                        @if(!empty($p->sku)) <small class="muted">· {{ $p->sku }}</small>@endif
                        @if(!$p->active) <span class="tag cancelled">已下架</span>@endif
                        @if($isLow) <span class="tag submitted">低库存</span>@endif
                    </td>
                    <td>{{ $p->spec }}</td>
                    <td @class(['stock-warning'=>($row && !$row->balance) || $isLow])>{{ $row ? Quantity::show($row->balance).' '.$p->measure : '未建账' }}</td>
                    <td class="muted">{{ $safety > 0 ? Quantity::show($safety).' '.$p->measure : '—' }}</td>
                    <td>{{ $row?->balance ? Billing::show((int)round($row->balance_cents*100/$row->balance)).'/'.$p->measure : '—' }}</td>
                    <td><strong>{{ $row ? Billing::show($row->balance_cents) : '—' }}</strong></td>
                </tr>
            @endforeach
            @if($visibleStockRows === 0)<tr><td colspan="6">{{ $onlyLowStock ? '当前没有低于安全库存的商品。' : '请先在基础设置中添加商品。' }}</td></tr>@endif
            </tbody>
        </table></div>
    </section>

    <section class="panel">
        <header class="panel-head-row">
            <div>
                <h2>{{ $month }} 库存流水</h2>
                <p class="panel-sub">记录采购入库、销售出库、退货与盘点损益。</p>
            </div>
        </header>
        <div class="table-wrap"><table>
            <thead><tr><th>登记时间</th><th>仓库</th><th>业务</th><th>商品</th><th>数量变动</th><th>入库单价</th><th>价值变动</th><th>结存</th><th>来源</th><th>经办人</th><th>备注</th></tr></thead>
            <tbody>
            @forelse($history as $m)
                <tr>
                    <td>{{ $m->created_at }} · #{{ $m->id }}</td>
                    <td>{{ $m->warehouse_name ?? '主仓' }}</td>
                    <td><span class="tag {{ $m->quantity > 0 ? 'delivered' : 'submitted' }}">{{ Inventory::LABELS[$m->kind] ?? $m->kind }}</span></td>
                    <td>{{ $m->name }} · {{ $m->spec }}</td>
                    <td class="{{ $m->quantity>0?'stock-up':'stock-warning' }}"><strong>{{ $m->quantity>0?'+':'−' }}{{ Quantity::show(abs($m->quantity)) }} {{ $m->measure }}</strong></td>
                    <td>{{ $m->unit_cost_cents !== null ? Billing::show($m->unit_cost_cents).'/'.$m->measure : '—' }}</td>
                    <td>{{ Billing::show($m->value_cents) }}</td>
                    <td>{{ Quantity::show($m->balance) }}</td>
                    <td>@if($m->order_id)<a href="/orders/{{ $m->order_id }}">{{ $m->number }}</a>@else{{ $m->supplier ?? '—' }}@endif</td>
                    <td>{{ $m->actor }}</td>
                    <td class="muted">{{ $m->note ?: '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="11">所选月份暂无库存变动。</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @include('pagination',['pager'=>$history])
    </section>
</div>

@if($canEditStock)
<div class="ui-drawer" id="drawer-stock" @if($errors->hasAny(['kind','product_id','quantity','unit_cost','supplier_id']) || ($errors->has('note') && !$errors->has('counts'))) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-stock-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-stock-title">登记入库、退货或库存调整</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form class="ui-drawer-body" method="post" action="/admin/inventory" id="stock-entry">@csrf
            <input type="hidden" name="token" value="{{ old('token', Illuminate\Support\Str::uuid()) }}">
            <input type="hidden" name="filter_month" value="{{ $month }}">
            @if($selected)<input type="hidden" name="filter_product" value="{{ $selected }}">@endif
            @if(!empty($selectedWarehouse))<input type="hidden" name="filter_warehouse" value="{{ $selectedWarehouse }}">@endif
            <div class="ui-drawer-fields">
                @if(isset($warehouses) && $warehouses->where('active', true)->count() > 0)
                <label>仓库<select name="warehouse_id" required>
                    @foreach($warehouses->where('active', true) as $wh)<option value="{{ $wh->id }}" @selected(old('warehouse_id', $selectedWarehouse ?? null)==$wh->id)>{{ $wh->name }}</option>@endforeach
                </select></label>
                @endif
                <label>业务类型<select name="kind" required>
                    @foreach(Inventory::MANUAL as $key=>$label)<option value="{{ $key }}" @selected(old('kind','purchase')===$key)>{{ $label }}</option>@endforeach
                </select></label>
                <label>商品<select required name="product_id"><option value="">请选择商品</option>
                    @foreach($products as $p)<option value="{{ $p->id }}" data-inactive="{{ $p->active ? '0' : '1' }}" @selected(old('product_id',$selected)==$p->id)>{{ $p->name }} · {{ $p->spec }} / {{ $p->measure }}{{ $p->active ? '' : '（已下架）' }}</option>@endforeach
                </select></label>
                <label>数量<input name="quantity" type="number" step=".01" inputmode="decimal" required min=".01" max="999999.99" value="{{ old('quantity') }}" placeholder="0.00"></label>
                <label>入库单价（元，不含税）<input name="unit_cost" type="number" step=".01" inputmode="decimal" min="0" max="999999.99" value="{{ old('unit_cost') }}" placeholder="0.00"></label>
                <label>供应商<select name="supplier_id"><option value="">请选择供应商</option>
                    @foreach($suppliers as $s)<option value="{{ $s->id }}" @selected(old('supplier_id')==$s->id)>{{ $s->name }}</option>@endforeach
                </select></label>
                <label>单据号或原因<input name="note" maxlength="200" value="{{ old('note') }}" placeholder="退货、损耗、盘点时必填"></label>
                <p class="drawer-tip">期初只可登记一次。已下架商品禁止采购入库，仍可处理尾货退货或损耗。<a href="/admin/upstream-suppliers">管理供应商</a> · <a href="/admin/warehouses">仓库调拨</a> · <a href="/admin/processing">加工拆零</a></p>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">确认登记</button>
            </footer>
        </form>
    </div>
</div>

@if($trackedProducts->isNotEmpty())
<div class="ui-drawer" id="drawer-stocktake" @if($errors->has('counts')) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-stocktake-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel" style="width:min(640px,100vw)">
        <header class="ui-drawer-head">
            <h3 id="drawer-stocktake-title">库存批量盘点平账</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form class="ui-drawer-body" method="post" action="/admin/inventory/stocktake" data-stocktake-form>@csrf
            <input type="hidden" name="token" value="{{ old('token', Illuminate\Support\Str::uuid()) }}">
            <input type="hidden" name="filter_month" value="{{ $month }}">
            <div class="ui-drawer-fields">
                @if(isset($warehouses) && $warehouses->where('active', true)->count() > 0)
                <label>盘点仓库<select name="warehouse_id" required>
                    @foreach($warehouses->where('active', true) as $wh)<option value="{{ $wh->id }}" @selected(old('warehouse_id', $selectedWarehouse ?? null)==$wh->id)>{{ $wh->name }}</option>@endforeach
                </select></label>
                @endif
                <p class="drawer-tip">只需填写实物盘点数有变化（或需核对）的商品，留空表示不调整。系统将自动对比账面结存并按当前移动均价批量生成「盘盈入库」或「盘亏出库」流水。</p>
                <label>盘点单备注 / 盘点人说明
                    <input name="note" maxlength="200" required value="{{ old('note', now()->toDateString().' 仓库定期盘点') }}">
                </label>
                <div class="table-wrap" style="max-height:52vh;overflow:auto"><table>
                    <thead><tr><th>商品</th><th>账面结存</th><th style="width:150px">实盘数量</th></tr></thead>
                    <tbody>
                    @foreach($trackedProducts as $tp)
                        @php $tRow = $allStock->get($tp->id); @endphp
                        <tr>
                            <td><strong>{{ $tp->name }}</strong><br><small class="muted">{{ $tp->spec }} / {{ $tp->measure }}</small></td>
                            <td>{{ Quantity::show($tRow->balance) }} {{ $tp->measure }}</td>
                            <td>
                                <input class="small-input" type="number" name="counts[{{ $tp->id }}]" min="0" max="999999.99" step="0.01" inputmode="decimal" placeholder="{{ Quantity::show($tRow->balance) }}" value="{{ old('counts.'.$tp->id) }}" aria-label="{{ $tp->name }}实盘数量" data-stocktake-input data-book="{{ $tRow->balance }}">
                                <div class="stocktake-diff" data-stocktake-diff hidden></div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </div>
            <footer class="ui-drawer-foot">
                <span class="stocktake-live-summary" data-stocktake-summary>留空表示不调整</span>
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">提交盘点并自动平账</button>
            </footer>
        </form>
    </div>
</div>
@endif

<script>
(() => {
 function updateFields(form) {
   if (!form) return;
   const fields = form.elements;
   const kind = fields.kind.value;
   for (const [name, enabled] of Object.entries({
     unit_cost:['purchase','opening','gain'].includes(kind),
     supplier_id:['purchase','return'].includes(kind)
   })) {
     fields[name].disabled = !enabled;
     fields[name].required = enabled;
     fields[name].closest('label').hidden = !enabled;
   }
   for (const opt of fields.product_id.options) {
     if (opt.dataset.inactive === '1') {
       opt.disabled = kind === 'purchase';
     }
   }
   if (kind === 'purchase' && fields.product_id.selectedOptions[0]?.dataset.inactive === '1') {
     fields.product_id.value = '';
   }
   fields.note.required = !['purchase','opening'].includes(kind);
 }
 document.addEventListener('change', e => {
   const form = e.target.closest?.('#stock-entry');
   if (form && e.target.name === 'kind') updateFields(form);
 });
 updateFields(document.getElementById('stock-entry'));
})();
</script>
@endif
