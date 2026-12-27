<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>送货单打印预览</title>
<link rel="stylesheet" href="/assets/delivery-print.css?v=2" media="print">
<script src="/assets/app.js?v=27" defer></script>
<style>
body{font:16px/1.5 sans-serif;margin:24px auto;max-width:960px;padding:0 16px}
@media screen{.table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch}.delivery-slip{border:1px solid #b5c9bc;padding:20px;margin:20px 0}.delivery-slip table{width:100%;text-align:center}.delivery-slip dd{margin:0}}
@media print{body{margin:0;padding:0}.print-toolbar{display:none}.table-wrap+.table-wrap{break-before:page}}
</style></head><body>
<div class="print-toolbar">
<a href="/admin/deliveries">返回配送列表</a>
<button type="button" data-print>打印 {{ $orders->count() }} 张送货单</button>
<form method="post" action="/admin/deliveries/print/confirm">@csrf
@foreach($orders as $order)
<input type="hidden" name="slips[{{ $loop->index }}][id]" value="{{ $order->id }}">
<input type="hidden" name="slips[{{ $loop->index }}][version]" value="{{ $order->version }}">
@endforeach
<button>确认已打印</button>
</form>
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
</div>
@php $status=['submitted'=>'待配送','dispatching'=>'配送中','delivered'=>'已配送','cancelled'=>'已撤销']; @endphp
@foreach($orders as $order)
    <div class="table-wrap">@include('portal-pages.delivery-slip', ['lines'=>$lines->get($order->id,collect())])</div>
@endforeach
</body></html>
