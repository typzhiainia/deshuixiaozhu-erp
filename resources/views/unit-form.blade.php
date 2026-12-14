<form method="post" action="/admin/units" class="form-grid">@csrf
@if($u)<input type="hidden" name="id" value="{{ $u->id }}">@endif
<label>单位名称<input name="name" value="{{ $u->name??'' }}" required maxlength="100"></label>
<label>登录账号<input name="username" value="{{ $buyer->username??'' }}" required maxlength="60" autocomplete="off"></label>
<label>联系人<input name="contact" value="{{ $u->contact??'' }}" required maxlength="60"></label>
<label>联系电话<input name="phone" value="{{ $u->phone??'' }}" required maxlength="40"></label>
<label>客户价格折扣（%，100 为标准价，95 为 95 折）<input name="discount" type="number" min="1" max="200" step="0.01" value="{{ \App\Services\Quantity::show($u->discount_bp ?? 10000) }}"></label>
<label>账号状态<select name="active"><option value="1" @selected($buyer->active??true)>启用</option><option value="0" @selected($buyer && !$buyer->active)>停用</option></select></label>
<label class="span">收货地址<input name="address" value="{{ $u->address??'' }}" required maxlength="220"></label>
<label>{{ $buyer?'重设密码（选填）':'初始密码' }}<input type="password" name="account_password" minlength="10" maxlength="72" autocomplete="new-password" @required(!$buyer)></label>
<div class="end"><button class="primary">保存单位</button></div></form>
