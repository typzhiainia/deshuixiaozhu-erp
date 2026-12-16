<?php
use App\Services\Updates\Release;
use App\Services\Updates\Updater;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

function assertUpdate(bool $result, string $message): void
{
    if (!$result) throw new RuntimeException($message);
}

if (($argv[1] ?? '') !== 'isolated') {
    require __DIR__.'/../vendor/autoload.php';
    $fs = new Filesystem();
    $tmp = sys_get_temp_dir().'/erp-release-'.bin2hex(random_bytes(6));
    mkdir($tmp,0700);
    $tmp = realpath($tmp);
    try {
        $base = "$tmp/original";
        foreach (Release::files(dirname(__DIR__)) as $name=>$file) {
            $fs->ensureDirectoryExists(dirname("$base/$name"));
            copy($file,"$base/$name");
        }
        foreach (['bootstrap/cache','storage/app/private','storage/framework/views','storage/framework/sessions',
                  'storage/framework/cache/data','storage/logs'] as $dir) $fs->ensureDirectoryExists("$base/$dir");
        touch("$base/database/database.sqlite");
        file_put_contents("$base/.env","APP_ENV=local\nAPP_KEY=base64:".base64_encode(random_bytes(32)).
            "\nDB_CONNECTION=sqlite\nDB_DATABASE=$base/database/database.sqlite\nUPDATE_ROOT=$tmp\n");
        $env = array_fill_keys(['LARAVEL_STORAGE_PATH','DB_CONNECTION','DB_URL','DB_DATABASE','UPDATE_ROOT',
            'APP_ENV','APP_KEY','APP_CONFIG_CACHE'],false);
        $process = new Process([PHP_BINARY,__FILE__,'isolated',$tmp],$base,$env,null,180);
        $process->run(fn($type,$buffer)=>print($buffer));
        assertUpdate($process->isSuccessful(),'Upgrade tests failed');
    } finally {
        $fs->deleteDirectory($tmp);
    }
    exit;
}

$tmp = $argv[2];
assertUpdate(getcwd()==="$tmp/original" && is_file("$tmp/original/database/database.sqlite"),'Test directory required');
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
assertUpdate(config('updates.root')===$tmp && DB::getDatabaseName()==="$tmp/original/database/database.sqlite",'Not isolated');
assertUpdate(Artisan::call('migrate',['--force'=>true])===0 && Artisan::call('procurement:demo')===0,'Fixture failed');
file_put_contents(storage_path('app/private/sample.txt'),'test');
Updater::init();
$version = '9.8.7';
$tag = 'v'.$version;
$package = "$tmp/package";
Http::preventStrayRequests();
Http::fake(function ($request) use ($tag,$package,$version) {
    if ($request->url()==='https://data.centos.club/api/v1/releases/latest') return Http::response([
        'version'=>$version,'digest'=>'sha256:'.str_repeat('a',64),'notes'=>'Official release',
    ]);
    if ($request->url()==="https://data.centos.club/api/v1/releases/download?v=$version") return Http::response('official-zip');
    if (str_contains($request->url(),'api.github.com')) return Http::response([
        'tag_name'=>$tag,'draft'=>false,'prerelease'=>false,'body'=>'Test',
        'assets'=>[['name'=>$tag.'.zip','digest'=>is_file("$package/v$version.zip") ? 'sha256:'.hash_file('sha256',"$package/v$version.zip") : null]],
    ]);
    return Http::response(file_get_contents($package.'/'.basename($request->url())));
});
assertUpdate(Release::latest()['source']==='https://data.centos.club','Official channel is not default');
Release::fetch($tag, $tmp);
assertUpdate(file_get_contents("$tmp/erp.zip")==='official-zip','Official download endpoint mismatch');
unlink("$tmp/erp.zip");
assertUpdate(!Release::latest('github')['ready'],'Missing digest accepted');
$admin = DB::table('users')->where('role','admin')->value('id');
$config = base_path('config/updates.php');
$original = file_get_contents($config);
function fixturePackage(bool $fail): void
{
    $previous = config('updates.version');
    global $original,$config,$version,$package,$tmp;
    $console = base_path('routes/console.php');
    $code = file_get_contents($console);
    file_put_contents($config,str_replace(config('updates.version'),$version,$original));
    if ($fail) file_put_contents($console,str_replace("if (\$this->argument('mode') === 'verify' &&", "if (\$this->argument('mode') === 'verify') return 1;\n    if (false &&",$code));
    $migration = base_path('database/migrations/2099_01_01_000000_probe.php');
    file_put_contents($migration, '<?php return new class extends Illuminate\Database\Migrations\Migration {
        public function up(): void { Illuminate\Support\Facades\DB::statement("CREATE TABLE update_probe (id INTEGER)"); }
    };');
    config(['updates.version'=>$version]);
    Release::pack($package);
    Updater::write('latest-github',Release::latest('github'));
    config(['updates.version'=>$previous]);
    unlink($migration);
    file_put_contents($config,$original);
    file_put_contents($console,$code);
}
function runUpdate(bool $success): void
{
    global $tag,$admin,$tmp;
    Updater::request($tag,$admin,'github');
    try {
        Updater::run();
    } catch (Throwable $error) {
        if ($success) {
            foreach (glob(storage_path('logs/*')) as $log) echo substr(file_get_contents($log),-2200);
            throw $error;
        }
    }
    $history = Updater::read('history');
    echo $history[0]['stage']."\n";
    assertUpdate(empty($history[0]['failed'])===$success,'Incorrect outcome');
    assertUpdate((realpath("$tmp/current")!==base_path())===$success,'Wrong active version');
}
fixturePackage(true);
// An interrupted job must never reclaim an existing release directory.
$existingId = '1234567890abcdef';
mkdir("$tmp/releases/$existingId");
Updater::write('pending',['id'=>$existingId,'stage'=>'检查环境']);
try {
    Updater::run();
    throw new LogicException('Interrupted job was accepted');
} catch (RuntimeException $error) {
    assertUpdate(str_contains($error->getMessage(), '未切换版本'), 'Unexpected interruption result');
}
assertUpdate(is_dir("$tmp/releases/$existingId"),'Existing release was removed');
rmdir("$tmp/releases/$existingId");
file_put_contents($config,"\n",FILE_APPEND);
assertUpdate(in_array(false,Updater::checks(),true),'Local changes ignored');
file_put_contents($config,$original);
rename("$package/v$version.zip","$package/original.zip");
file_put_contents("$package/v$version.zip",'invalid');
runUpdate(false);
assertUpdate(!isset(Updater::read('history')[0]['backup']),'Invalid digest reached backup');
rename("$package/original.zip","$package/v$version.zip");
runUpdate(false);
assertUpdate(str_contains(Updater::read('history')[0]['stage'],'已回退'),'Rollback not executed');
assertUpdate(glob("$tmp/releases/*") === [],'Failed release directory not cleaned up');
rename($package,"$tmp/broken");
fixturePackage(false);
runUpdate(true);
assertUpdate(!Illuminate\Support\Facades\Schema::hasTable('update_probe'),'Original database changed');
$db = new PDO("sqlite:$tmp/current/database/database.sqlite");
assertUpdate($db->query('SELECT COUNT(*) FROM update_probe')->fetchColumn()===0,'Migration missing');
assertUpdate(file_get_contents("$tmp/current/storage/app/private/sample.txt")==='test','Attachment missing');
assertUpdate(realpath("$tmp/current/.env")===base_path('.env'),'Configuration not retained');
echo "Updates OK\n";
