<?php

/**
 * 回归测试：锁定 V1.3 审查报告中的 5 项缺陷修复。
 *
 * 1. P0 毛利口径：含税收入 − 不含税成本 → 改为不含税收入 − 不含税成本
 * 2. P0 对账单越权：单位财务只能访问本单位的结算主体
 * 3. P0 未建账商品交付：默认留痕放行，严格模式拦截
 * 4. P1 履约发货状态机：已交付订单不得再写入发货时间
 * 5. P2 账龄待定价计数：按订单行而非订单去重
 */

use App\Http\Controllers\FulfillmentController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\Statements;
use App\Models\User;
use App\Services\BusinessAnalytics;
use App\Services\PayablesLedger;
use App\Services\SystemSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
foreach (['APP_ENV' => 'local', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'SESSION_DRIVER' => 'array'] as $k => $v) {
    $_SERVER[$k] = $_ENV[$k] = $v;
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function checkFix(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

checkFix(Artisan::call('migrate', ['--force' => true]) === 0, 'Migration failed');

$today = now()->toDateString();

$unitA = DB::table('units')->insertGetId(['name' => '甲单位', 'contact' => '甲', 'phone' => '1', 'address' => 'a', 'discount_bp' => 10000, 'created_at' => now(), 'updated_at' => now()]);
$unitB = DB::table('units')->insertGetId(['name' => '乙单位', 'contact' => '乙', 'phone' => '2', 'address' => 'b', 'discount_bp' => 10000, 'created_at' => now(), 'updated_at' => now()]);

$admin = User::create(['username' => 'admin', 'name' => '管理员', 'role' => 'admin', 'unit_id' => null, 'password' => bcrypt('secret123'), 'active' => true]);
$finA = User::create(['username' => 'fin-a', 'name' => '甲财务', 'role' => 'unit_finance', 'unit_id' => $unitA, 'password' => bcrypt('secret123'), 'active' => true]);
$finB = User::create(['username' => 'fin-b', 'name' => '乙财务', 'role' => 'unit_finance', 'unit_id' => $unitB, 'password' => bcrypt('secret123'), 'active' => true]);

$makeReq = function (User $user, string $uri, array $data = []) {
    $req = Request::create($uri, 'POST', $data);
    $req->setUserResolver(fn () => $user);
    $req->setLaravelSession(app('session.store'));
    return $req;
};
$makeGet = function (User $user, string $uri, array $query = []) {
    $req = Request::create($uri, 'GET', $query);
    $req->setUserResolver(fn () => $user);
    $req->setLaravelSession(app('session.store'));
    return $req;
};

$mkProduct = function (string $name, ?int $price, int $taxBp = 1300): int {
    return DB::table('products')->insertGetId([
        'name' => $name, 'category' => '默认', 'spec' => '标准', 'measure' => '件',
        'price_cents' => $price, 'tax_rate_bp' => $taxBp, 'trace_required' => 0,
        'active' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
};
$stockIn = function (int $product, string $qty, string $unitCost) use ($admin): void {
    $quantity = (int) round((float) $qty * 100);
    $cost = (int) round((float) $unitCost * 100);
    DB::table('stock_movements')->insert([
        'product_id' => $product, 'supplier_id' => null, 'order_line_id' => null, 'user_id' => $admin->id,
        'token' => (string) Str::uuid(), 'kind' => 'opening', 'quantity' => $quantity,
        'value_cents' => (int) round($cost * $quantity / 100), 'unit_cost_cents' => $cost,
        'balance' => $quantity, 'balance_cents' => (int) round($cost * $quantity / 100),
        'note' => '测试期初', 'created_at' => now(),
    ]);
};

// ---------------------------------------------------------------- 1. 毛利口径
$p1 = $mkProduct('含税商品', 11300, 1300);   // 含税 113.00 元，不含税 100.00 元
$stockIn($p1, '10', '100.00');              // 采购入库单价 100.00 元（不含税）

$orders = new OrderController();
$fulfillment = new FulfillmentController();

$orders->adminSubmit($makeReq($admin, '/admin/orders', [
    'unit_id' => $unitA, 'delivery_date' => $today, 'token' => (string) Str::uuid(),
    'items' => [$p1 => '1'],
]));
$orderId = (int) DB::table('orders')->latest('id')->value('id');
$line = DB::table('order_lines')->where('order_id', $orderId)->first();
$fulfillment->deliver($makeReq($admin, '/orders/'.$orderId.'/deliver', [
    'version' => (int) DB::table('orders')->where('id', $orderId)->value('version'),
    'items' => [$line->id => '1'],
]), $orderId);

$report = BusinessAnalytics::report(substr($today, 0, 7));
$summary = $report['summary'];
checkFix((int) $summary['revenue_cents'] === 11300, '含税收入应为 11300，实际 '.($summary['revenue_cents'] ?? 'null'));
checkFix((int) $summary['tax_cents'] === 1300, '税额应为 1300，实际 '.($summary['tax_cents'] ?? 'null'));
checkFix((int) $summary['net_revenue_cents'] === 10000, '不含税收入应为 10000，实际 '.($summary['net_revenue_cents'] ?? 'null'));
checkFix((int) $summary['cost_cents'] === 10000, '出库成本应为 10000，实际 '.($summary['cost_cents'] ?? 'null'));
checkFix((int) $summary['gross_profit_cents'] === 0, '毛利应为 0（此前虚高为税额 1300），实际 '.($summary['gross_profit_cents'] ?? 'null'));
checkFix((int) $summary['margin_bp'] === 0, '毛利率应为 0，实际 '.($summary['margin_bp'] ?? 'null'));
checkFix((int) $summary['net_profit_cents'] === 0, '净利应为 0，实际 '.($summary['net_profit_cents'] ?? 'null'));
$invData = (new \App\Http\Controllers\InventoryController())->index($makeGet($admin, '/admin/inventory', ['month' => substr($today, 0, 7)]))->getData();
checkFix((int) $invData['revenue'] === 11300 && (int) $invData['netRevenue'] === 10000 && (int) $invData['taxAmount'] === 1300 && ((int) $invData['netRevenue'] - (int) $invData['cost']) === 0, '进销存毛利口径应与经营驾驶舱一致为不含税毛利 0');
echo "  [1] 毛利口径：含税收入 {$summary['revenue_cents']} − 税额 {$summary['tax_cents']} = 不含税 {$summary['net_revenue_cents']}，成本 {$summary['cost_cents']}，毛利 {$summary['gross_profit_cents']} ✓\n";

// ---------------------------------------------------------------- 2. 对账单越权
$statements = new Statements();
$period = substr($today, 0, 7);

$forbidden = false;
try {
    $statements->show($makeGet($finB, '/statements/unit-'.$unitA, ['period' => $period]), 'unit-'.$unitA);
} catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
    $forbidden = $e->getStatusCode() === 403;
}
checkFix($forbidden, '乙单位财务访问甲单位账期应被拒绝为 403');

$forbidden = false;
try {
    $statements->confirm($makeReq($finB, '/statements/unit-'.$unitA.'/confirm', ['period' => $period]), 'unit-'.$unitA);
} catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
    $forbidden = $e->getStatusCode() === 403;
}
checkFix($forbidden, '乙单位财务替甲单位确认账期应被拒绝为 403');
checkFix(!DB::table('statements')->where('subject', 'unit-'.$unitA)->exists(), '越权确认不应生成对账单');

$own = $statements->show($makeGet($finA, '/statements/unit-'.$unitA, ['period' => $period]), 'unit-'.$unitA);
checkFix(count($own->getData()['rows']) === 1, '甲单位财务应能读到本单位 1 行明细');
$adminView = $statements->show($makeGet($admin, '/statements/unit-'.$unitB, ['period' => $period]), 'unit-'.$unitB);
checkFix($adminView->getData()['rows'] === [], '管理员访问空账期应正常返回');

// 本单位所属的结算主体仍应可访问（避免修复过头）
$entityId = DB::table('billing_entities')->insertGetId(['name' => '甲集团']);
DB::table('units')->where('id', $unitA)->update(['billing_entity_id' => $entityId]);
DB::table('orders')->where('id', $orderId)->update(['billing_entity_id' => $entityId]);
DB::beginTransaction();
$otherOrder = (array) DB::table('orders')->find($orderId);
unset($otherOrder['id']);
$otherOrder['unit_id'] = $unitB;
$otherOrder['unit_name'] = '乙单位';
$otherOrder['number'] = 'OTHER-UNIT';
$otherLine = (array) DB::table('order_lines')->where('order_id', $orderId)->first();
unset($otherLine['id']);
$otherLine['order_id'] = DB::table('orders')->insertGetId($otherOrder);
DB::table('order_lines')->insert($otherLine);
$adminGroup = $statements->show($makeGet($admin, '/', ['period'=>$period]), 'entity-'.$entityId);
checkFix(count($adminGroup->getData()['rows']) === 2, '管理员应看到合并明细');
$groupId = DB::table('statements')->insertGetId([
    'subject'=>'entity-'.$entityId, 'period'=>$period, 'name'=>'甲集团',
    'amount_cents'=>99999, 'snapshot'=>json_encode($adminGroup->getData()['rows']),
    'invoice_path'=>'group.pdf',
]);
$entityView = $statements->show($makeGet($finA, '/statements/entity-'.$entityId, ['period' => $period]), 'entity-'.$entityId);
checkFix($entityView->getData()['statement'] === null && $entityView->getData()['receipts']->isEmpty(), '合并快照与回款不应向单位公开');
$archive = new App\Http\Controllers\InvoiceController();
checkFix($archive->invoices($makeGet($finA, '/invoices'))->getData()['invoices']->total() === 0, '合并发票不得出现在单位列表');
try {
    $statements->download($makeGet($finA, '/'), $groupId);
    checkFix(false, '单位财务不应下载合并发票');
} catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
    checkFix($e->getStatusCode() === 403, '合并发票应在读取文件之前拒绝访问');
}
DB::rollBack();
checkFix(count($entityView->getData()['rows']) === 1, '甲单位财务应能读到本单位所属结算主体的账期');
$forbidden = false;
try {
    $statements->show($makeGet($finA, '/statements/entity-'.$entityId, ['period' => $period]), 'entity-999999');
} catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
    $forbidden = $e->getStatusCode() === 403;
}
checkFix($forbidden, '访问不存在的结算主体应被拒绝');
echo "  [2] 对账单越权：跨单位访问与代确认均被 403 拦截，本单位与所属主体正常 ✓\n";

// ---------------------------------------------------------------- 3. 未建账商品交付
$p2 = $mkProduct('未建账商品', 5000, 1300);
$orders->adminSubmit($makeReq($admin, '/admin/orders', [
    'unit_id' => $unitA, 'delivery_date' => $today, 'token' => (string) Str::uuid(),
    'items' => [$p2 => '1'],
]));
$order2 = (int) DB::table('orders')->latest('id')->value('id');
$line2 = DB::table('order_lines')->where('order_id', $order2)->first();
$fulfillment->deliver($makeReq($admin, '/orders/'.$order2.'/deliver', [
    'version' => (int) DB::table('orders')->where('id', $order2)->value('version'),
    'items' => [$line2->id => '1'],
]), $order2);
$after2 = DB::table('order_lines')->where('id', $line2->id)->first();
checkFix(DB::table('orders')->where('id', $order2)->value('status') === 'delivered', '默认模式应允许未建账商品交付');
checkFix($after2->cost_cents === null, '未建账商品成本应保持为空以进入 missing 统计');
$log = DB::table('operation_logs')->where('action', '登记实送数量')->latest('id')->first();
checkFix($log !== null && str_contains((string) $log->changes, '未建账'), '操作日志应留痕未建账出库');

SystemSettings::save(['require_stock_for_delivery' => true]);
$p3 = $mkProduct('严格模式商品', 5000, 1300);
$orders->adminSubmit($makeReq($admin, '/admin/orders', [
    'unit_id' => $unitA, 'delivery_date' => $today, 'token' => (string) Str::uuid(),
    'items' => [$p3 => '1'],
]));
$order3 = (int) DB::table('orders')->latest('id')->value('id');
$line3 = DB::table('order_lines')->where('order_id', $order3)->first();
$blocked = false;
try {
    $fulfillment->deliver($makeReq($admin, '/orders/'.$order3.'/deliver', [
        'version' => (int) DB::table('orders')->where('id', $order3)->value('version'),
        'items' => [$line3->id => '1'],
    ]), $order3);
} catch (\Illuminate\Validation\ValidationException $e) {
    $blocked = str_contains(json_encode($e->errors(), JSON_UNESCAPED_UNICODE), '库存');
}
checkFix($blocked, '严格模式下未建账商品交付应被拦截');
checkFix(DB::table('orders')->where('id', $order3)->value('status') === 'submitted', '被拦截的订单不应变为已交付');
SystemSettings::save(['require_stock_for_delivery' => false]);
echo "  [3] 未建账交付：默认留痕放行 + 严格模式拦截 ✓\n";

// ---------------------------------------------------------------- 4. 履约发货状态机
$p4 = $mkProduct('发货测试品', 5000, 1300);
$stockIn($p4, '10', '50.00');
$orders->adminSubmit($makeReq($admin, '/admin/orders', [
    'unit_id' => $unitA, 'delivery_date' => $today, 'token' => (string) Str::uuid(),
    'items' => [$p4 => '1'],
]));
$order4 = (int) DB::table('orders')->latest('id')->value('id');
$line4 = DB::table('order_lines')->where('order_id', $order4)->first();
$version4 = (int) DB::table('orders')->where('id', $order4)->value('version');
$fulfillment->dispatch($makeReq($admin, '/orders/'.$order4.'/dispatch', ['version' => $version4]), $order4);
$dispatched = DB::table('orders')->where('id', $order4)->first();
checkFix($dispatched->dispatched_at !== null, '未发货订单首次发货应写入发货时间');

$fulfillment->deliver($makeReq($admin, '/orders/'.$order4.'/deliver', [
    'version' => (int) DB::table('orders')->where('id', $order4)->value('version'),
    'items' => [$line4->id => '1'],
]), $order4);
$delivered = DB::table('orders')->where('id', $order4)->first();
checkFix($delivered->status === 'delivered', '订单应已完成交付');

$dispatchTime = $delivered->dispatched_at;
$fulfillment->dispatch($makeReq($admin, '/orders/'.$order4.'/dispatch', [
    'version' => (int) DB::table('orders')->where('id', $order4)->value('version'),
    'carrier' => '顺丰', 'tracking_number' => 'SF123456',
]), $order4);
$afterDispatch = DB::table('orders')->where('id', $order4)->first();
checkFix($afterDispatch->dispatched_at === $dispatchTime, '已交付订单不应被改写发货时间');
checkFix($afterDispatch->carrier === '顺丰' && $afterDispatch->tracking_number === 'SF123456', '已交付订单应仍可更正物流信息');
echo "  [4] 发货状态机：已交付订单保留原发货时间，仅可更正物流 ✓\n";

// ---------------------------------------------------------------- 5. 账龄待定价去重
$unitC = DB::table('units')->insertGetId(['name' => '丙单位', 'contact' => '丙', 'phone' => '3', 'address' => 'c', 'discount_bp' => 10000, 'created_at' => now(), 'updated_at' => now()]);
$p5 = $mkProduct('待定价甲', 5000, 1300);
$p6 = $mkProduct('待定价乙', 5000, 1300);
$stockIn($p5, '10', '50.00');
$stockIn($p6, '10', '50.00');
$orders->adminSubmit($makeReq($admin, '/admin/orders', [
    'unit_id' => $unitC, 'delivery_date' => $today, 'token' => (string) Str::uuid(),
    'items' => [$p5 => '1', $p6 => '1'],
]));
$order5 = (int) DB::table('orders')->latest('id')->value('id');
$lines5 = DB::table('order_lines')->where('order_id', $order5)->get();
$items5 = [];
foreach ($lines5 as $l5) {
    $items5[$l5->id] = '1';
}
$fulfillment->deliver($makeReq($admin, '/orders/'.$order5.'/deliver', [
    'version' => (int) DB::table('orders')->where('id', $order5)->value('version'),
    'items' => $items5,
]), $order5);
DB::table('order_lines')->where('order_id', $order5)->update(['price_cents' => null]);

$aging = PayablesLedger::aging($today);
$rowA = null;
foreach ($aging['receivables']['rows'] as $r) {
    if ($r['key'] === 'unit-'.$unitC) {
        $rowA = $r;
    }
}
checkFix($rowA !== null, '丙单位应出现在应收账龄表中');
checkFix((int) $rowA['pending_orders'] === 2, '同订单两行待定价应计 2，实际 '.((int) $rowA['pending_orders'] ?? 'null'));
echo "  [5] 账龄待定价：同订单 2 行待定价计 2 ✓\n";

echo "Regression OK\n";
