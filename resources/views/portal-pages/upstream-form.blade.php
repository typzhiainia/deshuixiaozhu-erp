<form method="post" action="/admin/upstream-suppliers{{ $entry?'/'.$entry->id:'' }}" class="form-grid">@csrf
    <label>供应商名称<input name="name" required maxlength="120" value="{{ $entry->name??'' }}"></label>
    <label>供货类别<input name="category" required maxlength="100" value="{{ $entry->category??'' }}"></label>
    <label>联系人<input name="contact" maxlength="60" value="{{ $entry->contact??'' }}"></label>
    <label>联系电话<input name="phone" type="tel" maxlength="40" value="{{ $entry->phone??'' }}"></label>
    <label>合作状态<select name="active">
        <option value="1">合作中</option>
        <option value="0" @selected($entry && !$entry->active)>已停用</option>
    </select></label>
    <label>备注<textarea name="note" maxlength="500" rows="2">{{ $entry->note??'' }}</textarea></label>
    <div><button class="primary">保存资料</button></div>
</form>
