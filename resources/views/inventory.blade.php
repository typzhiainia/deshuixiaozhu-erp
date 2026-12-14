@php
use App\Services\Billing;
use App\Services\Quantity;
use App\Services\Inventory;
$shrinkage = $shrinkage ?? 0;
$totalTracked = $totalTracked ?? $stock->count();
$canEditStock = !auth()->check() || auth()->user()->role === 'admin';
$netProfit = $revenue - $cost - $shrinkage;
@endphp
<style>
.stock-metrics{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px;margin:18px 0}
.stock-metrics div{padding:18px;background:white;border:1px solid var(--line);border-radius:12px;color:#52675b}
.stock-metrics div:last-child{background:#075d40;color:white}
.stock-metrics strong{display:block;margin-top:8px;font-size:clamp(18px,1.8vw,24px);overflow-wrap:anywhere;font-variant-numeric:tabular-nums}
.stock-form summary{font-weight:700;color:var(--brand);cursor:pointer}
.stock-form[open] summary{margin-bottom:18px}
.stock-form [hidden]{display:none}
.stock-warning{color:#964700}
.stock-up{color:#076943}
.stock-form select,.stock-filter select{max-width:100%;min-width:0}
@media(max-width:1024px){.stock-metrics{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}.stock-metrics div{padding:12px}.stock-filter label{max-width:100%}.stock-form .form-grid{grid-template-columns:minmax(0,1fr)}}
</style>
<div class="page-head">
    <div><h1>进销存</h1><p>首次入库后，商品按实送数量自动出库。未建账商品仍可配送。</p></div>
    <div class="page-head-actions"><a class="button export-button" href="/admin/inventory/export?month={{ $month }}{{ $selected ? '&product='.$selected : '' }}">导出 Excel</a></div>
</div>
<form class="filter stock-filter" method="get" action="/admin/inventory">
    <label>月份<input type="month" name="month" required value="{{ $month }}"></label>
    <label>商品<select name="product"><option value="">全部商品</option>
    @foreach($products as $p)<option value="{{ $p->id }}" @selected($p->id==$selected)>{{ $p->name }} · {{ $p->spec }} / {{ $p->measure }}{{ $p->active ? '' : '（已下架）' }}</option>@endforeach
    </select></label>
    <button class="primary">查询</button><a href="/admin/inventory">重置</a>
</form>
<section class="stock-metrics" aria-label="库存与毛利">
    @foreach([($selected ? '所选商品库存价值' : '当前库存价值')=>$stock->sum('balance_cents'),'当月销售额'=>$revenue,'当月销售成本'=>$cost,'当月库存净损耗'=>$shrinkage,'当月销售毛利'=>$revenue-$cost] as $label=>$amount)
    <div>{{ $label }}<strong>{{ Billing::show($amount) }}</strong></div>
    @endforeach
</section>
<p>销售按送货月统计，仅计入售价和成本齐全的实送明细。扣除当月库存净损耗（损耗＋盘亏−盘盈）后参考毛利为 <strong>{{ Billing::show($netProfit) }}</strong>（未扣其他经营费用）。</p>
@if($missing)<p class="stock-warning">当月有 {{ $missing }} 行缺少售价或成本，已从销售额、销售成本和毛利中排除。</p>@endif
@if($canEditStock)
<details class="panel stock-form" @if($errors->any() || $totalTracked === 0) open @endif>
<summary>登记入库、退货或库存调整</summary>
<form class="form-grid" method="post" action="/admin/inventory" id="stock-entry">@csrf
<input type="hidden" name="token" value="{{ old('token', Illuminate\Support\Str::uuid()) }}">
<input type="hidden" name="filter_month" value="{{ $month }}">
@if($selected)<input type="hidden" name="filter_product" value="{{ $selected }}">@endif
<label>业务类型<select name="kind" required>
@foreach(Inventory::MANUAL as $key=>$label)<option value="{{ $key }}" @selected(old('kind','purchase')===$key)>{{ $label }}</option>@endforeach
</select></label>
<label>商品<select required name="product_id"><option value="">请选择商品</option>
@foreach($products as $p)<option value="{{ $p->id }}" data-inactive="{{ $p->active ? '0' : '1' }}" @selected(old('product_id',$selected)==$p->id)>{{ $p->name }} · {{ $p->spec }} / {{ $p->measure }}{{ $p->active ? '' : '（已下架）' }}</option>@endforeach
</select></label>
<label>数量<input name="quantity" type="number" step=".01" inputmode="decimal" required min=".01" max="999999.99" value="{{ old('quantity') }}"></label>
<label>入库单价（元，不含税）<input name="unit_cost" type="number" step=".01" inputmode="decimal" min="0" max="999999.99" value="{{ old('unit_cost') }}"></label>
<label>供应商<select name="supplier_id"><option value="">请选择供应商</option>
@foreach($suppliers as $s)<option value="{{ $s->id }}" @selected(old('supplier_id')==$s->id)>{{ $s->name }}</option>@endforeach
</select></label>
<label>单据号或原因<input name="note" maxlength="200" value="{{ old('note') }}" placeholder="退货、损耗、盘点时必填"></label>
<div class="span"><p>期初只可登记一次。已下架商品禁止采购入库，仍可处理尾货退货或损耗。<a href="/admin/upstream-suppliers">管理供应商</a></p>
<button class="primary">确认登记</button></div>
</form>
</details>
<script>
(() => {
 const fields = document.getElementById('stock-entry').elements;
 function updateFields() {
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
 fields.kind.addEventListener('change', updateFields);
 updateFields();
})();
</script>
@endif
<section class="panel"><h2>{{ $selected ? '当前结存 · 所选商品（全库共 '.$totalTracked.' 种已建账）' : '当前结存 · '.$totalTracked.' 种已建账' }}</h2>
<div class="table-wrap"><table><thead><tr><th>商品</th><th>规格</th><th>可用库存</th><th>移动均价</th><th>库存价值</th></tr></thead><tbody>
@php $visibleStockRows = 0; @endphp
@foreach($products as $p)
@continue($selected && $p->id!=$selected)
@php $row=$stock->get($p->id); @endphp
@continue(!$selected && !$p->active && (!$row || !$row->balance))
@php $visibleStockRows++; @endphp
<tr><td><a href="/admin/inventory?month={{ $month }}&product={{ $p->id }}">{{ $p->name }}</a>@if(!$p->active) <span class="tag cancelled">已下架</span>@endif</td><td>{{ $p->spec }}</td>
<td @class(['stock-warning'=>$row && !$row->balance])>{{ $row ? Quantity::show($row->balance).' '.$p->measure : '未建账' }}</td>
<td>{{ $row?->balance ? Billing::show((int)round($row->balance_cents*100/$row->balance)).'/'.$p->measure : '—' }}</td>
<td>{{ $row ? Billing::show($row->balance_cents) : '—' }}</td></tr>
@endforeach
@if($visibleStockRows === 0)<tr><td colspan="5">请先在基础设置中添加商品。</td></tr>@endif
</tbody></table></div></section>
<section class="panel"><h2>{{ $month }} 库存流水</h2>
<div class="table-wrap"><table><thead><tr><th>登记时间</th><th>业务</th><th>商品</th><th>数量变动</th><th>入库单价</th><th>价值变动</th><th>结存</th><th>来源</th><th>经办人</th><th>备注</th></tr></thead><tbody>
@forelse($history as $m)
<tr><td>{{ $m->created_at }} · #{{ $m->id }}</td><td>{{ Inventory::LABELS[$m->kind] }}</td><td>{{ $m->name }} · {{ $m->spec }}</td>
<td class="{{ $m->quantity>0?'stock-up':'stock-warning' }}">{{ $m->quantity>0?'+':'−' }}{{ Quantity::show(abs($m->quantity)) }} {{ $m->measure }}</td>
<td>{{ $m->unit_cost_cents !== null ? Billing::show($m->unit_cost_cents).'/'.$m->measure : '—' }}</td>
<td>{{ Billing::show($m->value_cents) }}</td><td>{{ Quantity::show($m->balance) }}</td>
<td>@if($m->order_id)<a href="/orders/{{ $m->order_id }}">{{ $m->number }}</a>@else{{ $m->supplier ?? '—' }}@endif</td>
<td>{{ $m->actor }}</td><td>{{ $m->note }}</td></tr>
@empty<tr><td colspan="10">所选月份暂无库存变动。</td></tr>@endforelse
</tbody></table></div>@include('pagination',['pager'=>$history])
</section>
