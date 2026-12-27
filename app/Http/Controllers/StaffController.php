<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OperationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffController
{
    public function save(Request $request)
    {
        $id = $request->integer('id');
        $data = $request->validate([
            'id' => 'nullable|integer|min:1',
            'role' => ['required', Rule::in(array_keys(User::STAFF_ROLES))],
            'unit_id' => 'exclude_unless:role,unit_finance|required|integer|exists:units,id',
            'name' => 'required|string|max:60',
            'username' => ['required','alpha_dash:ascii','max:60',Rule::unique('users')->ignore($id)],
            'account_password' => [$id ? 'nullable' : 'required', 'string', 'min:10', function ($key, $value, $fail) {
                if (strlen($value) > 72) $fail('密码最多 72 字节。');
            }],
            'active' => 'required|boolean',
        ]);

        try {
            DB::transaction(function () use ($request, $id, $data) {
                $staff = $id ? User::whereIn('role', array_keys(User::STAFF_ROLES))->lockForUpdate()->findOrFail($id) : new User();
                // Keep historical assignments and unit access tied to a single identity.
                if ($id && ($staff->role !== $data['role'] || $staff->unit_id !== (isset($data['unit_id']) ? (int)$data['unit_id'] : null))) {
                    throw ValidationException::withMessages(['role'=>'岗位和所属单位固定。调岗请停用原账号并新增账号。']);
                }
                $staff->fill(['role'=>$data['role'], 'unit_id'=>$data['unit_id'] ?? null,
                    'active'=>$data['active'], 'username'=>$data['username'], 'name'=>$data['name']]);
                if (!empty($data['account_password'])) {
                    $staff->password = $data['account_password'];
                    $staff->setRememberToken(null);
                    $staff->auth_version = ((int) ($staff->auth_version ?: 1)) + 1;
                }
                $staff->save();
                OperationLog::record($request->user()->id, '保存岗位账号', $staff->username,
                    ['岗位'=>User::STAFF_ROLES[$staff->role], '启用'=>$staff->active]);
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => '账号已被占用，请更换后重试。']);
        }
        return redirect('/admin/manage#staff')->with('message', '岗位账号已保存。');
    }

    public function assign(Request $request, int $id)
    {
        $data = $request->validate(['driver_id'=>'nullable|integer', 'version'=>'required|integer|min:1']);
        DB::transaction(function () use ($request, $id, $data) {
            $driver = null;
            if (!empty($data['driver_id'])) {
                $driver = User::where('role','driver')->where('active',true)->lockForUpdate()->find($data['driver_id']);
                if (!$driver) throw ValidationException::withMessages(['driver_id'=>'请选择启用的配送员。']);
            }
            $order = DB::table('orders')->whereId($id)->lockForUpdate()->first();
            abort_unless($order, 404);
            if ($order->status !== 'submitted'
                || $order->dispatched_at !== null
                || in_array($order->fulfillment_method ?? 'delivery', ['express', 'pickup'], true)
                || $order->version != $data['version']) {
                throw ValidationException::withMessages(['driver_id'=>'订单已更新，请刷新后重新分配。']);
            }
            if ((int) ($order->assigned_driver_id ?? 0) === (int) ($driver?->id ?? 0)) return;
            DB::table('orders')->whereId($id)->update(['assigned_driver_id'=>$driver?->id,
                'version'=>$order->version+1, 'updated_at'=>now()]);
            OperationLog::record($request->user()->id, '分配配送员', $order->number,
                ['原配送员编号'=>$order->assigned_driver_id, '新配送员编号'=>$driver?->id]);
        }, 3);
        return back()->with('message', '配送员分配已保存。');
    }

    public function batchAssign(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|list|min:1|max:100',
            'ids.*' => 'required|distinct|integer|min:1',
            'driver_id' => 'nullable|integer',
        ]);
        [$updatedCount, $skippedCount] = DB::transaction(function () use ($request, $data) {
            $driver = null;
            if (!empty($data['driver_id'])) {
                $driver = User::where('role', 'driver')->where('active', true)->lockForUpdate()->find($data['driver_id']);
                if (!$driver) {
                    throw ValidationException::withMessages(['driver_id' => '请选择启用中的配送员。']);
                }
            }
            $orders = DB::table('orders')->whereIn('id', $data['ids'])->orderBy('id')->lockForUpdate()->get();
            abort_unless($orders->count() === count($data['ids']), 404);
            $updated = 0;
            $skipped = 0;
            $now = now();
            foreach ($orders as $order) {
                if ($order->status !== 'submitted'
                    || $order->dispatched_at !== null
                    || in_array($order->fulfillment_method ?? 'delivery', ['express', 'pickup'], true)) {
                    $skipped++;
                    continue;
                }
                if ((int) ($order->assigned_driver_id ?? 0) === (int) ($driver?->id ?? 0)) {
                    continue;
                }
                DB::table('orders')->whereId($order->id)->update([
                    'assigned_driver_id' => $driver?->id,
                    'version' => $order->version + 1,
                    'updated_at' => $now,
                ]);
                OperationLog::record($request->user()->id, '批量分配配送员', $order->number, [
                    '原配送员编号' => $order->assigned_driver_id,
                    '新配送员编号' => $driver?->id,
                    '配送员姓名' => $driver?->name ?? '未分配',
                ]);
                $updated++;
            }
            return [$updated, $skipped];
        }, 3);

        $msg = "已批量更新 {$updatedCount} 张订单的配送员分配。";
        if ($skippedCount > 0) {
            $msg .= "（另有 {$skippedCount} 张非待配送订单已跳过）";
        }
        return back()->with('message', $msg);
    }
}
