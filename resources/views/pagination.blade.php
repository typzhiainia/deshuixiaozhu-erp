@if($pager->hasPages())
<nav class="pagination" aria-label="分页">
@if($pager->previousPageUrl())<a href="{{ $pager->previousPageUrl() }}">上一页</a>@endif
<span>第 {{ $pager->currentPage() }} / {{ $pager->lastPage() }} 页</span>
@if($pager->nextPageUrl())<a href="{{ $pager->nextPageUrl() }}">下一页</a>@endif
</nav>
@endif
