@php
$defaultTax = \App\Services\Quantity::show($p->tax_rate_bp ?? \App\Services\SystemSettings::get('default_tax_rate_bp'));
@endphp
<form method="post" action="/admin/products" class="form-grid" enctype="multipart/form-data">@csrf
@if($p)<input type="hidden" name="id" value="{{ $p->id }}">@endif
<label>商品名称<input name="name" value="{{ $p->name??'' }}" maxlength="80" required></label>
<label>商品编码（SKU，选填且唯一）<input name="sku" value="{{ $p->sku??'' }}" maxlength="40" placeholder="如：SKU-1001"></label>
<label>商品条形码（选填，支持扫码搜索）<input name="barcode" value="{{ $p->barcode??'' }}" maxlength="40" placeholder="如：6901234567890"></label>
<label>分类<input name="category" value="{{ $p->category??'' }}" maxlength="40" list="preset-categories" required></label>
<label>规格型号<input name="spec" value="{{ $p->spec??'' }}" maxlength="80" required></label>
<label>计量单位<input name="measure" value="{{ $p->measure??'' }}" maxlength="12" required></label>
<label>含税单价（元，留空为待定价）<input name="price" type="number" min="0" max="999999.99" step="0.01" placeholder="留空表示待定价" value="{{ isset($p->price_cents)?\App\Services\Quantity::show($p->price_cents):'' }}"></label>
<label>税率（%）<input name="tax_rate" type="number" min="0" max="100" step="0.01" value="{{ $defaultTax }}"></label>
<label>可订状态<select name="active"><option value="1" @selected($p->active??true)>可订</option><option value="0" @selected($p && !$p->active)>下架</option></select></label>
<label>批次追溯<select name="trace_required">
<option value="0">按需登记</option><option value="1" @selected($p->trace_required??false)>实送时必填</option>
</select></label>
<label>效期 / 保质期管理<select name="expiry_required">
<option value="0">不限效期（批次有效期选填）</option><option value="1" @selected($p->expiry_required??false)>必填效期（食品/医用等有保质期）</option>
</select></label>
<div class="image-field" data-image-field>
<label>商品图片
<input type="file" name="image" accept="image/jpeg,image/png,image/webp" data-image-input>
</label>
<input type="hidden" name="remove_image" value="0" data-image-remove-input>
<small data-image-status>JPG、PNG 或 WebP，最大 {{ rtrim(rtrim(number_format(min(5, \Illuminate\Http\UploadedFile::getMaxFilesize() / 1048576), 2, '.', ''), '0'), '.') }} MB，选图后可在线裁剪、旋转并自动压缩。</small>
<div class="image-preview-row">
@if(!empty($p->image))
<img data-image-preview src="{{ str_starts_with($p->image, 'product-images/') ? '/'.$p->image : '/assets/produce/'.$p->image.'.webp' }}" alt="商品图片预览" width="120" height="90" loading="lazy">
@else
<img data-image-preview hidden alt="商品图片预览" width="120" height="90">
@endif
<div class="image-preview-actions">
<button type="button" class="button" data-image-edit @if(empty($p->image)) hidden @endif>裁剪 / 旋转</button>
<button type="button" class="danger" data-image-remove @if(empty($p->image)) hidden @endif>移除图片</button>
</div>
</div>
</div>
<div class="end"><button class="primary">保存商品</button></div>
</form>
