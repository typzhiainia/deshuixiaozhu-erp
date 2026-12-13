<?php

use App\Services\Backup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$dir = sys_get_temp_dir().'/erp-backup-'.bin2hex(random_bytes(10));
if (!mkdir($dir,0700)) throw new RuntimeException('Temporary directory unavailable');
try {
    $app->useStoragePath($dir);
    config(['database.default'=>'backup_test','database.connections.backup_test'=>[
        'driver'=>'sqlite','database'=>':memory:',
    ], 'filesystems.disks.local.root'=>$dir.'/assets']);
    mkdir($dir.'/assets',0700);
    file_put_contents($dir.'/assets/sample.pdf','demo');
    DB::statement('CREATE TABLE orders (id INTEGER)');
    DB::table('orders')->insert(['id'=>42]);
    $name = Backup::create();
    DB::table('orders')->insert(['id'=>43]);
    $target = Backup::restore($name);
    $copy = new PDO('sqlite:'.$target.'/database.sqlite');
    if ($copy->query('SELECT id FROM orders')->fetchAll(PDO::FETCH_COLUMN) !== [42]
        || DB::table('orders')->count() !== 2 || file_get_contents($target.'/private/sample.pdf') !== 'demo') {
        throw new RuntimeException('Snapshot mismatch');
    }
    file_put_contents($dir.'/backups/'.$name.'/private/sample.pdf','damaged');
    try {
        Backup::restore($name);
        throw new LogicException('Corruption not detected');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(),'校验')) throw $error;
    }
    echo "Backup OK\n";
} finally {
    File::deleteDirectory($dir);
}
