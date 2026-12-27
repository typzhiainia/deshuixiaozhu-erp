@php use App\Http\Controllers\TraceController; @endphp
<div class="page-head">
    <div>
        <h1>供应商资质与食安检测</h1>
        <p>集中存档营业执照、食品经营许可证、农残检测与质检报告，到期前 30 天自动预警，并同步至公开溯源页。</p>
    </div>
    <div class="page-head-actions">
        @if($suppliers->isNotEmpty())
            <button type="button" class="primary" data-drawer-open="drawer-cert">+ 上传资质/检测报告</button>
        @endif
    </div>
</div>

<form class="filter toolbar-inline" method="get" action="/admin/certificates">
    <label>供应商
        <select name="supplier_id">
            <option value="">全部供应商</option>
            @foreach($suppliers as $s)
                <option value="{{ $s->id }}" @selected($selectedSupplier === (int) $s->id)>{{ $s->name }}</option>
            @endforeach
        </select>
    </label>
    <label>效期状态
        <select name="filter">
            <option value="">全部</option>
            <option value="expiring" @selected($filter === 'expiring')>30天内临期（{{ $expiringCount }}）</option>
            <option value="expired" @selected($filter === 'expired')>已过期（{{ $expiredCount }}）</option>
        </select>
    </label>
    <button class="button">筛选</button>
</form>

<section class="panel">
    <div class="table-wrap">
        <table>
            <thead><tr><th>供应商</th><th>资质类型</th><th>证照编号</th><th>有效期至</th><th>附件</th><th>备注</th></tr></thead>
            <tbody>
            @forelse($certs as $c)
                @php
                    $isExpired = $c->expires_on && $c->expires_on < today()->toDateString();
                    $isSoon = $c->expires_on && !$isExpired && $c->expires_on <= today()->addDays(30)->toDateString();
                @endphp
                <tr>
                    <td><strong>{{ $c->supplier_name }}</strong></td>
                    <td>{{ $c->doc_type }}</td>
                    <td>{{ $c->doc_no ?: '—' }}</td>
                    <td>
                        @if($c->expires_on)
                            {{ $c->expires_on }}
                            @if($isExpired) <span class="tag cancelled">已过期</span>
                            @elseif($isSoon) <span class="tag submitted">临期</span>@endif
                        @else
                            <span class="muted">长期有效</span>
                        @endif
                    </td>
                    <td>
                        @if($c->file_path)
                            <a href="/admin/certificates/{{ $c->id }}/download" target="_blank" rel="noopener">查看附件</a>
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                    <td class="muted">{{ $c->note ?: '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty">暂无资质或检测报告记录。</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @include('pagination', ['pager' => $certs])
</section>

@if($suppliers->isNotEmpty())
<div class="ui-drawer" id="drawer-cert" @if($errors->hasAny(['supplier_id','doc_type','doc_no','expires_on','file','note'])) data-open="true" @else hidden @endif role="dialog" aria-modal="true" aria-labelledby="drawer-cert-title">
    <div class="ui-drawer-backdrop" data-drawer-close></div>
    <div class="ui-drawer-panel">
        <header class="ui-drawer-head">
            <h3 id="drawer-cert-title">上传供应商资质 / 检测报告</h3>
            <button type="button" class="ui-drawer-close" data-drawer-close aria-label="关闭">×</button>
        </header>
        <form method="post" action="/admin/certificates" enctype="multipart/form-data" class="ui-drawer-body">@csrf
            <div class="ui-drawer-fields">
                <label>供应商
                    <select name="supplier_id" required>
                        @foreach($suppliers as $s)
                            <option value="{{ $s->id }}" @selected((string) old('supplier_id', $selectedSupplier) === (string) $s->id)>{{ $s->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>资质类型
                    <select name="doc_type" required>
                        @foreach(TraceController::DOC_TYPES as $dt)
                            <option value="{{ $dt }}" @selected(old('doc_type') === $dt)>{{ $dt }}</option>
                        @endforeach
                    </select>
                </label>
                <label>证照 / 报告编号<input name="doc_no" maxlength="80" value="{{ old('doc_no') }}" placeholder="选填"></label>
                <label>有效期至（留空为长期）<input type="date" name="expires_on" value="{{ old('expires_on') }}"></label>
                <label>附件（PDF / 图片，选填）<input type="file" name="file" accept="application/pdf,image/jpeg,image/png,image/webp"></label>
                <label>备注<input name="note" maxlength="200" value="{{ old('note') }}" placeholder="如：批次农残快检合格"></label>
            </div>
            <footer class="ui-drawer-foot">
                <button type="button" class="button" data-drawer-close>取消</button>
                <button class="primary">保存资质</button>
            </footer>
        </form>
    </div>
</div>
@endif
