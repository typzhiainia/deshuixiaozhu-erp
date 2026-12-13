<form method="post" action="/admin/staff" class="form-grid">@csrf
    @if($staff)
        <input type="hidden" name="id" value="{{ $staff->id }}">
        <input type="hidden" name="role" value="{{ $staff->role }}">
        @if($staff->unit_id)<input type="hidden" name="unit_id" value="{{ $staff->unit_id }}">@endif
    @else
        <label>岗位<select name="role">@foreach(\App\Models\User::STAFF_ROLES as $value=>$label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></label>
        <label>所属采购单位（单位财务必选）<select name="unit_id"><option value="">请选择</option>@foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach</select></label>
    @endif
    <label>姓名<input name="name" required maxlength="60" value="{{ $staff?->name }}"></label>
    <label>登录账号<input name="username" required maxlength="60" value="{{ $staff?->username }}" autocomplete="off"></label>
    <label>{{ $staff?'重设密码（选填）':'初始密码' }}<input name="account_password" type="password" minlength="10" maxlength="72" autocomplete="new-password" @required(!$staff)></label>
    <label>账号状态<select name="active"><option value="1" @selected(!$staff || $staff->active)>启用</option><option value="0" @selected($staff && !$staff->active)>停用</option></select></label>
    <div><button class="primary">保存账号</button></div>
</form>
