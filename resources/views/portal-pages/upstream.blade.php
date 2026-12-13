<div class="page-head"><div><h1>供应商管理</h1><p>登记上游供货商的资料、供货类别与合作状态。</p></div></div>
<details class="panel">
    <summary>新增上游供应商</summary>
    @include('portal-pages.upstream-form',['entry'=>null])
</details>
<form class="filter" method="get" action="/admin/upstream-suppliers">
    <label>供应商或供货类别<input type="search" name="q" maxlength="120" value="{{ $keyword }}"></label>
    <button class="primary">查询</button>
    @if($keyword!=='')<a href="/admin/upstream-suppliers">清除筛选</a>@endif
</form>
<section class="report-section">
    <div class="table-wrap"><table>
        <thead><tr><th>供应商名称</th><th>供货类别</th><th>联系人</th><th>联系电话</th><th>合作状态</th><th>操作</th></tr></thead>
        <tbody>
        @forelse($suppliers as $entry)
            <tr><td>{{ $entry->name }}</td><td>{{ $entry->category }}</td><td>{{ $entry->contact ?? '—' }}</td>
                <td>{{ $entry->phone ?? '—' }}</td><td><span class="tag {{ $entry->active?'delivered':'submitted' }}">{{ $entry->active?'合作中':'已停用' }}</span></td>
                <td><a href="#supplier-{{ $entry->id }}" data-open-details="supplier-{{ $entry->id }}">编辑资料</a></td></tr>
        @empty
            <tr><td colspan="6">@include('portal-pages.empty-state',['emptyTitle'=>'没有匹配的供应商','emptyText'=>'登记上游供货商后，可按品类查看合作状态。'])</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @include('pagination',['pager'=>$suppliers])
</section>
@foreach($suppliers as $entry)
    <details class="panel" id="supplier-{{ $entry->id }}">
        <summary>{{ $entry->name }}资料</summary>
        @include('portal-pages.upstream-form')
    </details>
@endforeach
