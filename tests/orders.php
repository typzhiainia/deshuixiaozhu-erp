<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FulfillmentController;
use App\Http\Controllers\OrderController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../vendor/autoload.php';
foreach (['APP_ENV'=>'local','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:','SESSION_DRIVER'=>'array'] as $key=>$value) {
    $_SERVER[$key] = $_ENV[$key] = $value;
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
function checkOrder(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
checkOrder(DB::connection()->getDatabaseName() === ':memory:' && DB::getDriverName() === 'sqlite', 'Requires in-memory SQLite');
Carbon::setTestNow('2026-12-01 09:00:00');
config(['procurement.cutoff'=>'21:00']);
checkOrder(Artisan::call('migrate', ['--force'=>true]) === 0, 'Migration failed');
checkOrder(Artisan::call('procurement:demo') === 0, 'Demo failed');
$buyer = User::where('username','demo-a')->firstOrFail();
$admin = User::where('username','demo-admin')->firstOrFail();
function orderRequest(User $actor, array $data): Request {
    $request = Request::create('/', 'POST', $data);
    $request->setUserResolver(fn()=>$actor);
    return $request;
}
$orders = new OrderController();
$payload = ['token'=>(string) Str::uuid(),'delivery_date'=>'2026-12-02','items'=>[1=>'10']];
$orders->submit(orderRequest($buyer,$payload));
$orders->submit(orderRequest($buyer,$payload));
checkOrder(DB::table('orders')->count() === 1, 'Duplicate submission');
$orders->change(orderRequest($buyer,['version'=>1,'items'=>[1=>'8']]),1);
foreach ([[1,1],[2,999]] as [$version,$line]) {
    try {
        $orders->change(orderRequest($buyer,['version'=>$version,'items'=>[$line=>'3']]),1);
        throw new RuntimeException('Invalid change accepted');
    } catch (ValidationException $expected) {
        checkOrder(isset($expected->errors()[$version===1?'order':'items']), 'Unexpected rejection');
    }
}
$payload['token'] = (string) Str::uuid();
$orders->submit(orderRequest($buyer,$payload));
$orders->cancel(orderRequest($buyer,['version'=>1]),2);
checkOrder(DB::table('operation_logs')->orderBy('id')->pluck('action')->all() ===
    ['提交订货单','修改订货单','提交订货单','撤销订货单'], 'Audit mismatch');
Carbon::setTestNow('2026-12-02 09:00:00');
$delivery = new FulfillmentController();
$delivery->deliver(orderRequest($admin,['version'=>2,'items'=>[1=>'6'],'shortages'=>[1=>'resend']]),1);
$child = DB::table('orders')->where('source_order_id',1)->sole();
$line = DB::table('order_lines')->where('order_id',$child->id)->sole();
checkOrder((int)$line->requested === 200, 'Incorrect shortage');
Carbon::setTestNow('2026-12-03 09:00:00');
$delivery->deliver(orderRequest($admin,['version'=>1,'items'=>[$line->id=>'2']]),$child->id);
$data = (new DashboardController())->index(Request::create('/'))->getData();
checkOrder($data['trend']['2026-12-02'] === [3600,2700], 'Original order mismatch');
checkOrder($data['trend']['2026-12-03'] === [0,900], 'Supplement double-counted');
checkOrder((int)$data['ranking']->sole()->quantity === 800, 'Ranking mismatch');
echo "Orders OK\n";
$filter = Request::create('/admin/supplier','GET',[
    'tab'=>'logs','actor'=>$buyer->name,'target'=>DB::table('orders')->find(1)->number,
]);
$logs = (new App\Http\Controllers\Supplier())->index($filter)->getData()['logs'];
checkOrder($logs->total()===2, 'Incorrect audit filtering');
$other = User::where('username','demo-b')->firstOrFail();
$driver = new User(['role'=>'driver','active'=>true]);
$driver->id = 999;
foreach ([$other,$driver] as $actor) {
    try {
        $orders->detail(orderRequest($actor,[]),1);
        throw new RuntimeException('Unexpected access');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $error) {
        checkOrder($error->getStatusCode() === 404,'Visibility error');
    }
}
$finance = new App\Http\Controllers\Statements();
$period = orderRequest($admin,['period'=>'2026-12']);
$finance->confirm($period,'unit-1');
$finance->confirm($period,'unit-1');
checkOrder(DB::table('statements')->sole()->amount_cents === 3600, 'Duplicate confirmation');
try {
    $delivery->deliver(orderRequest($admin,['version'=>3,'reason'=>'调整','items'=>[1=>'7']]),1);
    throw new RuntimeException('Locked order was changed');
} catch (ValidationException $e) {
    checkOrder(isset($e->errors()['reason']), 'Unexpected correction rejection');
}
$payload['token'] = (string) Str::uuid();
$payload['delivery_date'] = '2026-12-05';
try {
    $orders->submit(orderRequest($buyer,$payload));
    throw new RuntimeException('New order in locked period');
} catch (ValidationException $e) {
    checkOrder(str_contains($e->getMessage(),'对账'), 'Unexpected order rejection');
}
echo "Audit, access and statement locks OK\n";
