@php
$source = $channel === 'github' ? 'GitHub' : config('updates.server');
$current = $buildInfo['version'] ?? config('updates.version');
$newer = $latest && version_compare($latest['version'], $current, '>');
@endphp
<div class="page-head">
    <div>
        <h1>版本更新</h1>
        <p>当前为服务器统一发版模式：服务器代码更新或推送发版提醒后，在线用户将自动收到「立即刷新」弹窗。</p>
    </div>
    <div class="page-head-actions">
        <button type="button" class="primary"
                data-drawer-open="drawer-publish-notice"
                data-drawer-title="推送新版本刷新提醒">+ 推送更新弹窗</button>
    </div>
</div>

<section class="saas-kpi-grid" aria-label="系统版本状态">
    <div class="saas-kpi-card is-accent">
        <span>当前运行版本</span>
        <strong>V{{ $current }}</strong>
        <small>构建指纹 {{ $buildInfo['build'] ?? '—' }}</small>
    </div>
    <div class="saas-kpi-card">
        <span>在线端更新检测</span>
        <strong class="is-positive">自动检测中</strong>
        <small>每 60 秒及切回标签页时静默检查</small>
    </div>
    <div class="saas-kpi-card">
        <span>最近推送时间</span>
        <strong>{{ !empty($notice['published_at']) ? \Illuminate\Support\Str::limit($notice['published_at'], 16, '') : '暂未推送' }}</strong>
        <small>{{ !empty($notice['actor']) ? '操作人：'.$notice['actor'] : '更新代码后自动生效' }}</small>
    </div>
    <div class="saas-kpi-card">
        <span>远程发行版（{{ $source }}）</span>
        <strong>{{ $latest ? ($newer ? '发现 '.$latest['tag'] : '已是最新') : '未检查' }}</strong>
        <small>{{ $latest ? '检查于 '.$latest['checked'] : '可同步查看发行说明' }}</small>
    </div>
</section>

<section class="panel">
    <header class="panel-head-row">
        <div>
            <h2>在线发版工作流</h2>
            <p class="panel-sub">当你在服务器拉取新代码或修改前端资源后，在线用户的浏览器会在 60 秒内弹出「系统已更新，立即刷新」提示，无需人工清理缓存。</p>
        </div>
        <button type="button" class="button"
                data-drawer-open="drawer-publish-notice"
                data-drawer-title="推送新版本刷新提醒">立即推送更新提醒</button>
    </header>
    @if(!empty($notice['notes']))
        <div class="drawer-tip" style="margin-top:4px">
            <strong>当前发版公告（V{{ $notice['version'] }}）：</strong>{{ $notice['notes'] }}
        </div>
    @else
        <p class="muted" style="font-size:13.5px;margin:0">提示：如果你希望更新后主动向所有在线员工和客户展示本次更新内容，点击右上角「+ 推送更新弹窗」填写简要说明即可。</p>
    @endif
</section>

<section class="panel">
    <header class="panel-head-row">
        <div>
            <h2>{{ !$latest ? '远程发行说明' : ($newer ? '远程发现新版本 '.$latest['tag'] : '远程发行说明 · 已是最新') }}</h2>
            <p class="panel-sub">当前更新源：{{ $source }}{{ $latest ? ' · 检查时间 '.$latest['checked'] : '' }}</p>
        </div>
        <form method="post" action="/admin/updates/check" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">@csrf
            <select name="channel" aria-label="更新源" style="width:auto;min-width:130px;height:36px;min-height:36px">
                <option value="official" @selected($channel==='official')>官方更新源</option>
                <option value="github" @selected($channel==='github')>GitHub</option>
            </select>
            <button class="button">同步发行说明</button>
        </form>
    </header>
    @if($latest)
        <div class="log-content log-content-full">{{ $latest['notes'] ?: '本次发布没有附加说明。' }}</div>
    @else
        <p class="muted" style="font-size:13.5px">点击右侧「同步发行说明」可查看最新发行日志。</p>
    @endif
    @if($channel==='github')
        <p style="margin-top:10px;font-size:13px"><a href="https://github.com/{{ config('updates.repository') }}/releases" target="_blank" rel="noopener">前往 GitHub Releases 查看全部发行记录 ↗</a></p>
    @endif
</section>

<section class="panel">
    <header class="panel-head-row">
        <div>
            <h2>发版与推送记录</h2>
            <p class="panel-sub">记录向在线端推送的版本更新通知。</p>
        </div>
    </header>
    <div class="table-wrap"><table>
        <thead><tr><th>推送时间</th><th>版本</th><th>操作人</th><th>状态</th><th>更新说明</th></tr></thead>
        <tbody>
        @forelse($history as $row)
            <tr>
                <td>{{ $row['finished'] ?? '—' }}</td>
                <td><strong>{{ $row['tag'] ?? '—' }}</strong> <small class="muted">(原 V{{ $row['from'] ?? $current }})</small></td>
                <td>{{ $row['actor'] ?? '—' }}</td>
                <td><span class="tag delivered">{{ $row['stage'] ?? '已推送' }}</span></td>
                <td class="muted">{{ $row['detail'] ?? '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="5">暂无发版推送记录。</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>

<div class="ui-drawer" id="drawer-publish-notice" hidden role="dialog" aria-modal="true" aria-labelledby="drawer-pub-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-pub-title">推送新版本刷新提醒</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/updates/notice" class="ui-drawer-body">@csrf
            <div class="ui-drawer-fields">
                <p class="drawer-tip">提交后，所有正在使用系统的管理员、配送员和采购单位浏览器将在 60 秒内弹出「系统已更新 · 立即刷新」提示。</p>
                <label>发布版本号
                    <input name="version" required maxlength="30" value="{{ old('version', $current) }}" placeholder="如：1.3.5">
                </label>
                <label>更新内容简述（将展示在用户弹窗中，选填）
                    <textarea name="notes" rows="3" maxlength="300" placeholder="如：优化了对账单导出速度与订单列表体验">{{ old('notes', $notice['notes'] ?? '') }}</textarea>
                </label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">立即推送提醒</button>
            </footer>
        </form>
    </div>
</div>
