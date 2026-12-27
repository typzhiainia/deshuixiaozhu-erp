<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class SessionController
{
    public function login() { return view('portal',['page'=>'login']); }

    public function authenticate(Request $request)
    {
        $data=$request->validate(['username'=>'required|string|max:60','password'=>'required|string|max:200']);
        if (!Auth::attempt($data+['active'=>true])) {
            throw ValidationException::withMessages(['username'=>'账号或密码不正确。']);
        }
        $request->session()->regenerate();
        $request->session()->put('auth_version', (int) ($request->user()->auth_version ?: 1));
        return redirect('/');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/login');
    }

    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|string|current_password',
            'password' => ['required', 'string', 'confirmed', function ($attribute, $value, $fail) {
                if (!is_string($value) || strlen($value) < 10 || strlen($value) > 72) {
                    $fail('新密码须为 10 至 72 字节。');
                }
            }],
        ]);
        $user = $request->user();
        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => '新密码不能与当前密码相同。']);
        }
        $user->password = $data['password'];
        $user->setRememberToken(null);
        $user->auth_version = ((int) ($user->auth_version ?: 1)) + 1;
        $user->save();
        $request->session()->regenerate();
        $request->session()->put('auth_version', (int) $user->auth_version);
        OperationLog::record($user->id, '修改登录密码', $user->username, []);

        return back()->with('message', '登录密码已更新。');
    }

    public function home(Request $request)
    {
        return redirect(match ($request->user()->role) {
            'admin' => '/admin/dashboard',
            'driver' => '/admin/deliveries',
            'finance' => '/admin/accounts',
            'unit_finance' => '/invoices',
            'buyer' => '/catalog',
            default => abort(403),
        });
    }
}
