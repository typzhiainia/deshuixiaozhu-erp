@php
    $batchesEditable = ($canFulfill ?? false) && $order->status === 'submitted' && !$order->statement_id;
@endphp
<section class="panel no-print">
    <h2>批次与质检凭证</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>商品</th><th>批号 / 序列号</th><th>数量</th><th>有效期至</th><th>质检 / 随货凭证</th><th>操作</th></tr></thead>
        <tbody>
        @forelse($batches as $batch)
            <tr><td>{{ $lines->firstWhere('id',$batch->order_line_id)?->name ?? '已删除商品' }}</td><td>{{ $batch->lot }}</td>
            <td>{{ \App\Services\Quantity::show($batch->quantity) }}</td><td>{{ $batch->expires_on ?: '长期 / 不限' }}</td>
            <td>@if($batch->document_path)<a href="/admin/supplier/batches/{{ $batch->id }}/document">下载</a> · @endif<a href="/admin/supplier/batches/{{ $batch->id }}/label" target="_blank" rel="noopener">标签</a> · <a href="/trace/{{ rawurlencode($batch->lot) }}" target="_blank" rel="noopener">溯源</a></td>
            <td>@if($batchesEditable)
                <form method="post" action="/admin/orders/{{ $order->id }}/batches/{{ $batch->id }}/remove" class="filter">@csrf
                    <input name="reason" required maxlength="200" placeholder="撤销原因" aria-label="撤销原因"><button class="danger">撤销批次</button>
                </form>
            @endif</td></tr>
        @empty<tr><td colspan="6">暂无批次。</td></tr>@endforelse
        </tbody>
    </table></div>
    @if($batchesEditable)
    <form class="form-grid" method="post" enctype="multipart/form-data" action="/admin/orders/{{ $order->id }}/batches">@csrf
        <label>订单商品<select name="line_id" required>
            @foreach($lines->where('requested','>',0) as $line)
                <option value="{{ $line->id }}">{{ $line->name }} · {{ $line->measure }}{{ $line->trace_required ? '（必填批次）' : '' }}{{ !empty($line->expiry_required) ? '（必填效期）' : '' }}</option>
            @endforeach
        </select></label>
        <label>批号 / 生产序列号<input name="lot" maxlength="80" required></label>
        <label>批次数量<input name="quantity" type="number" min="0.01" max="999999.99" step="0.01" required></label>
        <label>有效期至（无保质期商品可留空）<input name="expires_on" type="date" min="{{ $order->delivery_date }}"></label>
        <label>合格证 / 质检凭证（PDF，选填）<input name="pdf" type="file" accept="application/pdf"></label>
        <div class="end"><button class="primary">添加批次</button></div>
    </form>
    @endif
</section>
