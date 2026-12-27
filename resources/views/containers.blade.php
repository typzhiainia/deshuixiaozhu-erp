<div class="page-head">
    <div>
        <h1>周转筐借还</h1>
        <p>跟踪客户周转筐、托盘、保温箱的发出与收回数量，防止载具资产流失。</p>
    </div>
    <div class="page-head-actions">
        @if($units->isNotEmpty())
            <button type="button" class="primary" data-drawer-open="drawer-container">+ 登记借还</button>
        @endif
    </div>
</div>

<form class="filter toolbar-inline" method="get" action="/admin/containers">
    <label>客户单位
        <select name="unit_id">
            <option value="">全部客户</option>
            @foreach($units as $u)
                <option value="{{ $u->id }}" @selected($selectedUnit === (int) $u->id)>{{ $u->name }}</option>
            @endforeach
        </select>
    </label>
    <label>载具类型
        <select name="container">
            <option value="">全部载具</option>
            @foreach($containerOptions as $opt)
                <option value="{{ $opt }}" @selected($selectedContainer === $opt)>{{ $opt }}</option>
            @endforeach
        </select>
    </label>
    <button class="button">筛选</button>
    @if($selectedUnit || $selectedContainer !== '')
        <a class="button" href="/admin/containers">重置</a>
    @endif
</form>

<section class="saas-kpi-grid" aria-label="周转物概览">
    <div class="saas-kpi-card is-accent">
        <span>客户当前欠还</span>
        <strong>{{ $totalOutstanding }}</strong>
        <small>发出 − 收回（负值表示多退）</small>
    </div>
    <div class="saas-kpi-card">
        <span>累计发出</span>
        <strong>{{ $totalLent }}</strong>
        <small>按筛选范围汇总</small>
    </div>
    <div class="saas-kpi-card">
        <span>累计收回</span>
        <strong class="is-positive">{{ $totalReturned }}</strong>
        <small>按筛选范围汇总</small>
    </div>
</section>

<section class="panel">
    <header class="panel-head-row">
        <div>
            <h2>客户结存台账</h2>
            <p class="panel-sub">按客户单位与载具类型汇总当前未收回数量。</p>
        </div>
    </header>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>客户单位</th><th>载具类型</th><th>累计发出</th><th>累计收回</th><th>当前欠还</th></tr>
            </thead>
            <tbody>
            @forelse($balances as $b)
                <tr>
                    <td><strong>{{ $b->unit_name }}</strong></td>
                    <td>{{ $b->container_name }}</td>
                    <td>{{ (int) $b->lent }}</td>
                    <td>{{ (int) $b->returned }}</td>
                    <td>
                        @if((int) $b->outstanding > 0)
                            <span class="tag submitted">欠 {{ (int) $b->outstanding }}</span>
                        @elseif((int) $b->outstanding < 0)
                            <span class="tag neutral">多退 {{ -(int) $b->outstanding }}</span>
                        @else
                            <span class="tag delivered">已结清</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">暂无周转物借还记录，点击右上角「+ 登记借还」开始记账。</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>

<section class="panel">
    <header class="panel-head-row">
        <div>
            <h2>近期借还流水</h2>
        </div>
    </header>
    <div class="table-wrap">
        <table>
            <thead>
                <tr><th>日期</th><th>客户单位</th><th>载具类型</th><th>方向</th><th>数量</th><th>经办人</th><th>备注</th></tr>
            </thead>
            <tbody>
            @forelse($movements as $m)
                <tr>
                    <td>{{ $m->occurred_on }}</td>
                    <td><strong>{{ $m->unit_name }}</strong></td>
                    <td>{{ $m->container_name }}</td>
                    <td>
                        @if($m->kind === 'lend')
                            <span class="tag submitted">发出</span>
                        @else
                            <span class="tag delivered">收回</span>
                        @endif
                    </td>
                    <td><strong>{{ $m->kind === 'lend' ? '+' : '-' }}{{ (int) $m->quantity }}</strong></td>
                    <td class="muted">{{ $m->actor }}</td>
                    <td class="muted">{{ $m->note ?: '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty">暂无流水记录。</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @include('pagination', ['pager' => $movements])
</section>

@if($units->isNotEmpty())
<div class="ui-drawer" id="drawer-container" @if($errors->hasAny(['unit_id','container_name','kind','quantity','occurred_on','note','token'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-container-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-container-title">登记周转物借还</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/containers" class="ui-drawer-body">@csrf
            <input type="hidden" name="token" value="{{ old('token', $token) }}">
            <div class="ui-drawer-fields">
                <label>客户单位
                    <select name="unit_id" required>
                        <option value="">选择客户单位</option>
                        @foreach($units as $u)
                            <option value="{{ $u->id }}" @selected(old('unit_id', $selectedUnit) == $u->id)>{{ $u->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>载具名称
                    <input name="container_name" list="container-preset-list" maxlength="60" value="{{ old('container_name', '周转筐') }}" required placeholder="如：周转筐、托盘、保温箱">
                    <datalist id="container-preset-list">
                        @foreach($containerOptions as $opt)
                            <option value="{{ $opt }}">
                        @endforeach
                    </datalist>
                </label>
                <label>业务方向
                    <select name="kind" required>
                        <option value="lend" @selected(old('kind', 'lend') === 'lend')>随货发出（客户借走）</option>
                        <option value="return" @selected(old('kind') === 'return')>从客户收回（归还）</option>
                    </select>
                </label>
                <label>数量（个/筐）
                    <input type="number" name="quantity" min="1" max="100000" step="1" value="{{ old('quantity', 1) }}" required>
                </label>
                <label>发生日期
                    <input type="date" name="occurred_on" value="{{ old('occurred_on', today()->toDateString()) }}" required>
                </label>
                <label>备注
                    <input name="note" maxlength="200" value="{{ old('note') }}" placeholder="可选，如车次/送货单号">
                </label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">确认登记</button>
            </footer>
        </form>
    </div>
</div>
@endif
