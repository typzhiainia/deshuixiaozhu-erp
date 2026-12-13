<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
        return redirect('/');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/login');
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
