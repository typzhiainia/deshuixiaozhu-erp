@php
use App\Services\Billing;
use App\Services\Quantity;
$canEdit = auth()->user()?->role === 'admin';
$productOptions = $products->map(fn ($p) => ['id' => $p->id, 'label' => $p->name.' · '.$p->spec.' / '.$p->measure]);
@endphp
<div class="page-head">
    <div>
        <h1>加工拆零</h1>
        <p>支持「毛菜→净菜」加工损耗核算、「整箱→散件」拆零及组合配菜；领料成本与附加费自动分摊到成品并计算出成率。</p>
    </div>
    <div class="page-head-actions">
        @if($canEdit)
            <button type="button" class="button" data-drawer-open="drawer-recipe" data-drawer-title="新增加工/拆零配方">+ 新建配方</button>
            <button type="button" class="primary" data-drawer-open="drawer-process" data-drawer-title="新建加工/拆零单">+ 新建加工单</button>
        @endif
    </div>
</div>

<section class="saas-kpi-grid" aria-label="加工总览">
    <div class="saas-kpi-card">
        <span>有效加工单</span>
        <strong>{{ $activeCount }}</strong>
        <small>支持作废反向冲回</small>
    </div>
    <div class="saas-kpi-card">
        <span>平均出成率</span>
        <strong>{{ number_format($avgYieldBp / 100, 2) }}%</strong>
        <small>产出总量 ÷ 投入总量</small>
    </div>
    <div class="saas-kpi-card is-accent">
        <span>累计附加加工费</span>
        <strong>{{ Billing::show($totalExtraCost) }}</strong>
        <small>已计入成品入库成本</small>
    </div>
</section>

<section class="panel table-card">
    <div class="panel-head"><h2>加工 / 拆零单记录</h2></div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>单号</th><th>日期</th><th>领料仓 → 入库仓</th><th>投入原料</th><th>产出成品与分摊成本</th><th class="num">出成率</th><th>状态</th>@if($canEdit)<th>操作</th>@endif</tr>
            </thead>
            <tbody>
                @forelse($orders as $po)
                @php
                    $lines = $orderLines->get($po->id, collect());
                    $ins = $lines->where('direction', 'input');
                    $outs = $lines->where('direction', 'output');
                @endphp
                <tr>
                    <td>
                        <strong>{{ $po->number }}</strong>
                        @if($po->recipe_name)<div class="muted">配方：{{ $po->recipe_name }}</div>@endif
                        @if($po->note)<div class="muted">{{ $po->note }}</div>@endif
                    </td>
                    <td>{{ $po->occurred_on }}</td>
                    <td>{{ $po->input_wh_name }} → {{ $po->output_wh_name }}</td>
                    <td>
                        @foreach($ins as $l)
                            <div>{{ $l->name }} × {{ Quantity::show($l->quantity) }}{{ $l->measure }}（{{ Billing::show($l->cost_cents) }}）</div>
                        @endforeach
                        @if($po->extra_cost_cents > 0)
                            <div class="muted">+ 附加费 {{ Billing::show($po->extra_cost_cents) }}</div>
                        @endif
                    </td>
                    <td>
                        @foreach($outs as $l)
                            <div>{{ $l->name }} × {{ Quantity::show($l->quantity) }}{{ $l->measure }}（均价 {{ Billing::show($l->unit_cost_cents) }}，总 {{ Billing::show($l->cost_cents) }}）</div>
                        @endforeach
                    </td>
                    <td class="num">{{ number_format(((int) $po->yield_rate_bp) / 100, 2) }}%</td>
                    <td>
                        @if($po->voided_at)
                            <span class="tag cancelled">已作废</span>
                            <div class="muted">{{ $po->void_reason }}</div>
                        @else
                            <span class="tag delivered">已完成</span>
                        @endif
                    </td>
                    @if($canEdit)
                    <td>
                        @if(!$po->voided_at)
                        <form method="post" action="/admin/processing/{{ $po->id }}/void" class="inline-void-form" data-confirm="确认作废该加工单？原料将退回且成品库存将扣减冲回。">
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
                <tr><td colspan="{{ $canEdit ? 8 : 7 }}" class="empty-cell">暂无加工/拆零记录。</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('pagination', ['pager' => $orders])
</section>

<section class="panel table-card" id="recipes">
    <div class="panel-head"><h2>常用加工 / 拆零配方</h2></div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>配方名称</th><th>投入</th><th>产出</th><th>状态</th>@if($canEdit)<th>操作</th>@endif</tr>
            </thead>
            <tbody>
                @forelse($recipes as $rc)
                @php
                    $rl = $recipeLines->get($rc->id, collect());
                @endphp
                <tr>
                    <td><strong>{{ $rc->name }}</strong>@if($rc->note)<div class="muted">{{ $rc->note }}</div>@endif</td>
                    <td>@foreach($rl->where('direction', 'input') as $l)<div>{{ $l->name }} × {{ Quantity::show($l->quantity) }}{{ $l->measure }}</div>@endforeach</td>
                    <td>@foreach($rl->where('direction', 'output') as $l)<div>{{ $l->name }} × {{ Quantity::show($l->quantity) }}{{ $l->measure }}（权重 {{ $l->cost_weight }}）</div>@endforeach</td>
                    <td><span @class(['tag', 'delivered' => $rc->active, 'cancelled' => !$rc->active])>{{ $rc->active ? '启用' : '停用' }}</span></td>
                    @if($canEdit)
                    <td>
                        <form method="post" action="/admin/processing/recipes/{{ $rc->id }}/toggle">
                            @csrf
                            <button class="button">{{ $rc->active ? '停用' : '启用' }}</button>
                        </form>
                    </td>
                    @endif
                </tr>
                @empty
                <tr><td colspan="{{ $canEdit ? 5 : 4 }}" class="empty-cell">暂无配方模板。</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

@if($canEdit)
<div class="ui-drawer" id="drawer-process" hidden>
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel" role="dialog" aria-modal="true">
        <div class="ui-drawer-head">
            <h2>新建加工 / 拆零单</h2>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </div>
        <form method="post" action="/admin/processing" class="ui-drawer-body stack">
            @csrf
            <input type="hidden" name="token" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="grid-2">
                <label>领料仓库<select name="input_warehouse_id" required>
                    @foreach($warehouses as $wh)<option value="{{ $wh->id }}">{{ $wh->name }}</option>@endforeach
                </select></label>
                <label>成品入库仓<select name="output_warehouse_id" required>
                    @foreach($warehouses as $wh)<option value="{{ $wh->id }}">{{ $wh->name }}</option>@endforeach
                </select></label>
            </div>
            <div class="grid-2">
                <label>日期<input type="date" name="occurred_on" required value="{{ now()->toDateString() }}"></label>
                <label>附加加工费（元）<input type="number" name="extra_cost" step="0.01" min="0" max="999999.99" placeholder="0.00"></label>
            </div>
            <label>关联配方（选填）<select name="recipe_id">
                <option value="">不关联</option>
                @foreach($recipes->where('active', true) as $rc)<option value="{{ $rc->id }}">{{ $rc->name }}</option>@endforeach
            </select></label>
            <strong>投入原料（领料出库）</strong>
            <div id="proc-inputs" class="stack">
                <div class="grid-2 proc-in-row">
                    <label>原料商品<select name="inputs[0][product_id]" required>
                        @foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }} · {{ $p->spec }} / {{ $p->measure }}</option>@endforeach
                    </select></label>
                    <label>投入数量<input type="number" name="inputs[0][quantity]" step="0.01" min="0.01" max="999999.99" required placeholder="0.00"></label>
                </div>
            </div>
            <button type="button" class="button" id="add-proc-in">+ 添加原料行</button>
            <strong>产出成品（按数量 × 权重分摊总成本）</strong>
            <div id="proc-outputs" class="stack">
                <div class="grid-3 proc-out-row">
                    <label>成品商品<select name="outputs[0][product_id]" required>
                        @foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }} · {{ $p->spec }} / {{ $p->measure }}</option>@endforeach
                    </select></label>
                    <label>产出数量<input type="number" name="outputs[0][quantity]" step="0.01" min="0.01" max="999999.99" required placeholder="0.00"></label>
                    <label>成本权重<input type="number" name="outputs[0][cost_weight]" min="1" max="10000" value="100"></label>
                </div>
            </div>
            <button type="button" class="button" id="add-proc-out">+ 添加成品行</button>
            <label>备注<input name="note" maxlength="200" placeholder="选填，如：毛菜去皮清洗"></label>
            <div class="ui-drawer-foot"><button type="button" class="button" data-drawer-close>取消</button><button class="primary">确认加工入库</button></div>
        </form>
    </div>
</div>

<div class="ui-drawer" id="drawer-recipe" hidden>
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel" role="dialog" aria-modal="true">
        <div class="ui-drawer-head">
            <h2>新增加工 / 拆零配方</h2>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </div>
        <form method="post" action="/admin/processing/recipes" class="ui-drawer-body stack">
            @csrf
            <label>配方名称<input name="name" required maxlength="100" placeholder="如：1箱可乐拆24瓶 / 土豆去皮净菜"></label>
            <div class="grid-2">
                <label>投入原料<select name="inputs[0][product_id]" required>
                    @foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }} · {{ $p->spec }} / {{ $p->measure }}</option>@endforeach
                </select></label>
                <label>标准投入量<input type="number" name="inputs[0][quantity]" step="0.01" min="0.01" max="999999.99" required placeholder="1.00"></label>
            </div>
            <div class="grid-3">
                <label>产出成品<select name="outputs[0][product_id]" required>
                    @foreach($products as $p)<option value="{{ $p->id }}">{{ $p->name }} · {{ $p->spec }} / {{ $p->measure }}</option>@endforeach
                </select></label>
                <label>标准产出量<input type="number" name="outputs[0][quantity]" step="0.01" min="0.01" max="999999.99" required placeholder="24.00"></label>
                <label>成本权重<input type="number" name="outputs[0][cost_weight]" min="1" max="10000" value="100"></label>
            </div>
            <label>备注<input name="note" maxlength="200" placeholder="选填"></label>
            <div class="ui-drawer-foot"><button type="button" class="button" data-drawer-close>取消</button><button class="primary">保存配方</button></div>
        </form>
    </div>
</div>
<script>
(function () {
    const bindAdd = (btnId, wrapId, rowCls, prefix) => {
        const btn = document.getElementById(btnId);
        const wrap = document.getElementById(wrapId);
        if (!btn || !wrap) return;
        btn.addEventListener('click', () => {
            const idx = wrap.querySelectorAll('.' + rowCls).length;
            const clone = wrap.querySelector('.' + rowCls).cloneNode(true);
            clone.querySelectorAll('select, input').forEach(el => {
                el.name = el.name.replace(new RegExp('^' + prefix + '\\[\\d+\\]'), `${prefix}[${idx}]`);
                if (el.tagName === 'INPUT' && !el.name.endsWith('[cost_weight]')) el.value = '';
            });
            wrap.appendChild(clone);
        });
    };
    bindAdd('add-proc-in', 'proc-inputs', 'proc-in-row', 'inputs');
    bindAdd('add-proc-out', 'proc-outputs', 'proc-out-row', 'outputs');
})();
</script>
@endif
