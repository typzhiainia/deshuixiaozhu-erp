<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title') · {{ config('app.name') }}</title>
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="/assets/app.css?v=26">
<style>
body{display:grid;place-items:center;min-height:100svh;padding:20px;background:#eef5ef}
main{width:min(100%,460px);padding:clamp(24px,5vw,38px);background:white;border:1px solid #d8e6dc;border-radius:18px}
header{display:flex;align-items:center;gap:10px;font-weight:700;color:#11613c}
.code{margin:20px 0 6px;font-size:13px;font-weight:700;color:#0b7a46;letter-spacing:.08em}
h1{margin:0 0 10px;font-size:24px}
p{line-height:1.65;color:#52675b;margin:0 0 22px}
.actions{display:flex;flex-wrap:wrap;gap:10px}
</style></head><body><main>
<header><img src="/assets/favicon.svg" width="30" alt="">{{ config('app.name') }}</header>
<div class="code">@yield('code')</div>
<h1>@yield('title')</h1>
<p>@yield('message')</p>
<div class="actions">
    <a class="primary button" href="/">返回首页</a>
    <button type="button" class="button" onclick="history.back()">返回上一页</button>
</div>
</main></body></html>
