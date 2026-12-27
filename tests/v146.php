<?php

require __DIR__.'/../vendor/autoload.php';

use App\Http\Controllers\InventoryController;
use App\Http\Controllers\ProcessController;
use App\Http\Controllers\WarehouseController;
use App\Http\Middleware\RequireRole;
use App\Models\User;
use App\Services\Inventory;
use App\Services\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'SESSION_DRIVER' => 'array'] as $k => $v) {
    $_SERVER[$k] = $_ENV[$k] = $v;
}

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function check146(bool $ok, string $msg): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
}

Artisan::call('migrate', ['--force' => true]);
$admin = User::create(['username' => 'admin', 'name' => '管理员', 'role' => 'admin', 'password' => 'StrongPass123!', 'active' => true]);
$finance = User::create(['username' => 'finance', 'name' => '财务', 'role' => 'finance', 'password' => 'StrongPass123!', 'active' => true]);
$buyerUnit = DB::table('units')->insertGetId(['name' => '测试食堂', 'contact' => '张三', 'phone' => '13800000000', 'address' => '测试地址', 'created_at' => now(), 'updated_at' => now()]);
$buyer = User::create(['username' => 'buyer', 'name' => '采购', 'role' => 'buyer', 'unit_id' => $buyerUnit, 'password' => 'StrongPass123!', 'active' => true]);

$rawPotato = DB::table('products')->insertGetId([
    'name' => '毛土豆', 'spec' => '散装', 'measure' => '斤', 'category' => '蔬菜',
    'price_cents' => 300, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
]);
$peeledPotato = DB::table('products')->insertGetId([
    'name' => '净土豆', 'spec' => '去皮', 'measure' => '斤', 'category' => '蔬菜',
    'price_cents' => 450, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
]);

$makeReq = function (string $uri, string $method, User $user, array $data = []) {
    $req = Request::create($uri, $method, $data);
    $store = app('session')->driver();
    $store->start();
    $store->put('auth_version', (int) ($user->auth_version ?: 1));
    $req->setLaravelSession($store);
    $req->setUserResolver(fn () => $user);
    app('auth')->setUser($user);
    app()->instance('request', $req);
    View::share('errors', new ViewErrorBag());
    View::share('workspace', Workspace::context($user));
    return $req;
};

$whCtrl = app(WarehouseController::class);
$procCtrl = app(ProcessController::class);
$invCtrl = app(InventoryController::class);
$mw = new RequireRole();

// 1. Default warehouse exists
$mainWh = DB::table('warehouses')->where('is_default', true)->first();
check146((bool) $mainWh, 'Default warehouse 主仓 must exist');

// 2. Create second warehouse
$res = $whCtrl->store($makeReq('/admin/warehouses', 'POST', $admin, ['name' => '城北冷库', 'code' => 'cold-1', 'address' => '城北市场']));
check146($res->getStatusCode() === 302, 'Create warehouse should redirect 302');
$coldWh = DB::table('warehouses')->where('name', '城北冷库')->first();
check146($coldWh && $coldWh->code === 'COLD-1', 'Cold warehouse should be created with uppercase code');

// 3. Cannot deactivate default warehouse
$deactFailed = false;
try {
    $whCtrl->update($makeReq("/admin/warehouses/{$mainWh->id}", 'POST', $admin, ['name' => '主仓', 'code' => 'MAIN', 'active' => 0]), (int) $mainWh->id);
} catch (ValidationException) {
    $deactFailed = true;
}
check146($deactFailed, 'Default warehouse deactivation must fail validation');

// 4. Stock inbound to main warehouse: 100 qty raw potato @ 2.00 = ¥200.00
Inventory::record([
    'token' => (string) Str::uuid(),
    'warehouse_id' => $mainWh->id,
    'kind' => 'opening',
    'product_id' => $rawPotato,
    'quantity' => '100',
    'unit_cost' => '2.00',
    'note' => '期初建账',
], $admin->id);

// 5. Transfer 30 qty from main to cold warehouse (cost = ¥60.00)
$trToken = (string) Str::uuid();
$trPayload = [
    'token' => $trToken,
    'from_warehouse_id' => $mainWh->id,
    'to_warehouse_id' => $coldWh->id,
    'occurred_on' => now()->toDateString(),
    'note' => '冷库分仓',
    'items' => [['product_id' => $rawPotato, 'quantity' => '30']],
];
$res = $whCtrl->transfer($makeReq('/admin/warehouses/transfers', 'POST', $admin, $trPayload));
check146($res->getStatusCode() === 302, 'Transfer should succeed');
$whCtrl->transfer($makeReq('/admin/warehouses/transfers', 'POST', $admin, $trPayload));
check146(DB::table('stock_transfers')->count() === 1, 'Duplicate transfer token must be idempotent');

$mainBal = DB::table('stock_movements')->where('warehouse_id', $mainWh->id)->where('product_id', $rawPotato)->latest('id')->first();
$coldBal = DB::table('stock_movements')->where('warehouse_id', $coldWh->id)->where('product_id', $rawPotato)->latest('id')->first();
check146((int) $mainBal->balance === 7000 && (int) $mainBal->balance_cents === 14000, 'Main warehouse should have 70 qty / ¥140.00');
check146((int) $coldBal->balance === 3000 && (int) $coldBal->balance_cents === 6000, 'Cold warehouse should have 30 qty / ¥60.00');

// Void transfer
$trId = (int) DB::table('stock_transfers')->value('id');
$res = $whCtrl->voidTransfer($makeReq("/admin/warehouses/transfers/{$trId}/void", 'POST', $admin, ['reason' => '录错仓库']), $trId);
check146($res->getStatusCode() === 302, 'Void transfer should succeed');
$mainBal = DB::table('stock_movements')->where('warehouse_id', $mainWh->id)->where('product_id', $rawPotato)->latest('id')->first();
$coldBal = DB::table('stock_movements')->where('warehouse_id', $coldWh->id)->where('product_id', $rawPotato)->latest('id')->first();
check146((int) $mainBal->balance === 10000 && (int) $mainBal->balance_cents === 20000, 'Main warehouse restored to 100 / ¥200.00');
check146((int) $coldBal->balance === 0 && (int) $coldBal->balance_cents === 0, 'Cold warehouse reversed to 0 / ¥0.00');
echo "  [1] 多仓库与仓间调拨：建仓、默认仓保护、等额成本调拨、幂等防重与作废冲回 ✓\n";

// 6. Create processing recipe
$res = $procCtrl->storeRecipe($makeReq('/admin/processing/recipes', 'POST', $admin, [
    'name' => '毛土豆去皮加工',
    'inputs' => [['product_id' => $rawPotato, 'quantity' => '100']],
    'outputs' => [['product_id' => $peeledPotato, 'quantity' => '85', 'cost_weight' => 100]],
]));
check146($res->getStatusCode() === 302, 'Create recipe should succeed');
$recipeId = (int) DB::table('process_recipes')->value('id');

// 7. Execute processing order: 100 raw (¥200.00) + ¥12.00 extra -> 85 peeled (¥212.00, yield 85.00%)
$poToken = (string) Str::uuid();
$poPayload = [
    'token' => $poToken,
    'recipe_id' => $recipeId,
    'input_warehouse_id' => $mainWh->id,
    'output_warehouse_id' => $coldWh->id,
    'occurred_on' => now()->toDateString(),
    'extra_cost' => '12.00',
    'note' => '食堂净菜加工',
    'inputs' => [['product_id' => $rawPotato, 'quantity' => '100']],
    'outputs' => [['product_id' => $peeledPotato, 'quantity' => '85', 'cost_weight' => 100]],
];
$res = $procCtrl->store($makeReq('/admin/processing', 'POST', $admin, $poPayload));
check146($res->getStatusCode() === 302, 'Processing order should succeed');
$procCtrl->store($makeReq('/admin/processing', 'POST', $admin, $poPayload));
check146(DB::table('process_orders')->count() === 1, 'Duplicate process token must be idempotent');

$po = DB::table('process_orders')->first();
check146((int) $po->input_cost_cents === 20000 && (int) $po->total_cost_cents === 21200 && (int) $po->yield_rate_bp === 8500, 'Process cost & yield rate mismatch');

$peeledBal = DB::table('stock_movements')->where('warehouse_id', $coldWh->id)->where('product_id', $peeledPotato)->latest('id')->first();
check146((int) $peeledBal->balance === 8500 && (int) $peeledBal->balance_cents === 21200, 'Finished goods should be 85 qty / ¥212.00');

// Void processing order
$res = $procCtrl->void($makeReq("/admin/processing/{$po->id}/void", 'POST', $admin, ['reason' => '重录单据']), (int) $po->id);
check146($res->getStatusCode() === 302, 'Void processing order should succeed');
$rawBalAfter = DB::table('stock_movements')->where('warehouse_id', $mainWh->id)->where('product_id', $rawPotato)->latest('id')->first();
$peeledBalAfter = DB::table('stock_movements')->where('warehouse_id', $coldWh->id)->where('product_id', $peeledPotato)->latest('id')->first();
check146((int) $rawBalAfter->balance === 10000 && (int) $peeledBalAfter->balance === 0, 'Void processing order must restore raw and clear output');
echo "  [2] 简易加工/拆零：配方、领料扣减、附加费分摊、出成率 85.00%、幂等与作废冲回 ✓\n";

// 8. Views & RBAC
$whHtml = $whCtrl->index($makeReq('/admin/warehouses', 'GET', $admin))->render();
check146(str_contains($whHtml, '城北冷库') && str_contains($whHtml, '仓库调拨'), 'warehouses view rendered');
$procHtml = $procCtrl->index($makeReq('/admin/processing', 'GET', $admin))->render();
check146(str_contains($procHtml, '85.00%') && str_contains($procHtml, '加工拆零'), 'processing view rendered');
$invHtml = $invCtrl->index($makeReq('/admin/inventory', 'GET', $admin))->render();
check146(str_contains($invHtml, '城北冷库') && str_contains($invHtml, '全部仓库汇总'), 'inventory view shows warehouse filter');

$blockedBuyer = false;
try {
    $mw->handle($makeReq('/admin/warehouses', 'GET', $buyer), fn () => response('OK'), 'admin', 'finance');
} catch (HttpException $e) {
    $blockedBuyer = $e->getStatusCode() === 403;
}
check146($blockedBuyer, 'Buyer must be blocked from warehouses/processing');

$blockedFinanceWrite = false;
try {
    $mw->handle($makeReq('/admin/warehouses', 'POST', $finance), fn () => response('OK'), 'admin');
} catch (HttpException $e) {
    $blockedFinanceWrite = $e->getStatusCode() === 403;
}
check146($blockedFinanceWrite, 'Finance must be blocked from POST /admin/warehouses');
echo "  [3] 权限与视图渲染：管理员/财务/买家 RBAC 隔离及全部页面渲染 ✓\n";

echo "V1.4.6 multi-warehouse & processing OK\n";
