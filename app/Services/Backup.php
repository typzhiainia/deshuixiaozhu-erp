<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

class Backup
{
    public static function create(): string
    {
        $root = storage_path('backups');
        File::ensureDirectoryExists($root, 0700);
        $name = now()->format('Ymd-His').'-'.bin2hex(random_bytes(4));
        $dir = $root.'/.'.$name;
        if (!mkdir($dir,0700)) throw new RuntimeException('无法创建备份目录');
        try {
            $connection = DB::connection();
            if ($connection->getDriverName() === 'sqlite') {
                $connection->unprepared('VACUUM INTO '.$connection->getPdo()->quote($dir.'/database.sqlite'));
            } elseif ($connection->getDriverName() === 'mysql') {
                $cfg = $connection->getConfig();
                $args = ['mysqldump','--no-defaults','--default-character-set=utf8mb4','--single-transaction','--quick','--no-tablespaces',
                    '--set-gtid-purged=OFF','--result-file='.$dir.'/database.sql','--user='.$cfg['username']];
                if (!empty($cfg['unix_socket'])) {
                    $args[] = '--socket='.$cfg['unix_socket'];
                } else {
                    array_push($args,'--protocol=TCP','--host='.$cfg['host']);
                    if (!empty($cfg['port'])) {
                        $args[] = '--port='.$cfg['port'];
                    }
                }
                $args[] = $cfg['database'];
                (new Process($args, null, ['MYSQL_PWD'=>$cfg['password'] ?? ''], null, 3600))->mustRun();
            } else {
                throw new RuntimeException('仅支持 SQLite 和 MySQL');
            }
            $assets = config('filesystems.disks.local.root');
            if (is_dir($assets) && !File::copyDirectory($assets, $dir.'/private')) {
                throw new RuntimeException('附件备份失败');
            }
            $manifest = json_encode(self::checksums($dir), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (file_put_contents($dir.'/manifest.json',$manifest) !== strlen($manifest)
                || !rename($dir,$root.'/'.$name)) throw new RuntimeException('备份写入失败');
            return $name;
        } finally {
            if (is_dir($dir)) File::deleteDirectory($dir);
        }
    }

    private static function checksums(string $dir): array
    {
        $hashes = [];
        foreach (File::allFiles($dir,true) as $file) {
            $path = $file->getRelativePathname();
            if ($path === 'manifest.json') continue;
            if ($file->isLink() || !($hash = hash_file('sha256',$file->getPathname()))) {
                throw new RuntimeException('备份文件不可读');
            }
            $hashes[$path] = $hash;
        }
        ksort($hashes);
        return $hashes;
    }

    public static function restore(string $name): string
    {
        if (!preg_match('/^\d{8}-\d{6}-[a-f0-9]{8}$/D',$name)) throw new RuntimeException('备份名称无效');
        $from = storage_path('backups/'.$name);
        $expected = json_decode(File::get($from.'/manifest.json'),true,flags:JSON_THROW_ON_ERROR);
        if (!isset($expected['database.sqlite']) && !isset($expected['database.sql'])) {
            throw new RuntimeException('缺少数据库文件');
        }
        $target = storage_path('restored/'.$name.'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($target,0700);
        try {
            if (!File::copyDirectory($from,$target) || self::checksums($target) !== $expected) {
                throw new RuntimeException('恢复失败，文件校验不一致');
            }
            if (isset($expected['database.sqlite'])) {
                $pdo = new \PDO('sqlite:'.$target.'/database.sqlite');
                if ($pdo->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
                    throw new RuntimeException('SQLite 完整性检查失败');
                }
            }
            return $target;
        } catch (\Throwable $e) {
            File::deleteDirectory($target);
            throw $e;
        }
    }

    public static function prune(?int $keepDays = null): int
    {
        $days = $keepDays ?? (int) config('procurement.backup_keep_days', 30);
        $root = storage_path('backups');
        if ($days <= 0 || !is_dir($root)) {
            return 0;
        }
        $entries = [];
        foreach (File::directories($root) as $dir) {
            $name = basename($dir);
            if (preg_match('/^(\d{8}-\d{6})-[a-f0-9]{8}$/D', $name, $m)) {
                $entries[$name] = ['dir' => $dir, 'stamp' => $m[1]];
            }
        }
        if (count($entries) <= 1) {
            return 0;
        }
        krsort($entries);
        $cutoff = now()->subDays($days);
        $removed = 0;
        $first = true;
        foreach ($entries as $entry) {
            if ($first) {
                $first = false;
                continue;
            }
            $at = Carbon::createFromFormat('Ymd-His', $entry['stamp']);
            if ($at && $at->lt($cutoff) && File::deleteDirectory($entry['dir'])) {
                $removed++;
            }
        }
        return $removed;
    }
}
