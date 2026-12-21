@php $brandName = rescue(fn () => \App\Services\SystemSettings::get('company_name'), config('app.name'), false) ?: config('app.name'); @endphp
<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>首次安装 · {{ $brandName }}</title>
<link rel="stylesheet" href="/assets/app.css?v=35">
<style>
body{display:grid;place-items:center;min-height:100svh;padding:20px;background:#eef5ef}
main{width:min(100%,470px);padding:clamp(20px,5vw,40px);background:white;border:1px solid #d8e6dc;border-radius:18px}
header{display:flex;align-items:center;gap:10px;font-weight:700;color:#11613c}
h1{margin:24px 0 10px;font-size:25px}p{line-height:1.65;color:#52675b}
form,label{display:grid;gap:8px}form{gap:16px;margin-top:20px}input,button{min-height:46px;width:100%;font-size:16px}
</style></head><body><main>
<header><img src="/assets/favicon.svg" width="32" alt="">{{ $brandName }}</header>
<h1>创建首个管理员</h1>
<p>数据库已就绪。请输入服务器生成的安装码，完成后安装入口将自动关闭。</p>
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
<form method="post" action="/install">@csrf
<label>安装码<input name="install_code" type="password" autocomplete="one-time-code" required minlength="32" maxlength="32"></label>
<label>适用行业模板<select name="preset" style="min-height:46px;width:100%;font-size:16px">
@foreach(($presets ?? \App\Services\SystemSettings::PRESETS) as $key => $meta)
    <option value="{{ $key }}" @selected(old('preset', 'general') === $key)>{{ $meta['label'] }}</option>
@endforeach
</select></label>
<label>管理员账号<input name="username" autocomplete="username" value="{{ old('username','admin') }}" pattern="[a-zA-Z0-9_\-]{1,60}" required></label>
<label>密码<input type="password" name="password" autocomplete="new-password" placeholder="10 至 72 字节" required></label>
<label>确认密码<input type="password" name="password_confirmation" autocomplete="new-password" required></label>
<button class="primary">完成安装并前往登录</button>
</form></main></body></html>
