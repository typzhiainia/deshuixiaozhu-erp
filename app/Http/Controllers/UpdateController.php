<?php

namespace App\Http\Controllers;

use App\Services\Updates\Release;
use App\Services\Updates\Updater;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class UpdateController
{
    public static function currentBuildInfo(): array
    {
        $notice = Updater::read('notice');
        $version = (string) config('updates.version');
        $cssMtime = @filemtime(public_path('assets/app.css')) ?: 0;
        $jsMtime = @filemtime(public_path('assets/app.js')) ?: 0;
        $noticeTime = (string) ($notice['published_at'] ?? '');
        $noticeVersion = (string) ($notice['version'] ?? '');
        $build = substr(sha1($version.'|'.$cssMtime.'|'.$jsMtime.'|'.$noticeTime.'|'.$noticeVersion), 0, 12);

        return [
            'version' => $version,
            'notice_version' => $noticeVersion !== '' ? $noticeVersion : $version,
            'build' => $build,
            'notes' => (string) ($notice['notes'] ?? ''),
            'published_at' => $noticeTime,
        ];
    }

    public function version(): JsonResponse
    {
        return response()
            ->json(self::currentBuildInfo())
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function index(Request $request)
    {
        try {
            $checks = Updater::checks();
        } catch (Throwable $error) {
            report($error);
            $checks = ['环境检查异常，请查看服务器日志' => false];
        }

        $channel = $request->query('channel') === 'github' ? 'github' : 'official';
        $latest = Updater::read('latest-'.$channel);
        if (($latest['source'] ?? '') !== ($channel === 'github' ? '' : (config('updates.server') ?: 'https://data.centos.club'))) {
            $latest = [];
        }

        return view('portal', [
            'page' => 'updates',
            'channel' => $channel,
            'checks' => $checks,
            'latest' => $latest,
            'pending' => Updater::read('pending'),
            'notice' => Updater::read('notice'),
            'buildInfo' => self::currentBuildInfo(),
            'history' => Updater::read('history'),
        ]);
    }

    public function check(Request $request)
    {
        $channel = $request->validate(['channel' => 'required|in:official,github'])['channel'];
        try {
            Updater::write('latest-'.$channel, Release::latest($channel));
        } catch (Throwable $error) {
            report($error);
            return redirect('/admin/updates?channel='.$channel)->withErrors(['release' => '未能获取所选更新源的正式版，请检查网络和发行状态。原有记录未更新。']);
        }

        return redirect('/admin/updates?channel='.$channel)->with('message', '已检查所选更新源并同步最新发行说明。');
    }

    public function publishNotice(Request $request)
    {
        $data = $request->validate([
            'version' => 'required|string|max:30',
            'notes' => 'nullable|string|max:300',
        ]);

        $notice = [
            'version' => ltrim(trim($data['version']), 'vV'),
            'notes' => trim((string) ($data['notes'] ?? '')),
            'published_at' => now()->toDateTimeString(),
            'actor' => $request->user()->name,
        ];
        Updater::write('notice', $notice);

        $history = Updater::read('history');
        array_unshift($history, [
            'finished' => $notice['published_at'],
            'from' => config('updates.version'),
            'tag' => 'V'.$notice['version'],
            'actor' => $request->user()->name,
            'stage' => '已向在线端推送更新提醒',
            'detail' => $notice['notes'] ?: null,
        ]);
        Updater::write('history', array_slice($history, 0, 100));

        return redirect('/admin/updates')->with('message', '已发布新版本提醒，在线用户将收到「立即刷新」弹窗。');
    }

    public function install(Request $request)
    {
        $data = $request->validate([
            'channel' => 'required|in:official,github',
            'tag' => 'required|string|max:40',
            'confirm' => 'accepted',
            'current_password' => 'required|string|current_password',
        ]);
        try {
            Updater::request($data['tag'], $request->user()->id, $data['channel']);
        } catch (Throwable $error) {
            report($error);
            return back()->withErrors(['release' => $error instanceof \RuntimeException ? $error->getMessage() : '未提交升级。请检查版本、环境和进行中的任务。']);
        }

        return redirect('/admin/updates?channel='.$data['channel'])->with('message', '已提交升级任务，由服务器调度器执行。');
    }
}
