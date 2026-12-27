<div class="page-head">
    <div>
        <h1>供应商管理</h1>
        <p>登记上游供货商的资料、供货类别与合作状态。</p>
    </div>
    <div class="page-head-actions">
        <button type="button" class="primary"
                data-drawer-open="drawer-upstream"
                data-drawer-title="新增上游供应商"
                data-drawer-reset>+ 新增供应商</button>
    </div>
</div>

<div data-pjax-zone="upstream">
    <section class="panel">
        <header class="panel-head-row">
            <div>
                <h2>上游供应商列表</h2>
                <p class="panel-sub">共 {{ $suppliers->total() }} 家供应商，点击右侧按钮可直接编辑资料。</p>
            </div>
        </header>
        <form class="filter" method="get" action="/admin/upstream-suppliers" data-pjax-form>
            <label>供应商或供货类别<input type="search" name="q" maxlength="120" value="{{ $keyword }}" placeholder="搜索名称或品类"></label>
            <button class="primary">查询</button>
            @if($keyword!=='')<a href="/admin/upstream-suppliers" data-pjax>清除筛选</a>@endif
        </form>
        <div class="table-wrap"><table>
            <thead><tr><th>供应商名称</th><th>供货类别</th><th>联系人</th><th>联系电话</th><th>合作状态</th><th>备注</th><th style="width:96px">操作</th></tr></thead>
            <tbody>
            @forelse($suppliers as $entry)
                @php
                    $fill = json_encode([
                        'edit_id' => (string) $entry->id,
                        'name' => $entry->name,
                        'category' => $entry->category,
                        'contact' => $entry->contact ?? '',
                        'phone' => $entry->phone ?? '',
                        'active' => $entry->active ? '1' : '0',
                        'note' => $entry->note ?? '',
                    ], JSON_UNESCAPED_UNICODE);
                @endphp
                <tr>
                    <td><strong>{{ $entry->name }}</strong></td>
                    <td>{{ $entry->category }}</td>
                    <td>{{ $entry->contact ?: '—' }}</td>
                    <td>{{ $entry->phone ?: '—' }}</td>
                    <td><span class="tag {{ $entry->active?'delivered':'submitted' }}">{{ $entry->active?'合作中':'已停用' }}</span></td>
                    <td class="muted">{{ $entry->note ?: '—' }}</td>
                    <td>
                        <button type="button" class="row-action-btn"
                                data-drawer-open="drawer-upstream"
                                data-drawer-title="编辑供应商：{{ $entry->name }}"
                                data-drawer-action="/admin/upstream-suppliers/{{ $entry->id }}"
                                data-drawer-fill="{{ $fill }}">编辑</button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7">@include('portal-pages.empty-state',['emptyTitle'=>'没有匹配的供应商','emptyText'=>'登记上游供货商后，可按品类查看合作状态。'])</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @include('pagination',['pager'=>$suppliers])
    </section>
</div>

<div class="ui-drawer" id="drawer-upstream" @if($errors->hasAny(['name','category','contact','phone','active','note'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-upstream-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-upstream-title">{{ old('edit_id') ? '编辑上游供应商' : '新增上游供应商' }}</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="{{ old('edit_id') ? '/admin/upstream-suppliers/'.old('edit_id') : '/admin/upstream-suppliers' }}" data-default-action="/admin/upstream-suppliers" class="ui-drawer-body">@csrf
            <input type="hidden" name="edit_id" value="{{ old('edit_id', '') }}">
            <div class="ui-drawer-fields">
                <label>供应商名称<input name="name" required maxlength="120" value="{{ old('name') }}" placeholder="如：绿源蔬菜基地"></label>
                <label>供货类别<input name="category" required maxlength="100" value="{{ old('category') }}" placeholder="如：叶菜类、干调粮油"></label>
                <label>联系人<input name="contact" maxlength="60" value="{{ old('contact') }}"></label>
                <label>联系电话<input name="phone" type="tel" maxlength="40" value="{{ old('phone') }}"></label>
                <label>合作状态<select name="active">
                    <option value="1" @selected((string) old('active', '1') === '1')>合作中</option>
                    <option value="0" @selected((string) old('active') === '0')>已停用</option>
                </select></label>
                <label>备注<textarea name="note" maxlength="500" rows="3" placeholder="可选，如结算周期、配送方式">{{ old('note') }}</textarea></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">保存资料</button>
            </footer>
        </form>
    </div>
</div>
