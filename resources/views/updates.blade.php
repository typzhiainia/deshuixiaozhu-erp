@php
$source = $channel === 'github' ? 'GitHub' : config('updates.server');
$current = config('updates.version');
$newer = $latest && version_compare($latest['version'],$current,'>');
$ready = $newer && !empty($latest['digest']) && $latest['ready'] && !in_array(false,$checks,true);
@endphp
<div class="page-head">
    <div><h1>版本更新</h1><p>当前版本 V{{ $current }} · 更新源 {{ $source }}</p></div>
    <form method="post" action="/admin/updates/check">@csrf
        <label>更新源<select name="channel" @disabled($pending)>
            <option value="official" @selected($channel==='official')>官方更新源</option>
            <option value="github" @selected($channel==='github')>GitHub</option>
        </select></label>
        <button class="primary" @disabled($pending)>检查更新</button></form>
</div>
@if($pending)
<section class="panel" role="status">
    <h2>{{ $pending['tag'] }} · {{ $pending['stage'] }}</h2>
    <p>升级期间可能短暂暂停访问。关闭页面不会取消任务。</p>
    <p id="update-progress">正在等待服务器返回进度…</p>
    <script>
    setInterval(async () => {
        try {
            const response = await fetch('/admin/updates',{cache:'no-store'});
            if (response.status === 503) {
                document.getElementById('update-progress').textContent='系统维护中，正在备份、迁移或验证数据。';
            } else if (response.ok) location.reload();
        } catch {}
    }, 5000);
    </script>
</section>
@endif
<section class="panel">
    <h2>{{ !$latest ? '尚未检查' : ($newer ? '发现新版本 '.$latest['tag'] : '当前版本无需更新') }}</h2>
    @if($latest)
        <p>正式版 {{ $latest['tag'] }} · 检查时间 {{ $latest['checked'] }}</p>
        <div style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:18rem;overflow:auto">{{ $latest['notes'] ?: '本次发布没有附加说明。' }}</div>
        @if($newer && !$ready && (empty($latest['digest']) || !$latest['ready']))<p>该版本尚未提供更新包或有效的 SHA-256 摘要，无法在线安装。</p>@endif
    @else
        <p>点击「检查更新」读取当前更新源的最新正式版。系统不会自动安装。</p>
    @endif
    @if($channel==='github')<p><a href="https://github.com/{{ config('updates.repository') }}/releases" target="_blank" rel="noopener">查看发行记录 ↗</a></p>@else<p>安装统计{{ config('updates.telemetry') ? '已开启，每日发送随机实例标识与版本号' : '已关闭' }}。</p>@endif
</section>
<section class="panel">
    <h2>升级前检查</h2>
    <div class="table-wrap"><table><tbody>
    @foreach($checks as $name=>$ok)
        <tr><td>{{ $name }}</td><td style="color:{{ $ok?'#08623e':'#964700' }}">{{ $ok?'通过':'待处理' }}</td></tr>
    @endforeach
    </tbody></table></div>
    @if(in_array(false,$checks,true))
        <p>请按安装指南配置升级目录和每分钟调度任务。未启用在线升级时，仍可手动更新。</p>
    @endif
    @if($ready && !$pending)
    <form class="stack" method="post" action="/admin/updates/install">@csrf
        <input type="hidden" name="channel" value="{{ $channel }}">
        <input type="hidden" name="tag" value="{{ $latest['tag'] }}">
        <label>管理员密码<input type="password" autocomplete="current-password" required name="current_password"></label>
        <label><input type="checkbox" name="confirm" value="1" required> 已安排维护时间并暂停外部写入，同意备份后升级。</label>
        <button class="primary">从 {{ $source }} 升级到 {{ $latest['tag'] }}</button>
    </form>
    @endif
</section>
<section class="panel"><h2>更新记录</h2>
<div class="table-wrap"><table>
<thead><tr><th>结束时间</th><th>版本</th><th>操作人</th><th>结果</th><th>备份编号</th></tr></thead>
<tbody>@forelse($history as $row)
<tr><td>{{ $row['finished'] }}</td><td>V{{ $row['from'] }} → {{ $row['tag'] }}</td><td>#{{ $row['actor'] }}</td><td>{{ $row['stage'] }}@if(isset($row['detail']))<br><small>{{ $row['detail'] }}</small>@endif</td><td>{{ $row['backup'] ?? '—' }}</td></tr>
@empty<tr><td colspan="5">暂无升级记录。</td></tr>@endforelse</tbody>
</table></div></section>
