@php
$source = $channel === 'github' ? 'GitHub' : config('updates.server');
$current = (string) config('updates.version');
$newer = $latest && version_compare($latest['version'], $current, '>');
$checksPass = !in_array(false, $checks ?? [], true);
$ready = $newer && !empty($latest['ready']) && !empty($latest['digest']) && $checksPass;
@endphp
<div class="page-head">
    <div>
        <h1>版本更新</h1>
        <p>检查远程正式版并执行原子在线升级（需配置 UPDATE_ROOT），或向在线用户推送新版本即时刷新提醒。</p>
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
        <span>最近公告推送</span>
        <strong>{{ !empty($notice['published_at']) ? \Illuminate\Support\Str::limit($notice['published_at'], 16, '') : '暂未推送' }}</strong>
        <small>{{ !empty($notice['actor']) ? '操作人：'.$notice['actor'] : '更新代码后自动生效' }}</small>
    </div>
    <div class="saas-kpi-card">
        <span>远程发行版（{{ $source }}）</span>
        <strong>{{ $latest ? ($newer ? '发现 '.$latest['tag'] : '已是最新') : '未检查' }}</strong>
        <small>{{ $latest ? '检查于 '.$latest['checked'] : '可同步查看发行说明' }}</small>
    </div>
</section>

@if(!empty($pending))
<section class="panel">
    <h2>进行中的升级任务</h2>
    <p>目标版本 <strong>{{ $pending['tag'] ?? '—' }}</strong> · 当前阶段：<strong>{{ $pending['stage'] ?? '排队中' }}</strong> · 提交时间 {{ $pending['time'] ?? '—' }}</p>
    <p class="muted" style="font-size:13px;margin:0">任务由每分钟调度器（或手动执行 <code>php artisan procurement:update-run</code>）处理，超过 15 分钟未执行将自动作废。</p>
</section>
@endif

<section class="panel">
    <header class="panel-head-row">
        <div>
            <h2>{{ !$latest ? '远程正式版检查' : ($newer ? '发现新版本 '.$latest['tag'] : '远程发行说明 · 当前已是最新') }}</h2>
            <p class="panel-sub">当前更新源：{{ $source }}{{ $latest ? ' · 检查时间 '.$latest['checked'] : '' }}</p>
        </div>
        <form method="post" action="/admin/updates/check" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">@csrf
            <select name="channel" aria-label="更新源" style="width:auto;min-width:130px;height:36px;min-height:36px">
                <option value="official" @selected($channel==='official')>官方更新源</option>
                <option value="github" @selected($channel==='github')>GitHub</option>
            </select>
            <button class="button">检查更新</button>
        </form>
    </header>
    @if($latest)
        <div class="log-content log-content-full">{{ $latest['notes'] ?: '本次发布没有附加说明。' }}</div>
        @if($newer && (empty($latest['digest']) || empty($latest['ready'])))
            <p class="stock-warning" style="margin-top:8px">该版本尚未提供更新包或有效的 SHA-256 摘要，暂不可在线一键安装。</p>
        @endif
    @else
        <p class="muted" style="font-size:13.5px">点击右侧「检查更新」读取所选更新源的最新正式版与发行说明，系统不会自动安装。</p>
    @endif
    @if($channel==='github')
        <p style="margin-top:10px;font-size:13px"><a href="https://github.com/{{ config('updates.repository') }}/releases" target="_blank" rel="noopener">前往 GitHub Releases 查看全部发行记录 ↗</a></p>
    @else
        <p class="muted" style="margin-top:10px;font-size:13px">安装统计{{ config('updates.telemetry') ? '已开启（每日发送随机实例标识与版本号）' : '已关闭' }}。</p>
    @endif
</section>

<section class="panel">
    <header class="panel-head-row">
        <div>
            <h2>原子在线升级与环境检查</h2>
            <p class="panel-sub">升级前自动核对独立版本目录、磁盘空间、备份工具与代码完整性；失败自动回退至原版本和原库。</p>
        </div>
    </header>
    <div class="table-wrap"><table>
        <thead><tr><th>检查项</th><th>状态</th></tr></thead>
        <tbody>
        @foreach(($checks ?? []) as $name => $ok)
            <tr>
                <td>{{ $name }}</td>
                <td><span class="tag {{ $ok ? 'delivered' : 'submitted' }}">{{ $ok ? '通过' : '待配置' }}</span></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
    @if(!$checksPass)
        <p class="muted" style="font-size:13px;margin:10px 0 0">未启用独立升级目录（<code>UPDATE_ROOT</code>）时，仍可正常在服务器拉取代码并通过右上角推送客户端刷新弹窗；如需后台一键原子升级，请参照《安装与使用指南》完成首次启用。</p>
    @endif
    @if($ready && empty($pending))
        <form class="form-grid" method="post" action="/admin/updates/install" style="margin-top:14px">@csrf
            <input type="hidden" name="channel" value="{{ $channel }}">
            <input type="hidden" name="tag" value="{{ $latest['tag'] }}">
            <label>当前管理员密码<input type="password" autocomplete="current-password" required name="current_password" placeholder="输入密码确认升级"></label>
            <label style="display:flex;align-items:center;gap:8px;padding-top:22px">
                <input type="checkbox" name="confirm" value="1" required style="width:auto;min-height:auto">
                <span>已安排维护时间并暂停外部写入，同意自动备份后升级</span>
            </label>
            <div class="end"><button class="primary">从 {{ $source }} 升级到 {{ $latest['tag'] }}</button></div>
        </form>
    @endif
</section>

<section class="panel">
    <header class="panel-head-row">
        <div>
            <h2>在线端刷新提醒</h2>
            <p class="panel-sub">当服务器完成更新或修改静态资源后，在线浏览器会在 60 秒内弹出「系统已更新，立即刷新」提示。</p>
        </div>
        <button type="button" class="button"
                data-drawer-open="drawer-publish-notice"
                data-drawer-title="推送新版本刷新提醒">推送刷新弹窗</button>
    </header>
    @if(!empty($notice['notes']))
        <div class="drawer-tip" style="margin-top:4px">
            <strong>当前发版公告（V{{ $notice['version'] }}）：</strong>{{ $notice['notes'] }}
        </div>
    @else
        <p class="muted" style="font-size:13.5px;margin:0">如需主动向所有在线员工和客户展示本次更新说明，点击「推送刷新弹窗」填写即可。</p>
    @endif
</section>

<section class="panel">
    <header class="panel-head-row">
        <div>
            <h2>升级与发版记录</h2>
            <p class="panel-sub">保留最近 100 条在线升级结果与发版通知记录。</p>
        </div>
    </header>
    <div class="table-wrap"><table>
        <thead><tr><th>完成时间</th><th>版本变更</th><th>操作人</th><th>状态 / 结果</th><th>备份 / 说明</th></tr></thead>
        <tbody>
        @forelse($history as $row)
            <tr>
                <td>{{ $row['finished'] ?? '—' }}</td>
                <td><strong>{{ $row['tag'] ?? '—' }}</strong> <small class="muted">(原 V{{ $row['from'] ?? $current }})</small></td>
                <td>{{ is_numeric($row['actor'] ?? null) ? '#'.$row['actor'] : ($row['actor'] ?? '—') }}</td>
                <td><span class="tag {{ !empty($row['failed']) ? 'cancelled' : 'delivered' }}">{{ $row['stage'] ?? '已完成' }}</span></td>
                <td class="muted">{{ ($row['backup'] ?? '') ?: (($row['detail'] ?? '') ?: '—') }}@if(!empty($row['backup']) && !empty($row['detail'])) · {{ $row['detail'] }}@endif</td>
            </tr>
        @empty
            <tr><td colspan="5">暂无升级或发版推送记录。</td></tr>
        @endforelse
        </tbody>
    </table></div>
</section>

<div class="ui-drawer" id="drawer-publish-notice" @if($errors->hasAny(['version','notes'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-pub-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-pub-title">推送新版本刷新提醒</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/updates/notice" class="ui-drawer-body">@csrf
            <div class="ui-drawer-fields">
                <p class="drawer-tip">提交后，所有正在使用系统的管理员、配送员和采购单位浏览器将在 60 秒内弹出「系统已更新 · 立即刷新」提示。</p>
                <label>公告展示版本号
                    <input name="version" required maxlength="30" value="{{ old('version', $current) }}" placeholder="如：1.4.3">
                </label>
                <label>更新内容简述（将展示在用户弹窗中，选填）
                    <textarea name="notes" rows="3" maxlength="300" placeholder="如：新增智能补货缺口、仓库分拣单与可视化盘点">{{ old('notes', $notice['notes'] ?? '') }}</textarea>
                </label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button type="button" class="button" data-preview-update>先预览弹窗</button>
                <button class="primary">立即推送提醒</button>
            </footer>
        </form>
    </div>
</div>
