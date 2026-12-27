<?php
use App\Http\Middleware\RequireRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Configuration\Exceptions;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php')
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias(['role' => RequireRole::class]);
        $middleware->validateCsrfTokens(except: ['api/*']);
        $rawProxies = app()->bound('config') ? config('trustedproxy.proxies') : null;
        $proxies = is_string($rawProxies)
            ? array_values(array_filter(array_map('trim', explode(',', $rawProxies)), fn (string $p) => $p !== ''))
            : (is_array($rawProxies) ? array_values(array_filter(array_map('trim', $rawProxies), fn ($p) => is_string($p) && $p !== '')) : []);
        $middleware->trustProxies(at: $proxies !== [] ? $proxies : []);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('home'));
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->dontFlash(['account_password','install_code','current_password','password','password_confirmation']);
    })
    ->create();
