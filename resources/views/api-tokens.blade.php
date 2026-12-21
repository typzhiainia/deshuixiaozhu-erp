<div class="page-head">
    <div>
        <h1>开放 REST API</h1>
        <p>为第三方小程序、BI 看板、n8n / Dify 自动化脚本或财务软件提供只读数据接口（Bearer Token 鉴权）。</p>
    </div>
    <div class="page-head-actions">
        <button type="button" class="primary" data-drawer-open="drawer-api-token">+ 创建 API Token</button>
    </div>
</div>

@if(!empty($newPlainToken))
<section class="panel" style="border-color:#0b7a3c;background:#e8f5ed">
    <h2 style="margin:0 0 6px;color:#0b6e35">新创建的 API Token（仅显示这一次，请立即复制保存）</h2>
    <code style="display:block;padding:10px 12px;background:#fff;border-radius:6px;word-break:break-all;font-size:14px">{{ $newPlainToken }}</code>
</section>
@endif

<section class="panel">
    <h2>接口端点说明</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>方法与路径</th><th>说明</th><th>认证方式</th></tr></thead>
            <tbody>
                <tr><td><code>GET /api/v1/products?q=</code></td><td>获取在售商品列表（支持名称/SKU/条码搜索）</td><td>Bearer Token</td></tr>
                <tr><td><code>GET /api/v1/units</code></td><td>获取客户单位列表（含路线、折扣、信用额度）</td><td>Bearer Token</td></tr>
                <tr><td><code>GET /api/v1/suppliers</code></td><td>获取上游供应商档案列表</td><td>Bearer Token</td></tr>
                <tr><td><code>GET /api/v1/orders?day=&amp;status=&amp;unit_id=</code></td><td>获取订单列表（支持按日期/状态/客户筛选）</td><td>Bearer Token</td></tr>
                <tr><td><code>GET /api/v1/orders/{id}</code></td><td>获取单笔订单详情及商品明细</td><td>Bearer Token</td></tr>
                <tr><td><code>POST /api/v1/orders</code></td><td>外部创建订货单（支持幂等 <code>token</code>，自动匹配合同价/折扣）</td><td>Bearer Token</td></tr>
                <tr><td><code>GET /api/v1/stock</code></td><td>获取各商品当前库存结存与库存价值</td><td>Bearer Token</td></tr>
                <tr><td><code>GET /api/v1/statements?period=YYYY-MM</code></td><td>获取月度对账单汇总列表</td><td>Bearer Token</td></tr>
                <tr><td><code>GET /api/v1/returns?month=YYYY-MM</code></td><td>获取售后退货/折让单列表</td><td>Bearer Token</td></tr>
                <tr><td><code>GET /api/v1/containers</code></td><td>获取客户周转筐/托盘借还结存汇总</td><td>Bearer Token</td></tr>
            </tbody>
        </table>
    </div>
</section>

<section class="panel">
    <h2>已签发 Token</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>名称</th><th>前缀</th><th>创建人</th><th>最近使用</th><th>状态</th><th>操作</th></tr></thead>
            <tbody>
            @forelse($tokens as $t)
                <tr>
                    <td><strong>{{ $t->name }}</strong></td>
                    <td><code>{{ $t->prefix }}…</code></td>
                    <td>{{ $t->actor }}</td>
                    <td class="muted">{{ $t->last_used_at ?: '从未使用' }}</td>
                    <td>
                        @if($t->revoked_at)
                            <span class="tag cancelled">已吊销</span>
                        @else
                            <span class="tag delivered">有效</span>
                        @endif
                    </td>
                    <td>
                        @if(!$t->revoked_at)
                            <form method="post" action="/admin/api-tokens/{{ $t->id }}/revoke" data-confirm="吊销后外部调用将立即返回 401，确定吊销？">@csrf
                                <button class="row-action-btn is-danger">吊销</button>
                            </form>
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty">暂未创建任何 API Token。</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>

<div class="ui-drawer" id="drawer-api-token" hidden role="dialog" aria-modal="true" aria-labelledby="drawer-api-token-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-api-token-title">创建 API Token</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/api-tokens" class="ui-drawer-body">@csrf
            <div class="ui-drawer-fields">
                <label>Token 名称<input name="name" maxlength="80" required placeholder="如：BI 看板同步、n8n 自动化"></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">确认创建</button>
            </footer>
        </form>
    </div>
</div>
