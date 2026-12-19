<?php

use App\Http\Controllers\FulfillmentController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProcurementReportController;
use App\Models\User;
use App\Services\CreditCheck;
use App\Services\SystemSettings;
use App\Services\WebhookNotifier;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

function check137(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$makeReq = function (User $user, string $method, string $uri, array $params = [], array $files = []) use ($app): Request {
    $req = Request::create($uri, $method, $params, [], $files);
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
    'name' => '风控测试餐厅',
    'contact' => '王店长',
    'phone' => '13800002222',
    'address' => '测试路 1 号',
    'discount_bp' => 10000,
    'credit_limit_cents' => 5000, // 50元信用额度
    'credit_days' => 15, // 15天授信
]);

$supId = DB::table('upstream_suppliers')->insertGetId([
    'name' => '默认供应商A',
    'category' => '综合',
    'contact' => '赵经理',
    'phone' => '13700003333',
    'active' => true,
]);

$prodId = DB::table('products')->insertGetId([
    'sku' => 'SKU-R-01',
    'name' => '青菜',
    'category' => '叶菜类',
    'spec' => '5kg/箱',
    'measure' => '箱',
    'price_cents' => 1000,
    'tax_rate_bp' => 0,
    'safety_stock' => 1000, // 10箱
    'default_supplier_id' => $supId,
    'active' => true,
    'trace_required' => false,
]);

$orderId = DB::table('orders')->insertGetId([
    'number' => 'ORD-POD-01',
    'unit_id' => $unitId,
    'unit_name' => '风控测试餐厅',
    'billing_entity_id' => null,
    'user_id' => $admin->id,
    'delivery_date' => now()->subMonths(2)->toDateString(),
    'cutoff_at' => now()->subMonths(2)->endOfDay(),
    'contact' => '王店长',
    'phone' => '13800002222',
    'address' => '测试路 1 号',
    'status' => 'delivered',
    'submit_token' => (string) Str::uuid(),
    'version' => 2,
    'created_at' => now()->subMonths(2),
    'updated_at' => now()->subMonths(2),
]);
DB::table('order_lines')->insert([
    'order_id' => $orderId,
    'product_id' => $prodId,
    'name' => '青菜',
    'spec' => '5kg/箱',
    'measure' => '箱',
    'requested' => 1000,
    'actual' => 1000, // 100元未结，超过50元额度 & 超过15天
    'price_cents' => 1000,
    'tax_rate_bp' => 0,
]);

// 1. 送货单拍照回传
$fulfill = new FulfillmentController();
$fakeImg = UploadedFile::fake()->image('pod.jpg', 400, 300);
$fulfill->uploadPod($makeReq($admin, 'POST', "/admin/orders/{$orderId}/pod", [], ['photo' => $fakeImg]), (int) $orderId);
$podPath = DB::table('orders')->whereId($orderId)->value('pod_photo');
check137(!empty($podPath) && Storage::disk('local')->exists($podPath), 'POD photo should be stored on local disk');
$podResp = $fulfill->showPod($makeReq($admin, 'GET', "/orders/{$orderId}/pod"), (int) $orderId);
check137($podResp->getStatusCode() === 200, 'POD show should return 200 for admin');
echo "  [1] 送货单拍照回传：上传存盘、受权限保护读取 ✓\n";

// 2. 补货缺口一键转采购入库（含幂等防重）
$reportCtrl = new ProcurementReportController();
$restockToken = (string) Str::uuid();
$params = [
    'token' => $restockToken,
    'day' => today()->toDateString(),
    'items' => [
        ['product_id' => $prodId, 'supplier_id' => $supId, 'quantity' => '10', 'unit_cost' => '6.50'],
    ],
];
$reportCtrl->restockInbound($makeReq($admin, 'POST', '/admin/summary/restock-inbound', $params));
$reportCtrl->restockInbound($makeReq($admin, 'POST', '/admin/summary/restock-inbound', $params));
$purchaseCount = DB::table('stock_movements')->where('product_id', $prodId)->where('kind', 'purchase')->count();
check137($purchaseCount === 1, 'Restock inbound should be idempotent, got '.$purchaseCount);
echo "  [2] 补货缺口一键转采购入库：生成入库流水且幂等防重 ✓\n";

// 3. Webhook 推送格式识别与发送
Http::fake(['*' => Http::response(['errcode' => 0], 200)]);
SystemSettings::save(['webhook_enabled' => true, 'webhook_url' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=demo']);
$wxPayload = WebhookNotifier::formatPayload('https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=demo', '测试预警');
check137(($wxPayload['msgtype'] ?? '') === 'text' && ($wxPayload['text']['content'] ?? '') === '测试预警', 'WeCom payload mismatch');
$fsPayload = WebhookNotifier::formatPayload('https://open.feishu.cn/open-apis/bot/v2/hook/demo', '测试预警');
check137(($fsPayload['msg_type'] ?? '') === 'text' && ($fsPayload['content']['text'] ?? '') === '测试预警', 'Feishu payload mismatch');
$sendRes = WebhookNotifier::send('测试预警');
check137($sendRes['ok'] === true, 'Webhook send should succeed with fake HTTP');
echo "  [3] Webhook 消息推送：企微/飞书格式识别与连通性发送 ✓\n";

// 4. 客户信用额度与超期提醒
$credit = CreditCheck::forUnit((int) $unitId);
check137($credit !== null && $credit['warning'] === true && $credit['over_limit'] === true && $credit['over_days'] === true, 'CreditCheck should flag over_limit and over_days');
$orderCtrl = new OrderController();
$adminOrderHtml = $orderCtrl->adminCreate($makeReq($admin, 'GET', '/admin/orders/new', ['unit_id' => $unitId]))->render();
check137(str_contains($adminOrderHtml, '信用风控提醒') && str_contains($adminOrderHtml, '已超信用额度'), 'Admin order view should render credit warning banner');
echo "  [4] 客户信用额度与超期提醒：超额/超期核算与代客下单红字预警 ✓\n";

echo "V1.3.7 features OK\n";
