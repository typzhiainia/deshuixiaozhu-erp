@php
use App\Services\Quantity;
$brandName = \App\Services\SystemSettings::get('company_name') ?: config('app.name');
$traceUrl = url('/trace/'.rawurlencode($batch->lot));
@endphp
<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>热敏标签 · {{ $batch->lot }}</title>
<script src="/assets/app.js?v=27" defer></script>
<style>
body{font:13px/1.35 system-ui,-apple-system,sans-serif;margin:16px;background:#f4f7f5;color:#111}
.toolbar{margin-bottom:16px;display:flex;gap:10px}
.toolbar button{padding:7px 14px;border-radius:7px;border:1px solid #0c8a44;background:#0c8a44;color:#fff;cursor:pointer}
.label{width:80mm;min-height:50mm;box-sizing:border-box;background:#fff;border:1px solid #111;border-radius:4px;padding:3.5mm 4mm;display:flex;flex-direction:column;justify-content:space-between;overflow:hidden}
.label-head{font-size:11px;border-bottom:1px solid #111;padding-bottom:2px;display:flex;justify-content:space-between}
.label-title{font-size:16px;font-weight:800;margin:4px 0 2px}
.label-meta{font-size:11.5px;line-height:1.45}
.label-foot{font-size:10px;border-top:1px dashed #666;padding-top:3px;margin-top:4px;word-break:break-all}
@page{size:80mm 50mm;margin:0}
@media print{
    body{margin:0;background:#fff}
    .toolbar{display:none}
    .label{border:none;border-radius:0;width:80mm;height:50mm;overflow:hidden}
}
</style></head><body>
<div class="toolbar"><button type="button" data-print>打印热敏标签 (80×50mm)</button></div>
<article class="label">
    <div>
        <div class="label-head"><strong>{{ $brandName }}</strong><span>{{ $batch->route_name ?: '标准配送' }}</span></div>
        <div class="label-title">{{ $batch->product_name }}</div>
        <div class="label-meta">
            <div>客户：<strong>{{ $batch->unit_name }}</strong></div>
            <div>规格 / 数量：{{ $batch->spec }} · <strong>{{ Quantity::show($batch->quantity) }} {{ $batch->measure }}</strong></div>
            <div>批次：<strong>{{ $batch->lot }}</strong> · 交付：{{ $batch->delivery_date }}</div>
            @if($batch->expires_on)<div>保质期至：<strong>{{ $batch->expires_on }}</strong></div>@endif
        </div>
    </div>
    <div class="label-foot">溯源查询：{{ $traceUrl }}</div>
</article>
</body></html>
