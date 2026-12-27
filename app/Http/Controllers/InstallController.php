<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OperationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstallController
{
    public function __invoke(Request $request)
    {
        $path = storage_path('framework/install.key');
        abort_unless(is_file($path) && !User::exists(), 404);
        if ($request->isMethod('get')) {
            return response()->view('install', ['presets' => \App\Services\SystemSettings::PRESETS])->header('Cache-Control', 'no-store');
        }
        $data = $request->validate([
            'install_code'=>'required|string|size:32',
            'preset'=>['nullable', \Illuminate\Validation\Rule::in(array_keys(\App\Services\SystemSettings::PRESETS))],
            'username'=>['required','regex:/^[a-zA-Z0-9_-]{1,60}$/D'],
            'password'=>['required','string','confirmed',function ($key,$value,$fail) {
                if (!is_string($value) || strlen($value)<10 || strlen($value)>72) $fail('密码须为 10 至 72 字节。');
            }],
        ]);
        abort_unless(is_readable($path), 404);
        $file = @fopen($path, 'r');
        abort_unless($file !== false, 404);
        try {
            abort_unless(flock($file, LOCK_EX) && !User::exists(), 404);
            $grant = json_decode(stream_get_contents($file), true);
            if (!is_array($grant) || ($grant['expires'] ?? 0) <= time() || !is_string($grant['hash'] ?? null) || !hash_equals($grant['hash'], hash('sha256', $data['install_code']))) {
                throw ValidationException::withMessages(['install_code'=>'安装码无效或已过期，请在服务器重新生成。']);
            }
            DB::transaction(function () use ($data) {
                $preset = $data['preset'] ?? 'general';
                \App\Services\SystemSettings::applyPreset($preset);
                $admin = User::create(['username'=>$data['username'],'password'=>$data['password'],
                    'name'=>'管理员','role'=>'admin','active'=>true]);
                OperationLog::record($admin->id, '首次安装', '系统', ['行业预设' => $preset]);
            });
            unlink($path);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
        return redirect('/login')->with('message','安装完成，请使用管理员账号登录。');
    }
}
