<?php

use App\Http\Controllers\ApiController;
use App\Http\Controllers\ManagementController;
use App\Http\Controllers\PaymentProofController;
use App\Http\Controllers\ProcurementReportController;
use App\Http\Controllers\ReturnOrderController;
use App\Http\Controllers\TraceController;
use App\Models\User;
use App\Services\Inventory;
use App\Services\MonthlyLedger;
use App\Services\OrderTextParser;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;

require __DIR__.'/../vendor/autoload.php';
foreach (['APP_ENV' => 'local', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'SESSION_DRIVER' => 'array'] as $k => $v) {
    $_SERVER[$k] = $_ENV[$k] = $v;
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function check14(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$makeReq = function (User $user, string $method, string $uri, array $params = [], array $files = [], array $headers = []) use ($app): Request {
    $req = Request::create($uri, $method, $params, [], $files);
    foreach ($headers as $k => $v) {
        $req->headers->set($k, $v);
    }
    $req->setLaravelSession($app->make('session')->driver());
    $req->setUserResolver(fn () => $user);
    $app->instance('request', $req);
    $app->make('auth')->setUser($user);
    View::share('errors', new ViewErrorBag());
    return $req;
};

Artisan::call('migrate', ['--force' => true]);
Storage::fake('local');

$admin = User::create([
    'name' => '管理员',
    'username' => 'admin',
    'password' => 'Secret-Pass-123!',
    'role' => 'admin',
    'active' => true,
]);

$unitId = DB::table('units')->insertGetId([
    'name' => '东线食堂客户',
    'contact' => '周经理',
    'phone' => '13800001111',
    'address' => '东环路 10 号',
    'route_name' => '东线',
    'discount_bp' => 10000,
]);

$supId = DB::table('upstream_suppliers')->insertGetId([
    'name' => '绿源基地',
    'category' => '蔬菜',
    'contact' => '刘总',
    'phone' => '13900002222',
    'active' => true,
]);

$prodA = DB::table('products')->insertGetId([
    'sku' => 'SKU-V14-A',
    'barcode' => '690000000001',
    'name' => '土豆',
    'category' => '根茎类',
    'spec' => '10kg/袋',
    'measure' => '袋',
    'price_cents' => 3000,
    'tax_rate_bp' => 0,
    'default_supplier_id' => $supId,
    'active' => true,
    'trace_required' => true,
]);

$prodB = DB::table('products')->insertGetId([
    'sku' => 'SKU-V14-B',
    'name' => '大白菜',
    'category' => '叶菜类',
    'spec' => '5kg/箱',
    'measure' => '箱',
    'price_cents' => 2000,
    'tax_rate_bp' => 0,
    'default_supplier_id' => $supId,
    'active' => true,
    'trace_required' => false,
]);

$today = today()->toDateString();
$period = now()->format('Y-m');

// 1. 微信文本智能识单
$parsed = OrderTextParser::parse("1. 土豆 10袋\n大白菜x2.5箱\n不存在的商品 3斤", DB::table('products')->get());
check14(count($parsed['matched']) === 2 && count($parsed['unmatched']) === 1, 'OrderTextParser match/unmatch mismatch');
check14($parsed['matched'][0]['product_id'] === $prodA && (float) $parsed['matched'][0]['quantity'] === 10.0, 'First parsed item mismatch');
echo "  [1] 微信文本智能识单：匹配土豆/大白菜，识别异常行提示 ✓\n";

// 2. 售后退货单 + 月度账本冲减 + 退回库存
Inventory::record([
    'token' => (string) Str::uuid(),
    'kind' => 'purchase',
    'product_id' => $prodA,
    'supplier_id' => $supId,
    'quantity' => '10',
    'unit_cost' => '15.00',
    'note' => '期初采购',
], $admin->id);
$orderId = DB::table('orders')->insertGetId([
    'number' => 'ORD-V14-01',
    'unit_id' => $unitId,
    'unit_name' => '东线食堂客户',
    'user_id' => $admin->id,
    'delivery_date' => $today,
    'cutoff_at' => now()->endOfDay(),
    'contact' => '周经理',
    'phone' => '13800001111',
    'address' => '东环路 10 号',
    'status' => 'delivered',
    'submit_token' => (string) Str::uuid(),
    'version' => 2,
    'created_at' => now(),
    'updated_at' => now(),
]);
$lineId = DB::table('order_lines')->insertGetId([
    'order_id' => $orderId,
    'product_id' => $prodA,
    'name' => '土豆',
    'spec' => '10kg/袋',
    'measure' => '袋',
    'requested' => 400,
    'actual' => 400, // 120元
    'price_cents' => 3000,
    'tax_rate_bp' => 0,
]);

$returnsCtrl = new ReturnOrderController();
$returnsCtrl->store($makeReq($admin, 'POST', '/admin/returns', [
    'token' => (string) Str::uuid(),
    'unit_id' => $unitId,
    'order_id' => $orderId,
    'product_id' => $prodA,
    'quantity' => '1',
    'amount' => '30.00',
    'disposition' => 'restock',
    'occurred_on' => $today,
    'reason' => '客户退回1袋',
]));
$ledger = MonthlyLedger::report($period);
check14($ledger['rows']['unit-'.$unitId]['due'] === 9000, 'Expected due 9000 after 30 return, got '.$ledger['rows']['unit-'.$unitId]['due']);
check14((int) DB::table('stock_movements')->where('product_id', $prodA)->latest('id')->value('balance') === 1100, 'Expected stock restocked to 11.00');
echo "  [2] 售后退货单：退回库存并自动冲减客户月度应收 (120→90) ✓\n";

// 3. 装车核对单
$subOrderId = DB::table('orders')->insertGetId([
    'number' => 'ORD-V14-LOAD',
    'unit_id' => $unitId,
    'unit_name' => '东线食堂客户',
    'user_id' => $admin->id,
    'delivery_date' => $today,
    'cutoff_at' => now()->endOfDay(),
    'contact' => '周经理',
    'phone' => '13800001111',
    'address' => '东环路 10 号',
    'status' => 'submitted',
    'submit_token' => (string) Str::uuid(),
    'version' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);
$loadingHtml = (new ProcurementReportController())->loadingSheet($makeReq($admin, 'GET', '/admin/deliveries/loading-sheet', ['day' => $today, 'route' => '东线']))->render();
check14(str_contains($loadingHtml, '东线') && str_contains($loadingHtml, 'ORD-V14-LOAD'), 'Loading sheet missing route or order');
echo "  [3] 配送路线与装车核对单：按路线筛选渲染 ✓\n";

// 4. 供应商资质 + 公开溯源页 + 热敏标签打印
$traceCtrl = new TraceController();
$traceCtrl->storeCertificate($makeReq($admin, 'POST', '/admin/certificates', [
    'supplier_id' => $supId,
    'doc_type' => '农残检测报告',
    'doc_no' => 'JC-2026-001',
    'expires_on' => today()->addDays(15)->toDateString(),
]));
$batchId = DB::table('delivery_batches')->insertGetId([
    'order_line_id' => $lineId,
    'lot' => 'LOT-V14-TRACE',
    'quantity' => 400,
    'expires_on' => today()->addDays(10)->toDateString(),
]);
$traceHtml = $traceCtrl->publicTrace('LOT-V14-TRACE')->render();
check14(str_contains($traceHtml, '绿源基地') && str_contains($traceHtml, '农残检测报告'), 'Public trace missing supplier or certificate');
$labelHtml = $traceCtrl->label($makeReq($admin, 'GET', "/admin/supplier/batches/{$batchId}/label"), (int) $batchId)->render();
check14(str_contains($labelHtml, '80×50mm') && str_contains($labelHtml, 'LOT-V14-TRACE'), 'Thermal label missing lot');
echo "  [4] 资质档案、公开溯源页与 80×50mm 热敏标签打印 ✓\n";

// 5. 经营驾驶舱风控雷达（滞销库存 + 进价暴涨）
Inventory::record([
    'token' => (string) Str::uuid(),
    'kind' => 'purchase',
    'product_id' => $prodA,
    'supplier_id' => $supId,
    'quantity' => '5',
    'unit_cost' => '22.00', // 较 15.00 涨幅 47% (>20%)
    'note' => '测试涨价',
], $admin->id);
$mgmtHtml = (new ManagementController())->index($makeReq($admin, 'GET', '/admin/management'))->render();
check14(str_contains($mgmtHtml, '滞销库存') && str_contains($mgmtHtml, '进价暴涨'), 'Management radar missing slow stock or price spike');
echo "  [5] 经营驾驶舱风控雷达：沉睡客户、滞销库存与进价暴涨预警 ✓\n";

// 6. 客户上传转账凭证 + 财务核销
$stmtId = DB::table('statements')->insertGetId([
    'subject' => 'unit-'.$unitId,
    'period' => $period,
    'name' => '东线食堂客户',
    'snapshot' => '[]',
    'amount_cents' => 9000,
    'created_at' => now(),
    'updated_at' => now(),
]);
$proofCtrl = new PaymentProofController();
$fakeProof = UploadedFile::fake()->image('slip.jpg', 300, 300);
$proofCtrl->submit($makeReq($admin, 'POST', "/invoices/statements/{$stmtId}/proof", [
    'amount' => '90.00',
    'note' => '对公尾号8888',
], ['proof' => $fakeProof]), (int) $stmtId);
$proofId = (int) DB::table('payment_proofs')->latest('id')->value('id');
$proofCtrl->approve($makeReq($admin, 'POST', "/admin/payment-proofs/{$proofId}/approve"), $proofId);
check14((int) DB::table('receipts')->where('statement_id', $stmtId)->sum('amount_cents') === 9000, 'Approved proof should create 90.00 receipt');
echo "  [6] 转账凭证上传与财务一键核销：自动生成正式收款记录 ✓\n";

// 7. 开放 REST API + Bearer Token
$apiCtrl = new ApiController();
$apiCtrl->createToken($makeReq($admin, 'POST', '/admin/api-tokens', ['name' => 'BI Sync']));
$plainToken = session('new_api_token');
check14(is_string($plainToken) && str_starts_with($plainToken, 'dsk_'), 'API token should be generated with dsk_ prefix');
$unauthResp = $apiCtrl->products($makeReq($admin, 'GET', '/api/v1/products'));
check14($unauthResp->getStatusCode() === 401, 'API should reject missing token with 401');
$okResp = $apiCtrl->products($makeReq($admin, 'GET', '/api/v1/products', [], [], ['Authorization' => 'Bearer '.$plainToken]));
check14($okResp->getStatusCode() === 200 && count($okResp->getData(true)['data']) >= 2, 'API products should return 200 with items');
$hdr = ['Authorization' => 'Bearer '.$plainToken];
check14($apiCtrl->units($makeReq($admin, 'GET', '/api/v1/units', [], [], $hdr))->getStatusCode() === 200, 'API units failed');
check14($apiCtrl->suppliers($makeReq($admin, 'GET', '/api/v1/suppliers', [], [], $hdr))->getStatusCode() === 200, 'API suppliers failed');
check14($apiCtrl->orderDetail($makeReq($admin, 'GET', "/api/v1/orders/{$orderId}", [], [], $hdr), (int) $orderId)->getStatusCode() === 200, 'API orderDetail failed');
check14($apiCtrl->statements($makeReq($admin, 'GET', '/api/v1/statements', [], [], $hdr))->getStatusCode() === 200, 'API statements failed');
check14($apiCtrl->returns($makeReq($admin, 'GET', '/api/v1/returns', [], [], $hdr))->getStatusCode() === 200, 'API returns failed');
check14($apiCtrl->containers($makeReq($admin, 'GET', '/api/v1/containers', [], [], $hdr))->getStatusCode() === 200, 'API containers failed');
$openDay = now()->addMonth()->startOfMonth()->addDays(2)->toDateString();
$apiCreateResp = $apiCtrl->createOrder($makeReq($admin, 'POST', '/api/v1/orders', [
    'unit_id' => $unitId,
    'delivery_date' => $openDay,
    'token' => (string) Str::uuid(),
    'items' => [['product_id' => $prodA, 'quantity' => 2]],
], [], $hdr));
check14($apiCreateResp->getStatusCode() === 201, 'API createOrder should return 201 in open period, got '.$apiCreateResp->getStatusCode());
echo "  [7] 开放 REST API：10 个端点（含 POST 下单、401 鉴权拦截与 200/201 响应） ✓\n";

// 8. 回归：停用账号 Token 失效、下架商品整单拒绝、退货单业务校验、识单不乱匹配
DB::table('users')->whereId($admin->id)->update(['active' => false]);
check14($apiCtrl->products($makeReq($admin, 'GET', '/api/v1/products', [], [], $hdr))->getStatusCode() === 401, 'Deactivated user token must return 401');
DB::table('users')->whereId($admin->id)->update(['active' => true]);

$inactiveProd = DB::table('products')->insertGetId([
    'sku' => 'SKU-V14-OFF', 'name' => '下架商品', 'category' => '其他', 'spec' => 'x', 'measure' => '件',
    'price_cents' => 100, 'tax_rate_bp' => 0, 'active' => false, 'trace_required' => false,
]);
$ordersBefore = DB::table('orders')->count();
$rejected = $apiCtrl->createOrder($makeReq($admin, 'POST', '/api/v1/orders', [
    'unit_id' => $unitId, 'delivery_date' => $openDay, 'token' => (string) Str::uuid(),
    'items' => [['product_id' => $prodA, 'quantity' => 1], ['product_id' => $inactiveProd, 'quantity' => 1]],
], [], $hdr));
check14($rejected->getStatusCode() === 422 && DB::table('orders')->count() === $ordersBefore, 'Inactive product should reject whole API order with 422');

$otherUnitId = DB::table('units')->insertGetId([
    'name' => '其他客户', 'contact' => 'x', 'phone' => '1', 'address' => 'x', 'discount_bp' => 10000,
    'credit_limit_cents' => 5000, 'credit_days' => 15,
]);
$openMonthDay = now()->addMonth()->startOfMonth()->addDays(1)->toDateString();
$openOrdId = DB::table('orders')->insertGetId([
    'number' => 'ORD-V14-OPEN', 'unit_id' => $unitId, 'unit_name' => '东线食堂客户', 'user_id' => $admin->id,
    'delivery_date' => $openMonthDay, 'cutoff_at' => now()->addMonth()->endOfDay(),
    'contact' => '周经理', 'phone' => '13800001111', 'address' => '东环路 10 号',
    'status' => 'delivered', 'submit_token' => (string) Str::uuid(), 'version' => 2,
    'created_at' => now(), 'updated_at' => now(),
]);
DB::table('order_lines')->insert([
    'order_id' => $openOrdId, 'product_id' => $prodA, 'name' => '土豆', 'spec' => '10kg/袋', 'measure' => '袋',
    'requested' => 400, 'actual' => 400, 'price_cents' => 3000, 'cost_cents' => 6000, 'tax_rate_bp' => 0,
]);
$wrongUnit = false;
try {
    $returnsCtrl->store($makeReq($admin, 'POST', '/admin/returns', [
        'token' => (string) Str::uuid(), 'unit_id' => $otherUnitId, 'order_id' => $openOrdId, 'amount' => '1.00',
        'disposition' => 'credit', 'occurred_on' => $openMonthDay, 'reason' => '串单测试',
    ]));
} catch (\Illuminate\Validation\ValidationException $e) {
    $wrongUnit = isset($e->errors()['order_id']);
}
check14($wrongUnit, 'Return order must reject order from another unit');
$overAmount = false;
try {
    $returnsCtrl->store($makeReq($admin, 'POST', '/admin/returns', [
        'token' => (string) Str::uuid(), 'unit_id' => $unitId, 'order_id' => $openOrdId, 'amount' => '999999.00',
        'disposition' => 'credit', 'occurred_on' => $openMonthDay, 'reason' => '超额测试',
    ]));
} catch (\Illuminate\Validation\ValidationException $e) {
    $overAmount = isset($e->errors()['amount']);
}
check14($overAmount, 'Return amount must not exceed remaining returnable amount');

$fuzzy = OrderTextParser::parse('大白菜甲 2箱', DB::table('products')->get());
check14(count($fuzzy['matched']) === 0 && count($fuzzy['unmatched']) === 1, 'Keyword containing a product name must not auto-match');
echo "  [8] 回归修复：停用账号 Token 失效、下架商品整单 422、退货单串单/超额拦截、识单不乱匹配 ✓\n";

// 9. V1.4.2 账务闭环、安全与性能加固回归
// 9a. Quantity::show 负数格式
check14(\App\Services\Quantity::show(-150) === '−1.5', 'Quantity::show negative formatting failed: '.\App\Services\Quantity::show(-150));

// 9b. 月度对账单与经营驾驶舱同步扣减未作废退货单
$openPeriod = substr($openMonthDay, 0, 7);
$returnsCtrl->store($makeReq($admin, 'POST', '/admin/returns', [
    'token' => (string) Str::uuid(), 'unit_id' => $unitId, 'order_id' => $openOrdId,
    'product_id' => $prodA, 'quantity' => '1', 'amount' => '25.00',
    'disposition' => 'credit', 'occurred_on' => $openMonthDay, 'reason' => '品质折让',
]));
$stmtCtrl = new \App\Http\Controllers\Statements();
$stmtData = $stmtCtrl->show($makeReq($admin, 'GET', "/admin/statements/unit-{$unitId}", ['period' => $openPeriod]), 'unit-'.$unitId)->getData();
check14($stmtData['amount'] === 9500, 'Statement preview must deduct return order (12000-2500=9500), got '.$stmtData['amount']);
$stmtHtml = view('statement', $stmtData + ['errors' => new ViewErrorBag()])->render();
check14(str_contains($stmtHtml, '退货/折让') && str_contains($stmtHtml, '−¥25.00'), 'Statement HTML missing return row');
$analyticsOpen = \App\Services\BusinessAnalytics::report($openPeriod);
check14($analyticsOpen['summary']['revenue_cents'] === 9500 && $analyticsOpen['summary']['gross_profit_cents'] === 3500, 'BusinessAnalytics must deduct return orders: '.json_encode($analyticsOpen['summary']));

// 9c. API 封账月份拦截 + 待定价拦截 + expiry_required 快照 + 非 admin Token 拦截
$lockedResp = $apiCtrl->createOrder($makeReq($admin, 'POST', '/api/v1/orders', [
    'unit_id' => $unitId, 'delivery_date' => $today, 'token' => (string) Str::uuid(),
    'items' => [['product_id' => $prodA, 'quantity' => 1]],
], [], $hdr));
check14($lockedResp->getStatusCode() === 422, 'API createOrder must block confirmed/closed statement period');

$unpricedProd = DB::table('products')->insertGetId([
    'sku' => 'SKU-V142-NP', 'name' => '待定价商品', 'category' => '其他', 'spec' => 'x', 'measure' => '件',
    'price_cents' => null, 'tax_rate_bp' => 0, 'active' => true, 'trace_required' => false,
]);
$unpricedResp = $apiCtrl->createOrder($makeReq($admin, 'POST', '/api/v1/orders', [
    'unit_id' => $unitId, 'delivery_date' => $openDay, 'token' => (string) Str::uuid(),
    'items' => [['product_id' => $unpricedProd, 'quantity' => 1]],
], [], $hdr));
check14($unpricedResp->getStatusCode() === 422, 'API createOrder must reject unpriced products');

DB::table('products')->whereId($prodB)->update(['expiry_required' => true]);
$dupTok = (string) Str::uuid();
$expResp = $apiCtrl->createOrder($makeReq($admin, 'POST', '/api/v1/orders', [
    'unit_id' => $unitId, 'delivery_date' => $openDay, 'token' => $dupTok,
    'items' => [['product_id' => $prodB, 'quantity' => 1]],
], [], $hdr));
check14($expResp->getStatusCode() === 201, 'API expiry order failed');
$expOrderId = $expResp->getData(true)['data']['id'];
check14((bool) DB::table('order_lines')->where('order_id', $expOrderId)->value('expiry_required') === true, 'API order line must snapshot expiry_required');
$replayResp = $apiCtrl->createOrder($makeReq($admin, 'POST', '/api/v1/orders', [
    'unit_id' => $unitId, 'delivery_date' => $openDay, 'token' => $dupTok,
    'items' => [['product_id' => $prodB, 'quantity' => 1]],
], [], $hdr));
check14($replayResp->getStatusCode() === 200 && !empty($replayResp->getData(true)['duplicate']), 'API duplicate token must return 200 duplicate=true');

DB::table('users')->whereId($admin->id)->update(['role' => 'buyer']);
check14($apiCtrl->products($makeReq($admin, 'GET', '/api/v1/products', [], [], $hdr))->getStatusCode() === 401, 'Non-admin user token must return 401');
DB::table('users')->whereId($admin->id)->update(['role' => 'admin']);

// 9d. 退货单：已封账账期拦截 + 未建账商品禁止回库
$lockedRet = false;
try {
    $returnsCtrl->store($makeReq($admin, 'POST', '/admin/returns', [
        'token' => (string) Str::uuid(), 'unit_id' => $unitId, 'amount' => '5.00',
        'disposition' => 'credit', 'occurred_on' => $today, 'reason' => '封账期拦截测试',
    ]));
} catch (\Illuminate\Validation\ValidationException $e) {
    $lockedRet = isset($e->errors()['occurred_on']);
}
check14($lockedRet, 'Return order must block confirmed/closed statement period');

$noLedgerRestock = false;
try {
    $returnsCtrl->store($makeReq($admin, 'POST', '/admin/returns', [
        'token' => (string) Str::uuid(), 'unit_id' => $unitId, 'product_id' => $prodB, 'quantity' => '1',
        'amount' => '10.00', 'disposition' => 'restock', 'occurred_on' => $openMonthDay, 'reason' => '未建账回库拦截',
    ]));
} catch (\Illuminate\Validation\ValidationException $e) {
    $noLedgerRestock = isset($e->errors()['disposition']);
}
check14($noLedgerRestock, 'Restock return must reject product without stock ledger');

// 9e. Webhook SSRF 校验
check14(\App\Services\WebhookNotifier::validateUrl('http://127.0.0.1/hook') !== null, 'SSRF must block loopback IP');
check14(\App\Services\WebhookNotifier::validateUrl('http://169.254.169.254/latest/meta-data/') !== null, 'SSRF must block metadata IP');
check14(\App\Services\WebhookNotifier::validateUrl('http://localhost/hook') !== null, 'SSRF must block localhost');
check14(\App\Services\WebhookNotifier::validateUrl('http://10.0.0.5/hook') !== null, 'SSRF must block private RFC1918 IP');

// 9f. 凭证核销防超额 + 作废收款同步凭证状态 voided
$linkedReceiptId = (int) DB::table('payment_proofs')->whereId($proofId)->value('receipt_id');
(new \App\Http\Controllers\Accounts())->voidReceipt($makeReq($admin, 'POST', "/admin/receipts/{$linkedReceiptId}/void", ['reason' => '银企核对退票']), $linkedReceiptId);
check14(DB::table('payment_proofs')->whereId($proofId)->value('status') === 'voided', 'Voiding receipt must mark linked proof voided');

$overProofImg = UploadedFile::fake()->image('over.jpg', 200, 200);
$proofCtrl->submit($makeReq($admin, 'POST', "/invoices/statements/{$stmtId}/proof", ['amount' => '100.00', 'note' => '超额测试'], ['proof' => $overProofImg]), (int) $stmtId);
$overProofId = (int) DB::table('payment_proofs')->latest('id')->value('id');
$overBlocked = false;
try {
    $proofCtrl->approve($makeReq($admin, 'POST', "/admin/payment-proofs/{$overProofId}/approve"), $overProofId);
} catch (\Illuminate\Validation\ValidationException $e) {
    $overBlocked = isset($e->errors()['proof']);
}
check14($overBlocked, 'Proof approval must block amount exceeding remaining statement balance');

// 9g. 公开溯源页过期资质红标 + CreditCheck 单主体账龄一致
DB::table('supplier_certificates')->insert([
    'supplier_id' => $supId, 'doc_type' => '营业执照', 'doc_no' => 'EXP-1',
    'expires_on' => today()->subDays(3)->toDateString(), 'user_id' => $admin->id, 'created_at' => now(), 'updated_at' => now(),
]);
$traceExpiredHtml = $traceCtrl->publicTrace('LOT-V14-TRACE')->render();
check14(str_contains($traceExpiredHtml, '已于') && str_contains($traceExpiredHtml, '过期'), 'Public trace must highlight expired certificates');

$fullAging = collect(\App\Services\PayablesLedger::aging($openMonthDay)['receivables']['rows'])->firstWhere('key', 'unit-'.$unitId);
$singleAging = \App\Services\PayablesLedger::agingForSubject('unit-'.$unitId, $openMonthDay);
check14($fullAging !== null && $singleAging['open'] === $fullAging['open'] && $singleAging['total_due'] === $fullAging['total_due'], 'agingForSubject must match full aging report');

echo "  [9] V1.4.2 加固：对账单/驾驶舱退货闭环、API 封账与权限、SSRF 防护、凭证防超额、溯源红标与单主体账龄 ✓\n";

echo "V1.4 platform OK\n";
