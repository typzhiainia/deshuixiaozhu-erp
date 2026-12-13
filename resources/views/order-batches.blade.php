<section class="panel no-print">
    <h2>配送批次</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>商品</th><th>批次</th><th>数量</th><th>有效期至</th><th>凭证</th><th>操作</th></tr></thead>
        <tbody>
        @forelse($batches as $batch)
            <tr><td>{{ $lines->firstWhere('id',$batch->order_line_id)->name }}</td><td>{{ $batch->lot }}</td>
            <td>{{ \App\Services\Quantity::show($batch->quantity) }}</td><td>{{ $batch->expires_on }}</td>
            <td>@if($batch->document_path)<a href="/admin/supplier/batches/{{ $batch->id }}/document">下载</a>@else—@endif</td>
            <td>@if($deliverable)
                <form method="post" action="/admin/orders/{{ $order->id }}/batches/{{ $batch->id }}/remove" class="filter">@csrf
                    <input name="reason" required maxlength="200" placeholder="撤销原因" aria-label="撤销原因"><button class="danger">撤销批次</button>
                </form>
            @endif</td></tr>
        @empty<tr><td colspan="6">暂无批次。</td></tr>@endforelse
        </tbody>
    </table></div>
    @if($deliverable)
    <form class="form-grid" method="post" enctype="multipart/form-data" action="/admin/orders/{{ $order->id }}/batches">@csrf
        <label>订单商品<select name="line_id" required>
            @foreach($lines->where('requested','>',0) as $line)
                <option value="{{ $line->id }}">{{ $line->name }} · {{ $line->measure }}{{ $line->trace_required ? '（必填批次）' : '' }}</option>
            @endforeach
        </select></label>
        <label>批次号<input name="lot" maxlength="80" required></label>
        <label>批次数量<input name="quantity" type="number" min="0.01" max="999999.99" step="0.01" required></label>
        <label>有效期至<input name="expires_on" type="date" min="{{ $order->delivery_date }}" required></label>
        <label>随货凭证（PDF，选填）<input name="pdf" type="file" accept="application/pdf"></label>
        <div class="end"><button class="primary">添加批次</button></div>
    </form>
    @endif
</section>
