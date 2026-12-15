<?php
use Illuminate\Http\Request;
define('LARAVEL_START', microtime(true));
// Drain in-flight requests before taking the upgrade snapshot.
$updates = __DIR__.'/../storage/updates';
if (is_file($updates.'/install.json')) {
    $traffic = fopen($updates.'/traffic.lock','c');
    $root = json_decode(file_get_contents($updates.'/install.json'),true)['root'] ?? '';
    clearstatcache(true);
    if (!$traffic || !flock($traffic,LOCK_SH|LOCK_NB) || is_file($updates.'/switch.json') || realpath($root.'/current') !== dirname(__DIR__)) {
        http_response_code(503);
        header('Retry-After: 5');
        header('Content-Type: text/plain; charset=UTF-8');
        exit('系统正在升级，请稍后刷新。');
    }
}
require __DIR__.'/../vendor/autoload.php';
(require __DIR__.'/../bootstrap/app.php')->handleRequest(Request::capture());
