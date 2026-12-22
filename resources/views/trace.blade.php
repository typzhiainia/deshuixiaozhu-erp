@php
use App\Services\Quantity;
$brandName = \App\Services\SystemSettings::get('company_name') ?: config('app.name');
@endphp
<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>批次溯源档案 · {{ $lot }} · {{ $brandName }}</title>
<style>
body{font:15px/1.6 system-ui,-apple-system,sans-serif;margin:0;padding:24px 16px;background:#f4f7f5;color:#16241c}
.card{max-width:680px;margin:0 auto 16px;background:#fff;border:1px solid #d5e2da;border-radius:12px;padding:20px}
h1{margin:0 0 6px;font-size:20px;color:#0b7a3c}
.badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;background:#e8f5ed;color:#0b6e35;font-weight:600}
dl{display:grid;grid-template-columns:110px 1fr;gap:6px 12px;margin:10px 0 0;font-size:14px}
dt{color:#52675b}dd{margin:0;font-weight:500}
</style></head><body>
<div class="card">
    <span class="badge">食品与商品溯源认证</span>
    <h1 style="margin-top:8px">{{ $brandName }} · 批次溯源</h1>
    <p style="margin:0;color:#52675b">查询批次号：<strong>{{ $lot }}</strong></p>
</div>

@forelse($batches as $b)
<div class="card">
    <h2 style="margin:0 0 6px;font-size:17px">{{ $b->product_name }} <small style="color:#52675b;font-weight:400">{{ $b->spec }}</small></h2>
    <dl>
        <dt>批次号</dt><dd>{{ $b->lot }}</dd>
        <dt>配送日期</dt><dd>{{ $b->delivery_date }}</dd>
        <dt>保质期至</dt><dd>{{ $b->expires_on ?: '不限效期' }}</dd>
        <dt>供货来源</dt><dd>{{ $b->supplier_name ?: $brandName }}</dd>
        <dt>批次数量</dt><dd>{{ Quantity::show($b->quantity) }} {{ $b->measure }}</dd>
    </dl>
    @php $supCerts = $certs->where('supplier_id', $b->supplier_id); @endphp
    @if($supCerts->isNotEmpty())
        <div style="margin-top:12px;padding-top:10px;border-top:1px dashed #d5e2da;font-size:13px">
            <strong>关联供应商资质：</strong>
            @php $todayDate = today()->toDateString(); @endphp
            @foreach($supCerts as $c)
                @php $isExpired = $c->expires_on && $c->expires_on < $todayDate; @endphp
                <span class="badge" style="margin:2px 4px 2px 0;{{ $isExpired ? 'background:#fdecea;color:#b42318' : '' }}">{{ $c->doc_type }}{{ $c->expires_on ? ($isExpired ? '（已于 '.$c->expires_on.' 过期）' : '（至 '.$c->expires_on.'）') : '' }}</span>
            @endforeach
        </div>
    @endif
</div>
@empty
<div class="card" style="text-align:center;color:#52675b">
    <p>未查询到批次号「{{ $lot }}」的有效追溯记录，请核对标签编号。</p>
</div>
@endforelse
</body></html>
