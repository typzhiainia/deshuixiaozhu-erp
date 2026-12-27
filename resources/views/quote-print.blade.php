@php
use App\Services\Billing;
use App\Services\Pricing;
$brandName = \App\Services\SystemSettings::get('company_name') ?: config('app.name');
$brandLogo = \App\Services\SystemSettings::logoUrl((string) \App\Services\SystemSettings::get('company_logo'));
$grouped = $products->groupBy('category');
@endphp
<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">
<title>专属报价单 · {{ $unit->name }} · {{ $day }}</title>
<script src="/assets/app.js?v=27" defer></script>
<style>
body{font:15px/1.55 system-ui,-apple-system,sans-serif;margin:24px auto;max-width:980px;padding:0 16px;color:#16241c}
.print-toolbar{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:12px 16px;background:#f3f8f5;border:1px solid #cce0d3;border-radius:10px;margin-bottom:20px}
.print-toolbar a,.print-toolbar button{padding:7px 14px;border-radius:7px;border:1px solid #b5c9bc;background:#fff;color:#16241c;text-decoration:none;cursor:pointer;font-size:14px}
.print-toolbar button.primary{background:#0c8a44;border-color:#0c8a44;color:#fff;font-weight:600}
.quote-sheet{border:1px solid #b5c9bc;border-radius:10px;padding:28px;background:#fff}
.quote-head{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #16241c;padding-bottom:16px;margin-bottom:18px;gap:16px}
.quote-brand{display:flex;align-items:center;gap:12px}
.quote-brand img{width:42px;height:42px;object-fit:contain;border-radius:8px}
.quote-head h1{margin:0;font-size:22px}
.quote-meta{font-size:13.5px;color:#3f5247;text-align:right;line-height:1.6}
.quote-customer{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px 18px;padding:12px 16px;background:#f5f9f6;border-radius:8px;margin-bottom:18px;font-size:13.5px}
.cat-block{margin-top:16px}
.cat-block h2{font-size:14.5px;margin:0 0 8px;padding:4px 10px;background:#eef5f0;border-left:4px solid #0c8a44}
table{width:100%;border-collapse:collapse;font-size:13.5px}
th,td{border:1px solid #c5d4cb;padding:7px 10px;text-align:left}
th{background:#f5f9f6;font-weight:600}
td.num,th.num{text-align:right;white-space:nowrap}
.src-badge{display:inline-block;padding:1px 7px;border-radius:999px;font-size:12px;background:#e8f5ed;color:#0b6e35}
.src-badge.is-base{background:#f1f5f9;color:#475569}
.quote-foot{display:flex;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-top:24px;padding-top:12px;border-top:1px dashed #b5c9bc;font-size:13px;color:#475569}
@media screen{.table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch}}
@media print{
    body{margin:0;padding:0;max-width:none}
    .print-toolbar{display:none}
    .quote-sheet{border:none;padding:0}
    .cat-block{break-inside:avoid}
}
</style></head><body>
<div class="print-toolbar">
    <a href="/admin/supplier?tab=prices&amp;unit_id={{ $unit->id }}">← 返回单位合同价</a>
    <button type="button" class="primary" data-print>打印 / 另存为 PDF</button>
    <span style="margin-left:auto;font-size:13px;color:#52675b">生效日期：<strong>{{ $day }}</strong> · 共 {{ $products->count() }} 款在售商品</span>
</div>

<article class="quote-sheet" aria-label="客户专属报价单">
    <header class="quote-head">
        <div class="quote-brand">
            @if($brandLogo)<img src="{{ $brandLogo }}" alt="{{ $brandName }}">@endif
            <div>
                <h1>{{ $brandName }} · 客户专属报价单</h1>
                <div style="font-size:13px;color:#52675b;margin-top:2px">按「合同价 &gt; 客户等级折扣 &gt; 基础价」自动匹配</div>
            </div>
        </div>
        <div class="quote-meta">
            <div>报价基准日：<strong>{{ $day }}</strong></div>
            <div>打印时间：{{ now()->format('Y-m-d H:i') }}</div>
        </div>
    </header>

    <div class="quote-customer">
        <div><strong>客户单位：</strong>{{ $unit->name }}</div>
        <div><strong>联系人：</strong>{{ trim(($unit->contact ?? '').' '.($unit->phone ?? '')) ?: '—' }}</div>
        <div><strong>执行折扣：</strong>{{ $discountBp !== 10000 ? Pricing::formatDiscount($discountBp) : '标准价（无折扣）' }}</div>
    </div>

    @forelse($grouped as $category => $items)
        <section class="cat-block">
            <h2>{{ $category }}（{{ $items->count() }} 款）</h2>
            <div class="table-wrap"><table>
                <thead>
                    <tr>
                        <th style="width:42px">序号</th>
                        <th>商品名称 / 编码</th>
                        <th>规格</th>
                        <th>单位</th>
                        <th>税率</th>
                        <th>定价来源</th>
                        <th class="num">执行含税单价</th>
                    </tr>
                </thead>
                <tbody>
                @foreach($items as $p)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td><strong>{{ $p->name }}</strong>@if($p->sku)<br><small style="color:#52675b">{{ $p->sku }}</small>@endif</td>
                        <td>{{ $p->spec }}</td>
                        <td>{{ $p->measure }}</td>
                        <td>{{ Pricing::formatTaxRate($p->tax_rate_bp) }}</td>
                        <td><span class="src-badge {{ $p->source === '基础价' ? 'is-base' : '' }}">{{ $p->source }}</span></td>
                        <td class="num"><strong>{{ Billing::show($p->effective_price_cents) }}</strong></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
    @empty
        <p style="text-align:center;padding:36px 0;color:#52675b">当前暂无已定价的在售商品。</p>
    @endforelse

    <footer class="quote-foot">
        <span>说明：以上为含税参考执行价，最终结算以双方确认的订单及对账单为准。</span>
        <span>报价单编号：QT-{{ $unit->id }}-{{ str_replace('-', '', $day) }}</span>
    </footer>
</article>
</body></html>
