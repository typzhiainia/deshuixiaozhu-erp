<article class="delivery-slip" aria-label="打印送货单">
    <header><h1>{{ \App\Services\SystemSettings::get('company_name') }} · 送货/出库单</h1><p>订单编号　{{ $order->number }}　｜　{{ \App\Services\SystemSettings::FULFILLMENT_METHODS[$order->fulfillment_method ?? 'delivery'] ?? '自有车队配送' }}　｜　{{ $status[\App\Services\OrderRecords::progress($order)] }}</p></header>
    <dl>
        <dt>收货单位</dt><dd>{{ $order->unit_name }}</dd><dt>交付日期</dt><dd>{{ $order->delivery_date }}</dd>
        <dt>收货人</dt><dd>{{ $order->contact }}</dd><dt>联系电话</dt><dd>{{ $order->phone }}</dd>
        <dt>收货地址</dt><dd class="wide">{{ $order->delivery_site_name ? $order->delivery_site_name.' · ' : '' }}{{ $order->address }}</dd>
        @if(!empty($order->carrier) || !empty($order->tracking_number))
        <dt>物流信息</dt><dd class="wide">{{ trim(($order->carrier ?? '').' '.($order->tracking_number ?? '')) }}</dd>
        @endif
    </dl>
    <table>
        <thead><tr><th>序号</th><th>商品编码</th><th>商品名称</th><th>规格</th><th>单位</th><th>订购数量</th><th>实送数量</th></tr></thead>
        <tbody>
        @foreach($lines->where('requested','>',0) as $line)
            <tr><td>{{ $loop->iteration }}</td><td>{{ $line->sku ?? '—' }}</td><td>{{ $line->name }}</td><td>{{ $line->spec }}</td><td>{{ $line->measure }}</td><td>{{ \App\Services\Quantity::show($line->requested) }}</td><td>{{ $line->actual === null ? '' : \App\Services\Quantity::show($line->actual) }}</td></tr>
        @endforeach
        </tbody>
    </table>
    @if($order->note)<p class="slip-note">订货备注　{{ $order->note }}</p>@endif
    <footer>经办/配送签字 __________________　　 收货人签字 __________________</footer>
</article>
