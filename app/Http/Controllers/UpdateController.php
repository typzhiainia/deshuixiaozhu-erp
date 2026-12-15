<?php

namespace App\Http\Controllers;

use App\Services\Updates\Release;
use App\Services\Updates\Updater;
use Illuminate\Http\Request;
use Throwable;

class UpdateController
{
    public function index(Request $request)
    {
        try {
            $checks = Updater::checks();
        } catch (Throwable $error) {
            report($error);
            $checks = ['环境检查异常，请查看服务器日志'=>false];
        }
        $channel = $request->query('channel') === 'github' ? 'github' : 'official';
        $latest = Updater::read('latest-'.$channel);
        if (($latest['source'] ?? '') !== ($channel === 'github' ? '' : (config('updates.server') ?: 'https://data.centos.club'))) $latest = [];
        return view('portal',[
            'page'=>'updates','channel'=>$channel,'checks'=>$checks,'latest'=>$latest,
            'pending'=>Updater::read('pending'),'history'=>Updater::read('history'),
        ]);
    }

    public function check(Request $request)
    {
        $channel = $request->validate(['channel'=>'required|in:official,github'])['channel'];
        try {
            Updater::write('latest-'.$channel,Release::latest($channel));
        } catch (Throwable $error) {
            report($error);
            return redirect('/admin/updates?channel='.$channel)->withErrors(['release'=>'未能获取所选更新源的正式版，请检查网络和发行状态。原有记录未更新。']);
        }
        return redirect('/admin/updates?channel='.$channel)->with('message','已检查所选更新源。');
    }

    public function install(Request $request)
    {
        $data = $request->validate(['channel'=>'required|in:official,github','tag'=>'required|string|max:40','confirm'=>'accepted','current_password'=>'required|string|current_password']);
        try {
            Updater::request($data['tag'],$request->user()->id,$data['channel']);
        } catch (Throwable $error) {
            report($error);
            return back()->withErrors(['release'=>'未提交升级。请检查版本、环境和进行中的任务。']);
        }
        return redirect('/admin/updates?channel='.$data['channel'])->with('message','已提交升级任务，由服务器调度器执行。');
    }
}
