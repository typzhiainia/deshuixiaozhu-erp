@php
use App\Services\Quantity;
$brandName = \App\Services\SystemSettings::get('company_name') ?: config('app.name');
$grouped = $summary->groupBy('category');
@endphp
<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">
<title>仓库汇总分拣配货单 · {{ $day }} · {{ $brandName }}</title>
<link rel="stylesheet" href="/assets/delivery-print.css?v=2" media="print">
<script src="/assets/app.js?v=27" defer></script>
<style>
body{font:15px/1.55 system-ui,-apple-system,sans-serif;margin:24px auto;max-width:1020px;padding:0 16px;color:#16241c}
.print-toolbar{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:12px 16px;background:#f3f8f5;border:1px solid #cce0d3;border-radius:10px;margin-bottom:20px}
.print-toolbar a,.print-toolbar button{padding:7px 14px;border-radius:7px;border:1px solid #b5c9bc;background:#fff;color:#16241c;text-decoration:none;cursor:pointer;font-size:14px}
.print-toolbar button.primary{background:#0c8a44;border-color:#0c8a44;color:#fff;font-weight:600}
.picklist-sheet{border:1px solid #b5c9bc;border-radius:8px;padding:24px;background:#fff}
.picklist-head{display:flex;justify-content:space-between;align-items:flex-end;border-bottom:2px solid #16241c;padding-bottom:12px;margin-bottom:16px}
.picklist-head h1{margin:0;font-size:22px}
.picklist-meta{font-size:13.5px;color:#3f5247}
.cat-block{margin-top:18px}
.cat-block h2{font-size:15px;margin:0 0 8px;padding:4px 10px;background:#eef5f0;border-left:4px solid #0c8a44}
table{width:100%;border-collapse:collapse;font-size:13.5px}
th,td{border:1px solid #9ab0a2;padding:7px 9px;text-align:left;vertical-align:top}
th{background:#f5f9f6;font-weight:600}
td.num,th.num{text-align:right;white-space:nowrap}
td.check,th.check{text-align:center;width:48px}
.alloc-list{font-size:13px;color:#27382e;line-height:1.5}
.alloc-chip{display:inline-block;margin:1px 10px 1px 0}
.picklist-foot{display:flex;justify-content:space-between;margin-top:24px;font-size:14px;padding-top:10px}
@media screen{.table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch}}
@media print{
    body{margin:0;padding:0;max-width:none}
    .print-toolbar{display:none}
    .picklist-sheet{border:none;padding:0}
    .cat-block{break-inside:avoid}
}
</style></head><body>
<div class="print-toolbar">
    <a href="/admin/summary?day={{ $day }}">← 返回采购汇总</a>
    <button type="button" class="primary" data-print>打印仓库分拣单</button>
    <a href="/admin/export?day={{ $day }}">导出采购与补货 Excel</a>
    <span style="margin-left:auto;font-size:13px;color:#52675b">交付日期：<strong>{{ $day }}</strong> · 共 {{ $orders->count() }} 张有效订单、{{ $summary->count() }} 种商品</span>
</div>

<article class="picklist-sheet" aria-label="仓库汇总分拣配货单">
    <header class="picklist-head">
        <div>
            <h1>{{ $brandName }} · 仓库汇总分拣配货单</h1>
            <div class="picklist-meta">按商品汇总拣货总量，并按各客户/收货点分播装筐</div>
        </div>
        <div class="picklist-meta" style="text-align:right">
            <div>交付日期：<strong>{{ $day }}</strong></div>
            <div>有效订单：<strong>{{ $orders->count() }} 单</strong>（{{ $orders->unique('unit_id')->count() }} 家客户）</div>
        </div>
    </header>

    @forelse($grouped as $category => $items)
        <section class="cat-block">
            <h2>{{ $category }}（{{ $items->count() }} 种）</h2>
            <div class="table-wrap"><table>
                <thead>
                    <tr>
                        <th style="width:38px">序号</th>
                        <th>商品名称 / 编码</th>
                        <th>规格</th>
                        <th class="num">应拣总量</th>
                        <th>各客户 / 收货点分播明细</th>
                        <th class="check">核对</th>
                    </tr>
                </thead>
                <tbody>
                @foreach($items as $row)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td><strong>{{ $row->name }}</strong>@if($row->sku)<br><small style="color:#52675b">{{ $row->sku }}</small>@endif</td>
                        <td>{{ $row->spec }}</td>
                        <td class="num"><strong>{{ Quantity::show($row->total) }} {{ $row->measure }}</strong></td>
                        <td class="alloc-list">
                            @foreach($row->allocations as $alloc)
                                <span class="alloc-chip">□ {{ $alloc['customer'] }}：<strong>{{ Quantity::show($alloc['quantity']) }}</strong> {{ $row->measure }}</span>
                            @endforeach
                        </td>
                        <td class="check">□</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
    @empty
        <p style="text-align:center;padding:36px 0;color:#52675b">{{ $day }} 暂无待分拣的有效订单。</p>
    @endforelse

    <footer class="picklist-foot">
        <span>仓管拣货人签字：__________________</span>
        <span>复核人签字：__________________</span>
        <span>打印时间：{{ now()->format('Y-m-d H:i') }}</span>
    </footer>
</article>
</body></html>
