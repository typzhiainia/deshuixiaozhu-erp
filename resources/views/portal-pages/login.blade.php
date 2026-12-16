@php
$icon = function (string $paths) {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths.'</svg>';
};
$brandName = $workspace['brand']['name'] ?? config('app.name');
$brandLogo = $workspace['brand']['logo'] ?? null;
$loginTip = $workspace['brand']['loginTip'] ?? '请使用采购单位或管理员账号登录。';
$loginPoints = $workspace['brand']['loginPoints'] ?? \App\Services\SystemSettings::defaultLoginPoints();
$pointIcons = [
    '<circle cx="12" cy="12" r="8.5"/><path d="m8.4 12.2 2.6 2.6 4.7-5"/>',
    '<path d="M3 21h18"/><path d="M5 21V8.5L12 4l7 4.5V21"/><path d="M9.5 21v-4.5h5V21"/>',
    '<path d="M2.5 6.5h11v9h-11z"/><path d="M13.5 10h3.8l3.2 3.2v2.3h-7"/><circle cx="6.8" cy="17.8" r="1.9"/><circle cx="17.2" cy="17.8" r="1.9"/>',
    '<rect x="4.5" y="2.8" width="15" height="18.4" rx="2"/><path d="M8.2 8h7.6M8.2 12h7.6M8.2 16h4.6"/>',
];
@endphp
<main class="login-wrap">
<section class="login-brand">
    <span @class(['brand-logo', 'has-image' => (bool) $brandLogo])>@if($brandLogo)<img src="{{ $brandLogo }}" alt="{{ $brandName }}">@else<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 19.5C5 9.8 12 4.2 20.5 4.2c0 8.3-5.3 15.3-15.5 15.3z"/><path d="M5 19.5c3-6.3 7.2-10.4 12.5-12.5"/></svg>@endif</span>
    <h2>{{ $brandName }}</h2>
    <ul class="login-points">
        @foreach($loginPoints as $idx => $point)
        <li>{!! $icon($pointIcons[$idx % count($pointIcons)]) !!}{{ $point }}</li>
        @endforeach
    </ul>
</section>
<section class="login-form" aria-label="账号登录">
    <h1>账号登录</h1>
    <p class="login-tip">{{ $loginTip }}</p>
    @if(session('message'))<p role="status">{{ session('message') }}</p>@endif
    @if($errors->any())<div class="alert error" role="alert">{{ $errors->first() }}</div>@endif
    <form method="post" action="/login" class="stack">@csrf
    <label>账号<input name="username" value="{{ old('username') }}" autocomplete="username" required autofocus></label>
    <label>密码<input name="password" type="password" autocomplete="current-password" required></label>
    <button class="primary">登录</button>
    </form>
</section>
</main>
