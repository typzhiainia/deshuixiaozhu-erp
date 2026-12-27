<?php

namespace App\Services\Updates;

use App\Services\Backup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class Updater
{
    public static function path(string $name): string
    {
        $dir = storage_path('updates');
        File::ensureDirectoryExists($dir,0700);
        return "$dir/$name";
    }

    public static function read(string $name): array
    {
        $path = self::path($name.'.json');
        if (!is_file($path)) {
            return [];
        }
        try {
            $data = File::json($path, JSON_THROW_ON_ERROR);
            return is_array($data) ? $data : [];
        } catch (\JsonException) {
            return [];
        }
    }

    public static function write(string $name, array $data): void
    {
        File::replace(self::path($name.'.json'),json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),0600);
    }

    public static function init(): void
    {
        $root = config('updates.root');
        if (!str_starts_with($root,'/') || !is_dir($root) || realpath($root)!==$root
            || str_starts_with($root.'/',base_path().'/') || realpath(storage_path())!==storage_path()
            || !is_file(base_path('.env')) || app()->configurationIsCached()) {
            throw new RuntimeException('请在原安装目录执行，配置独立的绝对路径 UPDATE_ROOT 并清除配置缓存。');
        }
        if (!is_link("$root/current")) {
            if (file_exists("$root/current") || !symlink(base_path(),"$root/current")) throw new RuntimeException('current 目录已存在。');
        }
        if (realpath("$root/current")!==base_path()) throw new RuntimeException('当前版本路径不一致。');
        File::ensureDirectoryExists("$root/releases",0755);
        self::write('baseline',['hash'=>Release::fingerprint(base_path())]);
        self::write('install',['root'=>$root]);
    }

    public static function checks(): array
    {
        $root = config('updates.root');
        $db = DB::connection();
        $mysql = $db->getDriverName()==='mysql';
        $finder = new ExecutableFinder();
        $assets = config('filesystems.disks.local.root');
        $size = is_dir($assets) ? array_sum(array_map(fn($f)=>$f->getSize(),File::allFiles($assets,true))) : 0;
        $dbSize = $mysql ? (int)DB::selectOne('SELECT SUM(data_length+index_length) AS total FROM information_schema.tables WHERE table_schema=DATABASE()')->total
            : (int) @filesize($db->getDatabaseName());
        $installFile = self::path('install.json');
        $sameOwner = !function_exists('posix_geteuid') || !is_file($installFile) || @fileowner($installFile) === posix_geteuid();
        $active = $root && is_link("$root/current") && realpath("$root/current")===base_path()
            && (self::read('install')['root'] ?? '')===$root;
        return [
            'PHP 8.3+、ZIP 与进程支持'=>PHP_VERSION_ID>=80300 && extension_loaded('zip') && function_exists('proc_open'),
            '独立版本目录与 current 链接'=>$active && is_writable($root) && is_writable("$root/releases"),
            '运行目录与配置'=>is_writable(storage_path()) && is_writable(storage_path('updates')) && is_readable(base_path('.env')) && $sameOwner && !app()->configurationIsCached()
                && config('session.driver') === 'file' && config('cache.default') === 'file',
            '数据库备份与恢复工具'=>!$db->getConfig('url') && ($mysql ? ($finder->find('mysql') && $finder->find('mysqldump')) :
                ($db->getDriverName()==='sqlite' && is_file($db->getDatabaseName()))),
            '备份与解压空间'=>$active && disk_free_space($root)>1342177280+4*($dbSize+$size)
                && disk_free_space(storage_path())>268435456+4*($dbSize+$size),
            '程序文件未被本地修改'=>$active && (self::read('baseline')['hash'] ?? '')===Release::fingerprint(base_path()),
        ];
    }

    public static function request(string $tag, int $user, string $channel = 'official'): void
    {
        $release = self::read('latest-'.$channel);
        if (($release['source'] ?? '')!==Release::server($channel) || ($release['tag'] ?? '')!==$tag || empty($release['digest']) || !$release['ready'] || !version_compare($release['version'],config('updates.version'),'>')) {
            throw new RuntimeException('请重新检查正式版本及更新包摘要。');
        }
        if (in_array(false,self::checks(),true)) throw new RuntimeException('请先完成环境检查。');
        self::locked(function () use ($release,$user,$channel) {
            if (self::read('pending') || self::read('switch')) throw new RuntimeException('已有任务等待执行。');
            self::write('pending',[
                'channel'=>$channel,'source'=>Release::server($channel),'tag'=>$release['tag'],'asset'=>$release['asset'] ?? 'erp.zip','digest'=>$release['digest'],'from'=>config('updates.version'),'actor'=>$user,
                'time'=>now()->toDateTimeString(),'stage'=>'等待调度器','id'=>bin2hex(random_bytes(8)),
            ]);
        });
    }

    public static function appendHistory(array $entry): void
    {
        self::locked(function () use ($entry) {
            self::write('history', array_slice([$entry, ...self::read('history')], 0, 100));
        });
    }

    private static function locked(callable $fn): void
    {
        $lock = @fopen(self::path('worker.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('无法打开升级锁文件。');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('另一个升级任务正在运行。');
            }
            $fn();
        } finally {
            if (is_resource($lock)) {
                fclose($lock);
            }
        }
    }

    public static function snapshot(?array $keys = null): array
    {
        $tables = [
            'users','units','products','orders','order_lines','stock_movements','statements',
            'invoices','invoice_orders','receipts','expenses','supplier_payments',
            'billing_entities','upstream_suppliers','delivery_sites','contract_prices',
            'delivery_batches','purchase_plans','settings','container_movements',
            'return_orders','supplier_certificates','payment_proofs','api_tokens',
            'operation_logs','product_favorites',
            'warehouses','stock_transfers','stock_transfer_lines',
            'process_recipes','process_recipe_lines','process_orders','process_order_lines',
        ];
        $sums = [
            'receipts' => 'amount_cents',
            'receipts.write_off_cents' => ['receipts', 'write_off_cents'],
            'statements' => 'amount_cents',
            'stock_movements' => 'value_cents',
            'return_orders' => 'amount_cents',
        ];
        $counts = [];
        $schema = \Illuminate\Support\Facades\Schema::class;
        foreach ($tables as $table) {
            if (($keys === null || in_array($table, $keys, true)) && $schema::hasTable($table)) {
                $counts[$table] = DB::table($table)->count();
            }
        }
        foreach ($sums as $k => $spec) {
            [$table, $field] = is_array($spec) ? $spec : [$k, $spec];
            $key = is_array($spec) ? $k : "$table.$field";
            if (($keys === null || in_array($key, $keys, true)) && $schema::hasTable($table) && $schema::hasColumn($table, $field)) {
                $counts[$key] = (string)DB::table($table)->sum($field);
            }
        }
        return $counts;
    }

    private static function cloneDatabase(string $copy, string $target, ?string &$createdDatabase): string
    {
        if (DB::getDriverName()==='sqlite') {
            $name = "$target/database/database.sqlite";
            if (!copy("$copy/database.sqlite",$name)) throw new RuntimeException('无法复制 SQLite。');
            chmod($name,0600);
            return $name;
        }
        $cfg = DB::connection()->getConfig();
        $name = 'deshui_'.bin2hex(random_bytes(8));
        DB::statement("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $createdDatabase = $name;
        $args = ['mysql','--no-defaults','--binary-mode','--default-character-set=utf8mb4','--user='.$cfg['username']];
        if (!empty($cfg['unix_socket'])) {
            $args[] = '--socket='.$cfg['unix_socket'];
        } else {
            array_push($args,'--protocol=TCP','--host='.$cfg['host']);
            if (!empty($cfg['port'])) {
                $args[] = '--port='.$cfg['port'];
            }
        }
        $args[] = $name;
        $dump = fopen("$copy/database.sql",'rb');
        if ($dump === false) {
            throw new RuntimeException('无法读取数据库备份文件。');
        }
        try {
            (new Process($args,null,['MYSQL_PWD'=>$cfg['password'] ?? ''],$dump,3600))->mustRun();
        } finally {
            fclose($dump);
        }
        return $name;
    }

    private static function switchTo(string $target): void
    {
        $root = config('updates.root');
        $link = "$root/.next-".bin2hex(random_bytes(6));
        if (!symlink($target, $link)) {
            throw new RuntimeException('无法创建临时版本链接。');
        }
        if (!rename($link, "$root/current")) {
            @unlink($link);
            throw new RuntimeException('无法原子切换版本。');
        }
        clearstatcache(true);
    }

    public static function run(): void
    {
        if (!is_file(self::path('pending.json'))) return;
        self::locked(function () {
            $job = self::read('pending');
            if (!$job) return;
            if (!preg_match('/^[a-f0-9]{16}$/D', $job['id'] ?? '')) {
                throw new RuntimeException('升级任务编号无效。');
            }
            $interrupted = self::read('switch');
            if ($interrupted) {
                // No web writes are accepted while this journal exists.
                if ($interrupted['job']!==$job['id']) throw new RuntimeException('切换日志不匹配，请核对。');
                self::switchTo($interrupted['previous']);
                self::write('baseline',$interrupted['baseline']);
                File::delete(self::path('switch.json'));
                $job['stage']='上次升级中断，已回退';
            }
            if ($job['stage']==='升级成功') {
                self::write('history',array_slice([$job,...self::read('history')],0,100));
                File::delete(self::path('pending.json'));
                return;
            }
            $step = function (string $stage) use (&$job) {
                $job['stage'] = $stage;
                self::write('pending',$job);
            };
            $root = config('updates.root');
            $target = "$root/releases/".$job['id'];
            $dir = self::path($job['id']);
            $gate = null;
            $old = self::read('baseline');
            $switched = false;
            $createdTarget = false;
            $clonedDatabase = null;
            try {
                if ($job['stage']!=='等待调度器') throw new RuntimeException('检测到中断的任务，请核对当前版本。');
                if (strtotime($job['time']) < time()-900) throw new RuntimeException('任务超过 15 分钟，请重新确认。');
                $step('检查环境');
                $channel = $job['channel'] ?? 'official';
                if (in_array(false,self::checks(),true) || ($job['source'] ?? '')!==Release::server($channel) || $job['from']!==config('updates.version')
                    || !DB::table('users')->where(['id'=>$job['actor'],'role'=>'admin','active'=>true])->exists()) {
                    throw new RuntimeException('部署条件或管理员权限有变化。');
                }
                $step('下载并校验 SHA-256');
                $version = ltrim($job['tag'],'v');
                mkdir($dir,0700);
                Release::fetch($job['tag'],$dir,$job['asset'] ?? 'erp.zip',$channel);
                Release::unpack($dir,$target,$version,$job['digest'] ?? '',$createdTarget);
                File::ensureDirectoryExists("$target/bootstrap/cache");
                $envPath = realpath(base_path('.env'));
                if ($envPath === false || !symlink($envPath, "$target/.env")) {
                    throw new RuntimeException('无法链接 .env 配置文件。');
                }
                $step('暂停访问并备份');
                $gate = fopen(self::path('traffic.lock'),'c');
                if (!flock($gate,LOCK_EX)) throw new RuntimeException('无法暂停访问。');
                if ((self::read('baseline')['hash'] ?? '')!==Release::fingerprint(base_path())) {
                    throw new RuntimeException('下载期间本地程序已变更。');
                }
                $job['backup'] = Backup::create();
                $step('校验备份并复制数据库');
                $copy = Backup::restore($job['backup']);
                $database = self::cloneDatabase($copy,$target,$clonedDatabase);
                $meta = ['driver'=>DB::getDriverName(),'database'=>$database];
                if (DB::getDriverName()==='mysql') {
                    $job['database']=$database;
                }
                File::put("$target/bootstrap/release.json",json_encode($meta,JSON_THROW_ON_ERROR));
                foreach (['framework/views','framework/sessions','framework/cache/data','logs','app/private'] as $sub) {
                    File::ensureDirectoryExists("$target/storage/$sub");
                }
                $step('迁移副本并核对业务数据');
                $expected = self::snapshot();
                $run = function (string $mode) use ($target,$version,$expected) {
                    $p = new Process([PHP_BINARY,'artisan','procurement:verify-update',$mode,$version],
                        $target,['LARAVEL_STORAGE_PATH'=>false,'APP_CONFIG_CACHE'=>false],json_encode($expected,JSON_THROW_ON_ERROR),1800);
                    $p->mustRun();
                    if (!str_contains($p->getOutput(),'UPDATE_CHECK_OK')) throw new RuntimeException('版本自检未完成。');
                };
                (new Process([PHP_BINARY,'-l',"$target/public/index.php"]))->mustRun();
                $run('migrate');
                $storagePath = realpath(storage_path());
                if ($storagePath === false) {
                    throw new RuntimeException('无法解析 storage 目录路径。');
                }
                if (!rename("$target/storage", "$target/.staging-storage")) {
                    throw new RuntimeException('无法暂存新版本 storage 目录。');
                }
                if (!symlink($storagePath, "$target/storage")) {
                    throw new RuntimeException('无法链接共享 storage 目录。');
                }
                $step('切换版本并复核');
                $newHash = Release::fingerprint($target);
                self::write('switch',['previous'=>base_path(),'baseline'=>$old,'job'=>$job['id']]);
                self::switchTo($target);
                $switched = true;
                $run('verify');
                self::write('baseline',['hash'=>$newHash]);
                $job['stage']='升级成功';
                $job['finished']=now()->toDateTimeString();
                self::write('pending',$job);
                File::delete(self::path('switch.json'));
            } catch (Throwable $error) {
                report($error);
                if ($switched) {
                    self::switchTo(base_path());
                    self::write('baseline',$old);
                }
                File::delete(self::path('switch.json'));
                // Never reclaim a pre-existing release or an uncertain switch.
                clearstatcache(true);
                $inactive = $createdTarget && realpath("$root/current") === base_path()
                    && !is_link($target) && realpath($target) === $target && $target !== base_path();
                if ($inactive && $clonedDatabase && $clonedDatabase !== DB::connection()->getDatabaseName() && preg_match('/^deshui_[a-f0-9]{16}$/D', $clonedDatabase)) {
                    try {
                        DB::statement("DROP DATABASE IF EXISTS `$clonedDatabase`");
                    } catch (Throwable $dropError) {
                        report($dropError);
                    }
                }
                if ($inactive && !File::deleteDirectory($target)) {
                    report(new RuntimeException('候选版本目录未能完整清理：'.$target));
                }
                $job['detail']=get_class($error)===RuntimeException::class ? $error->getMessage() : '请查看服务器错误日志。';
                $job['stage']='失败 · '.$job['stage'].($switched ? '，已回退' : '，未切换版本');
                $job['failed']=true;
            } finally {
                if ($gate) fclose($gate);
            }
            $job['finished']=now()->toDateTimeString();
            self::write('history',array_slice([$job,...self::read('history')],0,100));
            File::delete(self::path('pending.json'));
            if (is_dir($dir)) File::deleteDirectory($dir);
            if (isset($copy)) File::deleteDirectory($copy);
            if (!empty($job['failed'])) throw new RuntimeException($job['stage']);
        });
    }
}
