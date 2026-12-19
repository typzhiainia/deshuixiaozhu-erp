<?php

use App\Http\Controllers\Accounts;
use App\Http\Controllers\ContainerController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\Supplier;
use App\Models\User;
use App\Services\MonthlyLedger;
use App\Services\PayablesLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;

require __DIR__.'/../vendor/autoload.php';
foreach (['APP_ENV' => 'local', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'SESSION_DRIVER' => 'array'] as $k => $v) {
    $_SERVER[$k] = $_ENV[$k] = $v;
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function checkNiche(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$makeReq = function (User $user, string $method, string $uri, array $params = []) use ($app): Request {
    $req = Request::create($uri, $method, $params);
    $req->setLaravelSession($app->make('session')->driver());
    $req->setUserResolver(fn () => $user);
    $app->instance('request', $req);
    $app->make('auth')->setUser($user);
    View::share('errors', new ViewErrorBag());
    return $req;
};

Artisan::call('migrate', ['--force' => true]);

$admin = User::create([
    'name' => '测试管理员',
    'username' => 'admin',
    'password' => 'Secret-Pass-123!',
    'role' => 'admin',
    'active' => true,
]);

$unitId = DB::table('units')->insertGetId([
    'name' => '示例餐饮客户',
    'contact' => '李经理',
    'phone' => '13900001111',
    'address' => '示范路 88 号',
    'discount_bp' => 9500, // 95折
]);

$prodA = DB::table('products')->insertGetId([
    'sku' => 'SKU-N-01',
    'name' => '土豆',
    'category' => '根茎类',
    'spec' => '10kg/袋',
    'measure' => '袋',
    'price_cents' => 3000,
    'tax_rate_bp' => 900,
    'active' => true,
    'trace_required' => false,
]);

$prodB = DB::table('products')->insertGetId([
    'sku' => 'SKU-N-02',
    'name' => '大白菜',
    'category' => '叶菜类',
    'spec' => '5kg/箱',
    'measure' => '箱',
    'price_cents' => 2000,
    'tax_rate_bp' => 0,
    'active' => true,
    'trace_required' => false,
]);

$period = now()->format('Y-m');
$today = today()->toDateString();

// 1. 回款抹零验证：应收 100.00，实收 96.50 + 抹零 3.50 => 待收 0
$orderId = DB::table('orders')->insertGetId([
    'number' => 'ORD-NICHE-01',
    'unit_id' => $unitId,
    'unit_name' => '示例餐饮客户',
    'billing_entity_id' => null,
    'user_id' => $admin->id,
    'delivery_date' => $today,
    'cutoff_at' => now()->endOfDay(),
    'contact' => '李经理',
    'phone' => '13900001111',
    'address' => '示范路 88 号',
    'status' => 'delivered',
    'submit_token' => (string) Str::uuid(),
    'version' => 2,
    'created_at' => now(),
    'updated_at' => now(),
]);
DB::table('order_lines')->insert([
    [
        'order_id' => $orderId,
        'product_id' => $prodA,
        'name' => '土豆',
        'spec' => '10kg/袋',
        'measure' => '袋',
        'requested' => 200, // 2袋
        'actual' => 200,
        'price_cents' => 2500, // 50元 (历史最低 25元)
        'tax_rate_bp' => 900,
    ],
    [
        'order_id' => $orderId,
        'product_id' => $prodB,
        'name' => '大白菜',
        'spec' => '5kg/箱',
        'measure' => '箱',
        'requested' => 250, // 2.5箱
        'actual' => 250,
        'price_cents' => 2000, // 50元
        'tax_rate_bp' => 0,
    ],
]);

$accounts = new Accounts();
$accounts->store($makeReq($admin, 'POST', '/admin/receipts', [
    'unit_id' => $unitId,
    'period' => $period,
    'amount' => '96.50',
    'write_off' => '3.50',
    'token' => (string) Str::uuid(),
    'note' => '客户实转96.5元，抹零3.5元结清',
]));
$ledger = MonthlyLedger::report($period);
$unitRow = $ledger['rows']['unit-'.$unitId];
checkNiche($unitRow['due'] === 10000, 'Expected due 10000, got '.$unitRow['due']);
checkNiche($unitRow['paid'] === 10000, 'Expected paid (including write_off) 10000, got '.$unitRow['paid']);
checkNiche($ledger['totals']['open'] === 0, 'Expected open balance 0 after write_off, got '.$ledger['totals']['open']);

$aging = PayablesLedger::aging($today);
$arRow = collect($aging['receivables']['rows'])->firstWhere('key', 'unit-'.$unitId);
checkNiche($arRow !== null && $arRow['total_paid'] === 10000 && $arRow['open'] === 0, 'Aging should include write_off_cents');
echo "  [1] 回款抹零：实收 96.50 + 抹零 3.50 自动结清应收 100.00 并同步账龄 ✓\n";

// 2. 周转筐借还台账验证：发出 10，收回 6，幂等重提不重复累加 => 欠 4
$containers = new ContainerController();
$lendToken = (string) Str::uuid();
$containers->store($makeReq($admin, 'POST', '/admin/containers', [
    'unit_id' => $unitId,
    'container_name' => '周转筐',
    'kind' => 'lend',
    'quantity' => 10,
    'occurred_on' => $today,
    'note' => '早班送货发出',
    'token' => $lendToken,
]));
$containers->store($makeReq($admin, 'POST', '/admin/containers', [
    'unit_id' => $unitId,
    'container_name' => '周转筐',
    'kind' => 'lend',
    'quantity' => 10,
    'occurred_on' => $today,
    'note' => '重复提交测试',
    'token' => $lendToken,
]));
$containers->store($makeReq($admin, 'POST', '/admin/containers', [
    'unit_id' => $unitId,
    'container_name' => '周转筐',
    'kind' => 'return',
    'quantity' => 6,
    'occurred_on' => $today,
    'note' => '收回空筐',
    'token' => (string) Str::uuid(),
]));
$cView = $containers->index($makeReq($admin, 'GET', '/admin/containers', ['unit_id' => $unitId]));
$cData = $cView->getData();
checkNiche($cData['totalOutstanding'] === 4 && $cData['totalLent'] === 10 && $cData['totalReturned'] === 6, 'Container balance mismatch');
checkNiche(str_contains($cView->render(), '欠 4'), 'Container view should show outstanding 4');
echo "  [2] 周转筐借还台账：发出 10、幂等防重、收回 6、当前欠还 4 ✓\n";

// 3. 客户专属报价单验证：合同价 > 等级折扣价 > 基础价
DB::table('contract_prices')->insert([
    'unit_id' => $unitId,
    'product_id' => $prodA,
    'effective_on' => $today,
    'price_cents' => 2600,
]);
$supCtrl = new Supplier();
$quoteView = $supCtrl->quote($makeReq($admin, 'GET', '/admin/supplier/prices/quote', ['unit_id' => $unitId, 'day' => $today]));
$quoteProducts = collect($quoteView->getData()['products'])->keyBy('id');
checkNiche($quoteProducts->get($prodA)->effective_price_cents === 2600 && $quoteProducts->get($prodA)->source === '合同价', 'Quote contract price mismatch');
checkNiche($quoteProducts->get($prodB)->effective_price_cents === 1900 && $quoteProducts->get($prodB)->source === '等级折扣', 'Quote discount price mismatch');
checkNiche(str_contains($quoteView->render(), '示例餐饮客户'), 'Quote sheet missing customer name');
echo "  [3] 客户专属报价单：合同价 26.00 与 95折 19.00 匹配及打印页渲染 ✓\n";

// 4. 历史成交价参考验证：代客下单页自动带出历史成交价
$orderCtrl = new OrderController();
$adminOrderView = $orderCtrl->adminCreate($makeReq($admin, 'GET', '/admin/orders/new', ['unit_id' => $unitId, 'delivery_date' => $today]));
$hp = $adminOrderView->getData()['historyPrices'];
checkNiche(isset($hp[$prodA]) && $hp[$prodA]['last_cents'] === 2500 && $hp[$prodA]['min_cents'] === 2500, 'Historical selling price hint mismatch');
checkNiche(str_contains($adminOrderView->render(), '上次 ¥25.00'), 'Admin order view missing historical price hint');
echo "  [4] 历史成交价参考：代客下单页正确提示上次与最低成交价 ✓\n";

echo "Niche features OK\n";
