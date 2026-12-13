<?php
namespace App\Providers;

use App\Services\Workspace;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        date_default_timezone_set('Asia/Shanghai');

        View::composer('portal', function ($view) {
            $view->with('workspace', Workspace::context(Auth::user()));
        });
    }
}
