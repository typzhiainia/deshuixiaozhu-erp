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

// Reopen lock test: direct unit receipt blocks reopen, voiding it allows reopen.
$directReceiptId = DB::table('receipts')->insertGetId([
    'unit_id' => 1, 'statement_id' => null, 'user_id' => $admin->id, 'period' => '2026-12',
    'amount_cents' => 1000, 'token' => (string) Str::uuid(), 'note' => '直接收款', 'created_at' => now(),
]);
$statementId = DB::table('statements')->where(['subject' => 'unit-1', 'period' => '2026-12'])->value('id');
try {
    $finance->reopen(orderRequest($admin, ['reason' => '重开测试']), $statementId);
    throw new RuntimeException('Reopened statement with active direct unit receipt');
} catch (ValidationException $e) {
    checkOrder(isset($e->errors()['reason']), 'Expected reopen block for direct receipt');
}
(new App\Http\Controllers\Accounts())->voidReceipt(orderRequest($admin, ['reason' => '作废测试']), $directReceiptId);
$finance->reopen(orderRequest($admin, ['reason' => '作废后重开']), $statementId);
checkOrder(DB::table('statements')->whereId($statementId)->doesntExist(), 'Voided receipt should not block reopen');
// Restore statement lock for downstream tests/inventory.php expectations.
$finance->confirm($period, 'unit-1');

// Cancelled supplement reactivation updates stale delivery_date & cutoff_at.
$buyerB = User::where('username', 'demo-b')->firstOrFail();
Carbon::setTestNow('2026-12-01 09:00:00');
$supTok = (string) Str::uuid();
$orders->submit(orderRequest($buyerB, ['token' => $supTok, 'delivery_date' => '2026-12-02', 'items' => [1 => '5']]));
$srcOrder = DB::table('orders')->where('submit_token', $supTok)->sole();
$srcLine = DB::table('order_lines')->where('order_id', $srcOrder->id)->sole();
Carbon::setTestNow('2026-12-02 09:00:00');
$delivery->deliver(orderRequest($admin, ['version' => 1, 'items' => [$srcLine->id => '3'], 'shortages' => [$srcLine->id => 'resend']]), $srcOrder->id);
$supChild = DB::table('orders')->where('source_order_id', $srcOrder->id)->sole();
checkOrder($supChild->delivery_date === '2026-12-03', 'Initial supplement date mismatch');
// Cancel supplement by changing shortage action to close.
$delivery->deliver(orderRequest($admin, ['version' => 2, 'reason' => '暂不补送', 'items' => [$srcLine->id => '3'], 'shortages' => [$srcLine->id => 'close']]), $srcOrder->id);
checkOrder(DB::table('orders')->find($supChild->id)->status === 'cancelled', 'Supplement not cancelled');
// Days later, reactivate supplement and verify delivery_date advances past today.
Carbon::setTestNow('2026-12-10 09:00:00');
$delivery->deliver(orderRequest($admin, ['version' => 3, 'reason' => '恢复补送', 'items' => [$srcLine->id => '3'], 'shortages' => [$srcLine->id => 'resend']]), $srcOrder->id);
$reactivated = DB::table('orders')->find($supChild->id);
checkOrder($reactivated->status === 'submitted' && $reactivated->delivery_date === '2026-12-11', 'Reactivated supplement kept stale delivery_date: '.$reactivated->delivery_date);
// Clean up buyerB test orders & logs so downstream tests/inventory.php sees clean December stats.
$delivery->deliver(orderRequest($admin, ['version' => 4, 'reason' => '结清测试单', 'items' => [$srcLine->id => '0'], 'shortages' => [$srcLine->id => 'close']]), $srcOrder->id);

// Contract-only product (null base price_cents) can be created via web form and is visible & savable in buyer catalog and purchase plans.
(new App\Http\Controllers\SetupController())->product(orderRequest($admin, [
    'name' => '定制专供粉', 'category' => '面粉', 'spec' => '25kg 袋装', 'measure' => '袋',
    'price' => '', 'active' => '1', 'trace_required' => '0',
]));
$customPid = (int) DB::table('products')->where('name', '定制专供粉')->value('id');
checkOrder($customPid > 0 && DB::table('products')->whereId($customPid)->value('price_cents') === null, 'Web form failed to save unpriced product');
DB::table('contract_prices')->insert([
    'unit_id' => $buyerB->unit_id, 'product_id' => $customPid, 'effective_on' => '2026-12-01', 'price_cents' => 9800,
]);
$catData = (new App\Http\Controllers\CatalogController())->catalog(orderRequest($buyerB, []))->getData();
checkOrder($catData['products']->contains('id', $customPid), 'Contract-priced product hidden from buyer catalog');
(new App\Http\Controllers\PurchasePlanController())->save(orderRequest($buyerB, [
    'plan_name' => '专供计划', 'items' => [$customPid => '2'],
]));
checkOrder(DB::table('purchase_plans')->where(['unit_id' => $buyerB->unit_id, 'name' => '专供计划'])->exists(), 'Contract-priced product rejected in purchase plan');
DB::table('purchase_plans')->where('unit_id', $buyerB->unit_id)->delete();
DB::table('contract_prices')->where('product_id', $customPid)->delete();
DB::table('products')->whereId($customPid)->delete();

echo "Audit, access and statement locks OK\n";
