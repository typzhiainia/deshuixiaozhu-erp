<?php
namespace App\Providers;

use App\Services\Workspace;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $file = base_path('bootstrap/release.json');
        if (!is_file($file)) return;
        $meta = json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR);
        $driver = $meta['driver'];
        if ($driver !== config('database.default') || !in_array($driver,['sqlite','mysql'],true)
            || empty($meta['database']) || config("database.connections.$driver.url")) {
            throw new \RuntimeException('当前版本数据库配置不匹配。');
        }
        config(["database.connections.$driver.database"=>$meta['database']]);
    }

    public function boot(): void
    {
        date_default_timezone_set('Asia/Shanghai');

        View::composer('portal', function ($view) {
            $view->with('workspace', Workspace::context(Auth::user()));
        });
    }
}
