<?php

use App\Http\Controllers\FinanceController;
use App\Http\Controllers\FulfillmentController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\ManagementController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\Supplier;
use App\Models\User;
use App\Services\BusinessAnalytics;
use App\Services\PayablesLedger;
use App\Services\Workbook;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../vendor/autoload.php';
foreach (['APP_ENV' => 'local', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'SESSION_DRIVER' => 'array'] as $k => $v) {
    $_SERVER[$k] = $_ENV[$k] = $v;
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function checkMgmt(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$tmp = sys_get_temp_dir().'/erp-mgmt-'.bin2hex(random_bytes(6));
mkdir($tmp, 0700);
try {
    $app->useStoragePath($tmp);
    mkdir($tmp.'/app', 0700, true);
    mkdir($tmp.'/framework/views', 0700, true);

    checkMgmt(DB::connection()->getDatabaseName() === ':memory:' && DB::getDriverName() === 'sqlite', 'Requires in-memory SQLite');
    checkMgmt(Artisan::call('migrate', ['--force' => true]) === 0, 'Migration failed');
    checkMgmt(Artisan::call('procurement:demo') === 0, 'Demo seed failed');

    $admin = User::where('username', 'demo-admin')->firstOrFail();
    $buyerA = User::where('username', 'demo-a')->firstOrFail();
    $buyerB = User::where('username', 'demo-b')->firstOrFail();
    $makeReq = function (User $user, string $method, string $uri, array $data = [], array $files = []): Request {
        $req = Request::create($uri, $method, $data, [], $files);
        $req->setUserResolver(fn () => $user);
        $req->setLaravelSession(app('session.store'));
        return $req;
    };

    $supId = DB::table('upstream_suppliers')->insertGetId([
        'name' => '丰收米业', 'category' => '大米', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    // 1. 测试 FIFO 账龄算法（纯账龄分桶与跨期冲抵）
    $buckets = PayablesLedger::bucketize(
        ['2026-09' => 10000, '2026-10' => 20000, '2026-11' => 30000, '2026-12' => 40000],
        ['2026-12' => 55000], // 40000 结清 12月，富余 15000 先冲抵 9月(10000) 再冲抵 10月(5000)
        Carbon::parse('2026-12-31')->startOfDay()
    );
    checkMgmt(
        $buckets['d90_plus'] === 0 && $buckets['d61_90'] === 15000 && $buckets['d31_60'] === 30000 && $buckets['d0_30'] === 0 && $buckets['open'] === 45000 && $buckets['oldest_period'] === '2026-10',
        'FIFO aging bucketize mismatch: '.json_encode($buckets)
    );

    // 2. 构造跨 4 个月的实送订单与回款，验证 AR 账龄
    $orderCtrl = new OrderController();
    $fulfillCtrl = new FulfillmentController();
    foreach ([
        ['2026-09-10 09:00:00', '2026-09-11', $buyerA, '10'], // unit-1: 10 * 4.50 = 45.00
        ['2026-10-10 09:00:00', '2026-10-11', $buyerA, '10'], // unit-1: 45.00
        ['2026-11-10 09:00:00', '2026-11-11', $buyerA, '10'], // unit-1: 45.00
        ['2026-12-10 09:00:00', '2026-12-11', $buyerA, '10'], // unit-1: 45.00
    ] as [$nowAt, $day, $buyer, $qty]) {
        Carbon::setTestNow($nowAt);
        $tok = (string) Str::uuid();
        $orderCtrl->submit($makeReq($buyer, 'POST', '/orders', ['token' => $tok, 'delivery_date' => $day, 'items' => [1 => $qty]]));
        $oid = DB::table('orders')->where('submit_token', $tok)->value('id');
        $lid = DB::table('order_lines')->where('order_id', $oid)->value('id');
        Carbon::setTestNow($day.' 08:30:00');
        $fulfillCtrl->deliver($makeReq($admin, 'POST', "/admin/orders/{$oid}/deliver", ['version' => 1, 'items' => [$lid => $qty]]), $oid);
    }
    DB::table('receipts')->insert([
        'unit_id' => $buyerA->unit_id, 'user_id' => $admin->id, 'period' => '2026-12',
        'amount_cents' => 6000, 'token' => (string) Str::uuid(), 'note' => '跨月回款', 'created_at' => now(),
    ]);
    $aging2026 = PayablesLedger::aging('2026-12-31');
    $unit1Ar = collect($aging2026['receivables']['rows'])->firstWhere('key', 'unit-'.$buyerA->unit_id);
    checkMgmt(
        $unit1Ar && $unit1Ar['open'] === 12000 && $unit1Ar['d90_plus'] === 3000 && $unit1Ar['d61_90'] === 4500 && $unit1Ar['d31_60'] === 4500 && $unit1Ar['d0_30'] === 0,
        'AR aging mismatch: '.json_encode($unit1Ar)
    );

    // 3. 采购入库、退货、供应商付款（幂等 + 作废）与 AP 账龄
    Carbon::setTestNow('2026-12-15 06:00:00');
    $invCtrl = new InventoryController();
    // 商品1 进价 5.00 元（高于基础售价 4.50 元，触发价格倒挂），入 20 斤 = 100.00 元，退 2 斤 = 10.00 元 => 应付 90.00 元
    $invCtrl->store($makeReq($admin, 'POST', '/admin/inventory', [
        'token' => (string) Str::uuid(), 'kind' => 'purchase', 'product_id' => 1,
        'quantity' => '20', 'unit_cost' => '5.00', 'supplier_id' => $supId, 'note' => '入库测试',
    ]));
    $invCtrl->store($makeReq($admin, 'POST', '/admin/inventory', [
        'token' => (string) Str::uuid(), 'kind' => 'return', 'product_id' => 1,
        'quantity' => '2', 'supplier_id' => $supId, 'note' => '退货测试',
    ]));
    // 商品2 入 10 斤 @ 4.00 元 = 40.00 元（累计应付 130.00 元）
    $invCtrl->store($makeReq($admin, 'POST', '/admin/inventory', [
        'token' => (string) Str::uuid(), 'kind' => 'purchase', 'product_id' => 2,
        'quantity' => '10', 'unit_cost' => '4.00', 'supplier_id' => $supId, 'note' => '商品2入库',
    ]));

    $finCtrl = new FinanceController();
    $payToken = (string) Str::uuid();
    $payReq = $makeReq($admin, 'POST', '/admin/supplier-payments', [
        'supplier_id' => $supId, 'period' => '2026-12', 'paid_on' => '2026-12-20',
        'amount' => '50.00', 'method' => '银行转账', 'token' => $payToken, 'note' => '首笔付款',
    ]);
    $finCtrl->storePayment($payReq);
    $finCtrl->storePayment($payReq); // 幂等重放
    checkMgmt(DB::table('supplier_payments')->count() === 1, 'Duplicate supplier payment recorded');
    $finCtrl->voidPayment($makeReq($admin, 'POST', '/admin/supplier-payments/1/void', ['reason' => '金额填错']), 1);
    $finCtrl->storePayment($makeReq($admin, 'POST', '/admin/supplier-payments', [
        'supplier_id' => $supId, 'period' => '2026-12', 'paid_on' => '2026-12-21',
        'amount' => '30.00', 'method' => '银行转账', 'token' => (string) Str::uuid(), 'note' => '更正后付款',
    ]));

    $apMonth = PayablesLedger::monthlyPayables('2026-12');
    checkMgmt(
        $apMonth['rows'][$supId]['purchased'] === 14000 && $apMonth['rows'][$supId]['returned'] === 1000 && $apMonth['rows'][$supId]['due'] === 13000 && $apMonth['rows'][$supId]['paid'] === 3000 && $apMonth['totals']['open'] === 10000,
        'Monthly AP mismatch: '.json_encode($apMonth)
    );

    // 4. 损耗、亏本订单行与经营费用 -> 校验驾驶舱净利与价格倒挂预警
    $invCtrl->store($makeReq($admin, 'POST', '/admin/inventory', [
        'token' => (string) Str::uuid(), 'kind' => 'loss', 'product_id' => 1,
        'quantity' => '1', 'note' => '运输损耗',
    ])); // 损耗 500 分

    // 给单位 B 下一笔包含 商品1(售价4.50<成本5.00，亏50分/斤) 和 商品2(售价6.80>成本4.00，赚280分/斤) 的订单
    Carbon::setTestNow('2026-12-22 09:00:00');
    $tokB = (string) Str::uuid();
    $orderCtrl->submit($makeReq($buyerB, 'POST', '/orders', [
        'token' => $tokB, 'delivery_date' => '2026-12-23', 'items' => [1 => '2', 2 => '5'],
    ]));
    $oidB = DB::table('orders')->where('submit_token', $tokB)->value('id');
    $linesB = DB::table('order_lines')->where('order_id', $oidB)->pluck('id', 'product_id');
    Carbon::setTestNow('2026-12-23 08:30:00');
    $fulfillCtrl->deliver($makeReq($admin, 'POST', "/admin/orders/{$oidB}/deliver", [
        'version' => 1, 'items' => [$linesB[1] => '2', $linesB[2] => '5'],
    ]), $oidB);
    // 商品1: 收入 900, 成本 1000 => 毛利 -100; 商品2: 收入 3400, 成本 2000 => 毛利 +1400; 合计毛利 +1300

    $expToken = (string) Str::uuid();
    $expReq = $makeReq($admin, 'POST', '/admin/expenses', [
        'category' => '车辆油费与运输', 'occurred_on' => '2026-12-23', 'amount' => '4.00',
        'payee' => '加油站', 'token' => $expToken, 'note' => '油费',
    ]);
    $finCtrl->storeExpense($expReq);
    $finCtrl->storeExpense($expReq); // 幂等
    $finCtrl->storeExpense($makeReq($admin, 'POST', '/admin/expenses', [
        'category' => '包装耗材', 'occurred_on' => '2026-12-24', 'amount' => '2.00',
        'payee' => '误录', 'token' => (string) Str::uuid(), 'note' => '待作废',
    ]));
    $finCtrl->voidExpense($makeReq($admin, 'POST', '/admin/expenses/2/void', ['reason' => '重复报销']), 2);

    $report = BusinessAnalytics::report('2026-12');
    checkMgmt(
        $report['summary']['revenue_cents'] === 4300
        && $report['summary']['cost_cents'] === 3000
        && $report['summary']['gross_profit_cents'] === 1300
        && $report['summary']['shrinkage_cents'] === 500
        && $report['summary']['expense_cents'] === 400
        && $report['summary']['net_profit_cents'] === 400,
        'BusinessAnalytics summary mismatch: '.json_encode($report['summary'])
    );
    checkMgmt(count($report['lossLines']) === 1 && $report['lossLines'][0]['loss_cents'] === 100, 'Loss line alert missing');
    checkMgmt(count($report['invertedPrices']) >= 1 && $report['invertedPrices'][0]['product_id'] === 1, 'Inverted price alert missing');

    // 5. 视图渲染与 Excel 导出验证
    $mgmtCtrl = new ManagementController();
    $mgmtData = $mgmtCtrl->index($makeReq($admin, 'GET', '/admin/management', ['period' => '2026-12']))->getData();
    $mgmtData['errors'] = new ViewErrorBag();
    $mgmtHtml = view('portal-pages.management', $mgmtData)->render();
    checkMgmt(str_contains($mgmtHtml, '¥4.00') && str_contains($mgmtHtml, '价格倒挂与亏本预警'), 'Management view render mismatch');

    $finData = $finCtrl->index($makeReq($admin, 'GET', '/admin/finance', ['tab' => 'aging', 'period' => '2026-12', 'as_of' => '2026-12-31']))->getData();
    $finData['errors'] = new ViewErrorBag();
    $finHtml = view('finance', $finData)->render();
    checkMgmt(str_contains($finHtml, '下游应收账款账龄') && str_contains($finHtml, '上游应付账款账龄'), 'Finance view render mismatch');

    $mgmtXlsx = $mgmtCtrl->export($makeReq($admin, 'GET', '/admin/management/export', ['period' => '2026-12']))->getFile()->getPathname();
    checkMgmt(count(Workbook::read($mgmtXlsx)) === 7, 'Management export row count mismatch');
    @unlink($mgmtXlsx);

    $finXlsx = $finCtrl->export($makeReq($admin, 'GET', '/admin/finance/export', ['period' => '2026-12', 'as_of' => '2026-12-31']))->getFile()->getPathname();
    checkMgmt(count(Workbook::read($finXlsx)) === 2, 'Finance export row count mismatch');
    @unlink($finXlsx);

    // 6. 单位合同价批量导出模板与导入验证
    $supCtrl = new Supplier();
    $tplPath = $supCtrl->exportPrices($makeReq($admin, 'GET', '/admin/supplier/prices/export', ['template' => '1', 'unit_id' => $buyerA->unit_id]))->getFile()->getPathname();
    $tplRows = Workbook::read($tplPath);
    checkMgmt(count($tplRows) === 26 && $tplRows[1][0] === '鑫旺社区超市', 'Contract price template mismatch');
    @unlink($tplPath);

    $csvPath = $tmp.'/contract-prices.csv';
    file_put_contents($csvPath, "\xEF\xBB\xBF单位名称,商品ID,生效日期,合同单价（元）\n鑫旺社区超市,1,2026-12-25,5.60\n鑫旺社区超市,2,2026-12-25,\n");
    $up = new UploadedFile($csvPath, 'contract-prices.csv', null, null, true);
    $supCtrl->importPrices($makeReq($admin, 'POST', '/admin/supplier/prices/import', ['reason' => '年末调价'], ['file' => $up]));
    $savedPrice = DB::table('contract_prices')->where(['unit_id' => $buyerA->unit_id, 'product_id' => 1, 'effective_on' => '2026-12-25'])->value('price_cents');
    checkMgmt((int) $savedPrice === 560, 'Contract price import failed');

    // 重复行应报错回滚
    file_put_contents($csvPath, "\xEF\xBB\xBF单位名称,商品ID,生效日期,合同单价（元）\n鑫旺社区超市,1,2026-12-26,5.80\n鑫旺社区超市,1,2026-12-26,5.90\n");
    $upDup = new UploadedFile($csvPath, 'dup.csv', null, null, true);
    try {
        $supCtrl->importPrices($makeReq($admin, 'POST', '/admin/supplier/prices/import', ['reason' => '重复测试'], ['file' => $upDup]));
        throw new RuntimeException('Duplicate contract price accepted');
    } catch (ValidationException $e) {
        checkMgmt(isset($e->errors()['file']), 'Unexpected duplicate validation key');
    }

    echo "Management OK\n";
} finally {
    File::deleteDirectory($tmp);
}
