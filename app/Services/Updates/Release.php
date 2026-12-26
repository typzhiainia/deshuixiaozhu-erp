<?php

namespace App\Services\Updates;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use ZipArchive;

class Release
{
    public const DIRECTORIES = ['app','config','database/migrations','lang','public/assets','resources','routes','vendor'];
    public const ROOT_FILES = ['artisan','composer.json','composer.lock','bootstrap/app.php','bootstrap/providers.php',
        'public/index.php','public/.htaccess','public/manifest.webmanifest','public/sw.js','public/.well-known/assetlinks.json','public/robots.txt',
        'README.md','GUIDE.md','CHANGELOG.md','LICENSE','ASSETS.md','.env.example'];

    public static function server(string $channel = 'official'): string
    {
        if ($channel === 'github') return '';
        if ($channel !== 'official') throw new RuntimeException('更新源无效。');
        $url = config('updates.server') ?: 'https://data.centos.club';
        $local = app()->environment(['local','testing']) && preg_match('~^http://127\.0\.0\.1(:[0-9]+)?$~D',$url);
        if (!$local && (!filter_var($url,FILTER_VALIDATE_URL) || !preg_match('~^https://[a-zA-Z0-9.-]+(:[0-9]+)?$~D',$url))) {
            throw new RuntimeException('UPDATE_SERVER 必须是 HTTPS 站点根地址。');
        }
        return $url;
    }

    public static function reportInstall(): void
    {
        if (!config('updates.telemetry') || !($server=self::server())) return;
        $path = Updater::path('instance');
        if (!is_file($path)) {
            $file = @fopen($path,'xb');
            if (!$file) return;
            fwrite($file,bin2hex(random_bytes(32)));
            fclose($file);
        }
        $id = trim(file_get_contents($path));
        if (!preg_match('/^[a-f0-9]{64}$/D',$id)) throw new RuntimeException('安装标识无效。');
        Http::withoutRedirecting()->timeout(8)->post($server.'/report.php',[
            'id'=>hash_hmac('sha256',$server,$id),'version'=>config('updates.version'),
        ])->throw();
    }

    public static function latest(string $channel = 'official'): array
    {
        if ($server=self::server($channel)) {
            $response=Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(15)->get($server.'/api/v1/releases/latest');
            if (!$response->ok()) throw new RuntimeException('更新中心未提供正式版本。');
            $release=$response->json();
            $version=$release['version'] ?? '';
            $digest=$release['digest'] ?? '';
            if (!preg_match('/^\d+\.\d+\.\d+$/D',$version) || !preg_match('/^sha256:[a-f0-9]{64}$/D',$digest)) {
                throw new RuntimeException('更新中心版本信息无效。');
            }
            return [
                'tag'=>'v'.$version,'version'=>$version,'digest'=>$digest,'ready'=>true,'source'=>$server,
                'notes'=>mb_substr((string)($release['notes'] ?? ''),0,6000),'checked'=>now()->toDateTimeString(),
            ];
        }
        $release = Http::acceptJson()->withUserAgent('Deshui-ERP')->connectTimeout(5)->timeout(15)
            ->get('https://api.github.com/repos/'.config('updates.repository').'/releases/latest')->throw()->json();
        $tag = $release['tag_name'] ?? '';
        if (!preg_match('/^v?\d+\.\d+\.\d+$/D',$tag) || ($release['draft'] ?? true) || ($release['prerelease'] ?? true)) {
            throw new RuntimeException('未找到有效正式版本。');
        }
        $assets = array_column($release['assets'] ?? [],null,'name');
        $name = 'v'.ltrim($tag,'v').'.zip';
        if (!isset($assets[$name])) $name = 'erp.zip';
        $asset = $assets[$name] ?? [];
        $digest = $asset['digest'] ?? '';
        return [
            'tag'=>$tag, 'version'=>ltrim($tag,'v'), 'source'=>'',
            'notes'=>mb_substr((string)($release['body'] ?? ''),0,6000),
            'ready'=>preg_match('/^sha256:[a-f0-9]{64}$/D',$digest)===1,
            'digest'=>$digest,'asset'=>$name,
            'checked'=>now()->toDateTimeString(),
        ];
    }

    public static function files(string $root): array
    {
        $files = [];
        foreach (self::ROOT_FILES as $name) {
            if (is_file("$root/$name")) $files[$name] = "$root/$name";
        }
        foreach (self::DIRECTORIES as $name) {
            $dir = "$root/$name";
            if (!is_dir($dir) || is_link($dir)) throw new RuntimeException("目录异常：$name");
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir,\FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isLink()) throw new RuntimeException('程序目录不能包含符号链接。');
                if (!$file->isFile() || $file->getFilename() === '.DS_Store') continue;
                $path = $file->getPathname();
                $files[substr($path,strlen($root)+1)] = $path;
            }
        }
        ksort($files);
        return $files;
    }

    public static function fingerprint(string $root): string
    {
        $hash = hash_init('sha256');
        foreach (self::files($root) as $name=>$path) {
            hash_update($hash,$name."\0".hash_file('sha256',$path)."\n");
        }
        return hash_final($hash);
    }

    public static function pack(string $target): void
    {
        if (file_exists($target) || !mkdir($target,0700,true)) throw new RuntimeException('请指定新输出目录。');
        $zip = new ZipArchive();
        if ($zip->open($target.'/v'.config('updates.version').'.zip',ZipArchive::CREATE) !== true) throw new RuntimeException('无法创建更新包。');
        foreach (self::files(base_path()) as $name=>$path) {
            if (!$zip->addFile($path,$name)) throw new RuntimeException('写入更新包失败。');
        }
        if (!$zip->close()) throw new RuntimeException('生成压缩文件失败。');
    }

    private static function download(string $url, string $path, int $limit, bool $redirects): void
    {
        $stream = Http::withUserAgent('Deshui-ERP')->connectTimeout(10)->timeout(180)
            ->withOptions(['stream'=>true,'allow_redirects'=>$redirects ? ['max'=>4,'protocols'=>['https']] : false])
            ->get($url)->throw()->toPsrResponse()->getBody();
        $out = fopen($path,'xb');
        try {
            while (!$stream->eof()) {
                $part = $stream->read(65536);
                $limit -= strlen($part);
                if ($limit < 0 || ($part === '' && !$stream->eof()) || fwrite($out,$part)!==strlen($part)) {
                    throw new RuntimeException('下载超限或写入失败。');
                }
            }
        } finally {
            fclose($out);
            $stream->close();
        }
    }

    public static function fetch(string $tag, string $dir, string $asset = 'erp.zip', string $channel = 'official'): void
    {
        if (!preg_match('/^v?\d+\.\d+\.\d+$/D',$tag)) throw new RuntimeException('版本无效。');
        if ($server=self::server($channel)) {
            self::download($server.'/api/v1/releases/download?v='.ltrim($tag,'v'),"$dir/erp.zip",268435456,false);
            return;
        }
        $url = 'https://github.com/'.config('updates.repository')."/releases/download/$tag/";
        if (!in_array($asset,['erp.zip','v'.ltrim($tag,'v').'.zip'],true)) throw new RuntimeException('更新包文件名无效。');
        self::download($url.$asset,"$dir/erp.zip",268435456,true);
    }

    public static function unpack(string $dir, string $target, string $version, string $digest, bool &$createdTarget = false): void
    {
        if (!version_compare($version,config('updates.version'),'>')
            || !hash_equals($digest,'sha256:'.hash_file('sha256',"$dir/erp.zip"))) {
            throw new RuntimeException('更新包内容或版本不匹配。');
        }
        $zip = new ZipArchive();
        if ($zip->open("$dir/erp.zip") !== true || $zip->numFiles > 50000) throw new RuntimeException('无效压缩包。');
        $size = 0;
        for ($i=0;$i<$zip->numFiles;$i++) {
            $entry = $zip->statIndex($i);
            $name = $entry['name'];
            $size += $entry['size'];
            $zip->getExternalAttributesIndex($i,$os,$attrs);
            if ($size > 1073741824 || (($attrs>>16)&0170000)===0120000
                || str_contains($name,'\\') || preg_match('~(^|/)(\.{0,2})(/|$)|:~',$name)
                || (!in_array($name,self::ROOT_FILES,true) && !preg_match('~^(app|config|database/migrations|lang|public/assets|resources|routes|vendor)/~',$name))) {
                throw new RuntimeException('更新包包含异常文件。');
            }
        }
        if (!mkdir($target,0755)) throw new RuntimeException('候选版本目录创建失败。');
        $createdTarget = true;
        if (!$zip->extractTo($target)) throw new RuntimeException('更新包解压失败。');
        $zip->close();
        foreach (['artisan','vendor/autoload.php','bootstrap/app.php','public/index.php','config/updates.php'] as $file) {
            if (!is_file("$target/$file")) throw new RuntimeException('更新包缺少必需文件。');
        }
    }
}
