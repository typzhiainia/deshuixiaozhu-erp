<?php
namespace App\Providers;

use App\Services\Workspace;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $file = base_path('bootstrap/release.json');
        if (!is_file($file)) return;
        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            throw new \RuntimeException('当前版本数据库配置无法读取。');
        }
        $meta = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($meta) || !is_string($meta['driver'] ?? null)) {
            throw new \RuntimeException('当前版本数据库配置格式无效。');
        }
        $driver = $meta['driver'];
        if ($driver !== config('database.default') || !in_array($driver,['sqlite','mysql'],true)
            || !is_string($meta['database'] ?? null) || $meta['database'] === '' || config("database.connections.$driver.url")) {
            throw new \RuntimeException('当前版本数据库配置不匹配。');
        }
        config(["database.connections.$driver.database"=>$meta['database']]);
    }

    public function boot(): void
    {
        date_default_timezone_set('Asia/Shanghai');

        $rawProxies = config('trustedproxy.proxies');
        $proxies = is_string($rawProxies)
            ? array_values(array_filter(array_map('trim', explode(',', $rawProxies)), fn (string $p) => $p !== ''))
            : (is_array($rawProxies) ? array_values(array_filter(array_map('trim', $rawProxies), fn ($p) => is_string($p) && $p !== '')) : []);
        \Illuminate\Http\Middleware\TrustProxies::at($proxies !== [] ? $proxies : []);

        RateLimiter::for('login', function (Request $request) {
            $username = strtolower(trim((string) $request->input('username')));
            return [
                Limit::perMinute(8)->by($username.'|'.$request->ip()),
                Limit::perMinute(30)->by($request->ip()),
            ];
        });

        \Illuminate\Pagination\Paginator::currentPathResolver(fn () => '/'.ltrim(request()->path(), '/'));

        View::composer('portal', function ($view) {
            $view->with('workspace', Workspace::context(Auth::user()));
        });
    }
}
