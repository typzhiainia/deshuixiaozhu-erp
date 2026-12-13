<div class="page-head">
    <div><h1>采购计划</h1><p>从商品采购页保存常用清单。套用后可调整数量、日期和收货点，再提交订单。</p></div>
    <a class="primary button" href="/catalog#order-basket">新建采购计划</a>
</div>
<section class="report-section">
    <div class="table-wrap"><table>
        <thead><tr><th>计划名称</th><th>建议配送日</th><th>商品</th><th>状态</th><th>下次可用日期</th><th>操作</th></tr></thead>
        <tbody>
        @forelse($plans as $plan)
            <tr>
                <td data-label="计划名称"><strong>{{ $plan->name }}</strong></td>
                <td data-label="配送日">{{ $plan->weekday ? ['周一','周二','周三','周四','周五','周六','周日'][$plan->weekday-1] : '按需采购' }}</td>
                <td data-label="商品">{{ $plan->item_count }} 种</td>
                <td data-label="状态"><span class="tag {{ $plan->active?'delivered':'submitted' }}">{{ $plan->active?'已启用':'已暂停' }}</span></td>
                <td data-label="下次可用日期">{{ $plan->active ? $plan->next_date : '—' }}</td>
                <td data-label="操作"><div class="row-actions">
                    @if($plan->active)<a href="/catalog?plan={{ $plan->id }}">套用下单</a>@endif
                    <a href="/catalog?edit_plan={{ $plan->id }}">编辑计划</a>
                    <form method="post" action="/plans/{{ $plan->id }}/active">@csrf
                        <input type="hidden" name="active" value="{{ $plan->active?0:1 }}">
                        <button class="quiet">{{ $plan->active?'暂停':'启用' }}</button>
                    </form>
                </div></td>
            </tr>
        @empty
            <tr><td colspan="6">
                @include('portal-pages.empty-state',[
                    'emptyTitle'=>'还没有采购计划',
                    'emptyText'=>'把常订商品加入采购清单，再保存为计划，下次可直接套用。',
                    'emptyAction'=>'/catalog',
                    'emptyActionText'=>'去选商品',
                    'emptyIcon'=>'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10.2h18"/>',
                ])
            </td></tr>
        @endforelse
        </tbody>
    </table></div>
    @include('pagination',['pager'=>$plans])
</section>
