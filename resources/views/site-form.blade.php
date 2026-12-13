<form class="form-grid" method="post" action="/admin/supplier/sites">@csrf
    @if($site)
        <input type="hidden" name="id" value="{{ $site->id }}">
        <input type="hidden" name="unit_id" value="{{ $site->unit_id }}">
    @else
        <label>单位<select name="unit_id" required>@foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach</select></label>
    @endif
    <label>收货点名称<input name="name" maxlength="100" value="{{ $site->name??'' }}" required></label>
    <label>联系人<input name="contact" maxlength="60" value="{{ $site->contact??'' }}" required></label>
    <label>电话<input name="phone" maxlength="40" value="{{ $site->phone??'' }}" required></label>
    <label>地址<input name="address" maxlength="220" value="{{ $site->address??'' }}" required></label>
    <label>状态<select name="active"><option value="1">启用</option><option value="0" @selected($site && !$site->active)>停用</option></select></label>
    <div class="end"><button class="button">保存收货点</button></div>
</form>
