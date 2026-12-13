@php
$emptyIcon = $emptyIcon ?? '<path d="M3.5 7.5 12 3l8.5 4.5v9L12 21l-8.5-4.5z"/><path d="M3.5 7.5 12 12l8.5-4.5M12 12v9"/>';
@endphp
<div class="empty-state">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $emptyIcon !!}</svg>
    <strong>{{ $emptyTitle }}</strong>
    @if(!empty($emptyText))<p>{{ $emptyText }}</p>@endif
    @if(!empty($emptyAction))
        <a class="button" href="{{ $emptyAction }}">{{ $emptyActionText ?? '查看全部' }}</a>
    @endif
</div>
