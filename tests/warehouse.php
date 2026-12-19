<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\FulfillmentController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProcurementReportController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\Supplier;
use App\Http\Controllers\UpdateController;
use App\Models\User;
use App\Services\Inventory;
use App\Services\PayablesLedger;
use App\Services\Schedule;
use App\Services\SystemSettings;
use App\Services\Updates\Updater;
use App\Services\Workbook;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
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

function checkWh(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$tmp = sys_get_temp_dir().'/erp-wh-'.bin2hex(random_bytes(6));
mkdir($tmp, 0700);
try {
    $app->useStoragePath($tmp);
    foreach (['app/private', 'framework/views', 'framework/sessions', 'framework/cache/data', 'updates'] as $dir) {
        mkdir($tmp.'/'.$dir, 0700, true);
    }

    checkWh(DB::connection()->getDatabaseName() === ':memory:' && DB::getDriverName() === 'sqlite', 'Requires in-memory SQLite');
    checkWh(Artisan::call('migrate', ['--force' => true]) === 0, 'Migration failed');
    checkWh(Artisan::call('procurement:demo', ['--preset' => 'general']) === 0, 'Demo seed failed');

    View::share('errors', new ViewErrorBag());
    View::share('workspace', [
        'brand' => ['name' => '测试供应链集团', 'logo' => null],
        'cutoffEnabled' => false,
        'cutoff' => '18:00',
        'fulfillmentMethods' => SystemSettings::FULFILLMENT_METHODS,
    ]);

    $admin = User::where('username', 'demo-admin')->firstOrFail();
    $buyerA = User::where('username', 'demo-a')->firstOrFail();
    $buyerB = User::where('username', 'demo-b')->firstOrFail();
    auth()->setUser($admin);

    $makeReq = function (User $user, string $method, string $uri, array $data = [], array $files = []): Request {
        $req = Request::create($uri, $method, $data, [], $files);
        $req->setUserResolver(fn () => $user);
        $req->setLaravelSession(app('session.store'));
        return $req;
    };

    // =========================================================
    // 1. V1.3.4 对齐验证：运行版本与在线提醒版本分离 + 企业品牌同步 + 更新中心双能力渲染
    // =========================================================
    checkWh(preg_match('/^\d+\.\d+\.\d+/', (string) config('updates.version')) === 1, 'Expected valid semver config version, got '.config('updates.version'));

    $updateCtrl = new UpdateController();
    $updateCtrl->publishNotice($makeReq($admin, 'POST', '/admin/updates/notice', [
        'version' => 'v9.9.9-hotfix',
        'notes' => '前端缓存刷新公告测试',
    ]));
    $buildInfo = UpdateController::currentBuildInfo();
    checkWh(
        $buildInfo['version'] === (string) config('updates.version')
        && $buildInfo['notice_version'] === '9.9.9-hotfix'
        && $buildInfo['notes'] === '前端缓存刷新公告测试',
        'currentBuildInfo must keep running version separate from notice_version: '.json_encode($buildInfo)
    );
    $updatesHtml = $updateCtrl->index($makeReq($admin, 'GET', '/admin/updates'))->render();
    checkWh(
        str_contains($updatesHtml, '原子在线升级与环境检查')
        && str_contains($updatesHtml, '推送新版本刷新提醒')
        && str_contains($updatesHtml, '已向在线端推送更新提醒'),
        'Updates view missing atomic upgrade checks or client notice drawer'
    );

    $setupCtrl = new SetupController();
    $setupCtrl->saveBranding($makeReq($admin, 'POST', '/admin/branding', [
        'company_name' => '华东智联云仓供应链',
        'welcome_title' => '您好，云仓总控',
        'welcome_subtitle' => '智能备货与总拣履约中心',
        'login_tip' => '企业专属订货门户',
        'login_points' => "智能补货缺口\n仓库总拣分播\n批量盘点对账",
    ]));
    checkWh(SystemSettings::get('company_name') === '华东智联云仓供应链', 'Custom company_name not persisted');
    $errorHtml = view('errors.404')->render();
    checkWh(str_contains($errorHtml, '华东智联云仓供应链'), 'Error layout did not sync custom company_name');
    echo "  [1] V1.3.4 对齐：运行版本号独立校验、在线升级环境自检与自定义企业品牌同步 ✓\n";

    // =========================================================
    // 2. 安全库存 + 默认供应商（保存 + CSV/Excel 导入导出）+ 补货缺口与三表导出 + 仓库总拣配货单
    // =========================================================
    $cats = SystemSettings::get('categories');
    $cat0 = $cats[0] ?? '主营商品';

    $supplierAId = (int) DB::table('upstream_suppliers')->insertGetId([
        'name' => '华东工业包装总厂',
        'category' => $cat0,
        'contact' => '林厂长',
        'phone' => '13900139000',
        'active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $supplierA = DB::table('upstream_suppliers')->find($supplierAId);
    checkWh($supplierA !== null, 'Expected active upstream supplier');

    $setupCtrl->product($makeReq($admin, 'POST', '/admin/products', [
        'sku' => 'WH-SAFE-01',
        'barcode' => '6930000000011',
        'name' => '高强瓦楞周转箱',
        'category' => $cat0,
        'spec' => '600×400×300mm',
        'measure' => '只',
        'price' => '25.00',
        'tax_rate' => '13',
        'safety_stock' => '50',
        'default_supplier_id' => (string) $supplierA->id,
        'active' => '1',
        'trace_required' => '1',
        'expiry_required' => '1',
    ]));
    $box = DB::table('products')->where('sku', 'WH-SAFE-01')->sole();
    checkWh((int) $box->safety_stock === 5000 && (int) $box->default_supplier_id === (int) $supplierA->id, 'Safety stock / default supplier save failed');

    // CSV 导入更新安全库存与默认供应商（从 50 改为 60）
    $csvFile = $tmp.'/import-safe.csv';
    $csvRows = [
        ['商品ID', '商品编码(SKU)', '条形码', '商品名称', '分类', '规格', '计量单位', '单价（元）', '税率(%)', '安全库存', '默认供应商', '可订状态', '批次追溯', '效期管理'],
        ['', 'WH-SAFE-01', '6930000000011', '高强瓦楞周转箱', $cat0, '600×400×300mm', '只', '25.00', '13', '60', $supplierA->name, '可订', '实送时必填', '必填效期'],
    ];
    $fp = fopen($csvFile, 'w');
    foreach ($csvRows as $r) {
        fputcsv($fp, $r);
    }
    fclose($fp);
    $upload = new UploadedFile($csvFile, 'import-safe.csv', 'text/csv', null, true);
    $setupCtrl->importProducts($makeReq($admin, 'POST', '/admin/products/import', [], ['file' => $upload]));
    $box = DB::table('products')->where('sku', 'WH-SAFE-01')->sole();
    checkWh((int) $box->safety_stock === 6000 && (int) $box->default_supplier_id === (int) $supplierA->id, 'CSV import did not update safety_stock to 60.00');

    // 期初建账：当前库存 40 只，单价 15.00 元（低于安全库存 60 只 -> 触发低库存预警）
    $invCtrl = new InventoryController();
    $invCtrl->store($makeReq($admin, 'POST', '/admin/inventory', [
        'token' => (string) Str::uuid(),
        'kind' => 'opening',
        'product_id' => (string) $box->id,
        'quantity' => '40',
        'unit_cost' => '15.00',
        'note' => '期初建账',
    ]));

    // 两家客户在同一交付日分别下单 25 只与 15 只（合计待发需求 40 只）
    // 净补货缺口 = 待发需求(40) + 安全库存(60) - 当前结存(40) = 60 只
    $deliveryDay = Schedule::firstDay();
    $orderCtrl = new OrderController();
    $orderCtrl->submit($makeReq($buyerA, 'POST', '/orders', [
        'delivery_date' => $deliveryDay,
        'token' => (string) Str::uuid(),
        'items' => [$box->id => '25'],
        'note' => 'A仓备货',
    ]));
    $orderCtrl->submit($makeReq($buyerB, 'POST', '/orders', [
        'delivery_date' => $deliveryDay,
        'token' => (string) Str::uuid(),
        'items' => [$box->id => '15'],
        'note' => 'B仓备货',
    ]));

    $reportCtrl = new ProcurementReportController();
    $summaryView = $reportCtrl->summary($makeReq($admin, 'GET', '/admin/summary', ['day' => $deliveryDay]));
    $summaryData = $summaryView->getData();
    $boxSummary = collect($summaryData['summary'])->firstWhere('product_id', $box->id);
    checkWh($boxSummary !== null && (int) $boxSummary->total === 4000 && (int) $boxSummary->gap === 6000, 'Expected replenishment gap 6000 (60.00), got '.json_encode($boxSummary));

    // 导出 3 表联动 Excel 并校验表名与数据
    $exportResp = $reportCtrl->export($makeReq($admin, 'GET', '/admin/export', ['day' => $deliveryDay]));
    $xlsxPath = $exportResp->getFile()->getPathname();
    $zip = new ZipArchive();
    checkWh($zip->open($xlsxPath) === true, 'Failed to open summary export xlsx');
    $wbXml = (string) $zip->getFromName('xl/workbook.xml');
    $sheet2Xml = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
    $zip->close();
    checkWh(
        str_contains($wbXml, '采购分拣总表')
        && str_contains($wbXml, '采购补货缺口单')
        && str_contains($wbXml, '客户订单明细')
        && str_contains($sheet2Xml, '高强瓦楞周转箱'),
        'Summary Excel missing 3-sheet structure or replenishment item'
    );

    // 仓库汇总分拣配货单打印视图渲染校验
    $picklistHtml = $reportCtrl->picklist($makeReq($admin, 'GET', '/admin/summary/picklist', ['day' => $deliveryDay]))->render();
    checkWh(
        str_contains($picklistHtml, '华东智联云仓供应链 · 仓库汇总分拣配货单')
        && str_contains($picklistHtml, '高强瓦楞周转箱')
        && str_contains($picklistHtml, $buyerA->unit_name ?? '')
        && str_contains($picklistHtml, '40'),
        'Picklist print view did not render brand, product total, or customer allocations'
    );
    echo "  [2] 智能备货与总拣单：安全库存导入导出、补货缺口核算(40+60-40=60)、三表 Excel 与总拣配货单 ✓\n";

    // =========================================================
    // 3. 批量指派配送员 + 批量一键发车（含自动跳过已发车订单）
    // =========================================================
    $staffCtrl = new StaffController();
    $staffCtrl->save($makeReq($admin, 'POST', '/admin/staff', [
        'role' => 'driver',
        'name' => '赵铁柱（车队）',
        'username' => 'driver-zhao',
        'account_password' => 'DriverPass123!',
        'active' => '1',
    ]));
    $driver = User::where('username', 'driver-zhao')->firstOrFail();

    $dayOrders = DB::table('orders')
        ->where('delivery_date', $deliveryDay)
        ->where('status', 'submitted')
        ->orderBy('id')
        ->pluck('id')
        ->all();
    checkWh(count($dayOrders) >= 2, 'Expected at least 2 submitted orders for batch test');
    $batchIds = array_slice($dayOrders, -2);

    $staffCtrl->batchAssign($makeReq($admin, 'POST', '/admin/deliveries/batch-driver', [
        'ids' => $batchIds,
        'driver_id' => (string) $driver->id,
    ]));
    $assignedCount = DB::table('orders')->whereIn('id', $batchIds)->where('assigned_driver_id', $driver->id)->count();
    checkWh($assignedCount === 2, 'Batch driver assignment failed');

    $fulfillCtrl = new FulfillmentController();
    $fulfillCtrl->batchDispatch($makeReq($admin, 'POST', '/admin/deliveries/batch-dispatch', [
        'ids' => $batchIds,
    ]));
    $dispatchedOrders = DB::table('orders')->whereIn('id', $batchIds)->whereNotNull('dispatched_at')->get();
    checkWh($dispatchedOrders->count() === 2, 'Batch dispatch failed to set dispatched_at');

    // 重复批量发车应自动跳过且不篡改首次发车时间
    $firstDispatchTime = $dispatchedOrders->first()->dispatched_at;
    $fulfillCtrl->batchDispatch($makeReq($admin, 'POST', '/admin/deliveries/batch-dispatch', [
        'ids' => $batchIds,
    ]));
    checkWh(
        DB::table('orders')->whereId($batchIds[0])->value('dispatched_at') === $firstDispatchTime,
        'Repeated batchDispatch overwrote existing dispatched_at'
    );
    echo "  [3] 批量履约调度：多单批量指派配送员与批量发车（自动跳过已发车单据） ✓\n";

    // =========================================================
    // 4. 可视化批量盘点（盘盈 + 盘亏 + 无差异跳过 + 幂等防重）
    // =========================================================
    $setupCtrl->product($makeReq($admin, 'POST', '/admin/products', [
        'sku' => 'WH-SAFE-02',
        'name' => '工业缠绕膜',
        'category' => $cat0,
        'spec' => '50cm×300m',
        'measure' => '卷',
        'price' => '38.00',
        'tax_rate' => '13',
        'safety_stock' => '10',
        'active' => '1',
        'trace_required' => '0',
        'expiry_required' => '0',
    ]));
    $film = DB::table('products')->where('sku', 'WH-SAFE-02')->sole();
    $invCtrl->store($makeReq($admin, 'POST', '/admin/inventory', [
        'token' => (string) Str::uuid(),
        'kind' => 'opening',
        'product_id' => (string) $film->id,
        'quantity' => '20',
        'unit_cost' => '20.00',
        'note' => '缠绕膜期初',
    ]));

    // 当前账面：$box = 40 只（均价 15.00 元），$film = 20 卷（均价 20.00 元）
    // 实盘录入：$box = 43 只（盘盈 +3 只，价值 +45.00 元），$film = 18 卷（盘亏 -2 卷，价值 -40.00 元）
    $stocktakeToken = (string) Str::uuid();
    $invCtrl->stocktake($makeReq($admin, 'POST', '/admin/inventory/stocktake', [
        'token' => $stocktakeToken,
        'note' => '月末全仓盘点',
        'counts' => [
            (string) $box->id => '43',
            (string) $film->id => '18',
        ],
    ]));
    // 相同 token 重放验证幂等性
    $invCtrl->stocktake($makeReq($admin, 'POST', '/admin/inventory/stocktake', [
        'token' => $stocktakeToken,
        'note' => '月末全仓盘点',
        'counts' => [
            (string) $box->id => '43',
            (string) $film->id => '18',
        ],
    ]));

    $boxLatest = DB::table('stock_movements')->where('product_id', $box->id)->latest('id')->first();
    $filmLatest = DB::table('stock_movements')->where('product_id', $film->id)->latest('id')->first();
    checkWh(
        $boxLatest->kind === 'gain'
        && (int) $boxLatest->quantity === 300
        && (int) $boxLatest->balance === 4300
        && (int) $boxLatest->value_cents === 4500,
        'Stocktake gain mismatch: '.json_encode($boxLatest)
    );
    checkWh(
        $filmLatest->kind === 'short'
        && (int) $filmLatest->quantity === -200
        && (int) $filmLatest->balance === 1800
        && (int) $filmLatest->value_cents === -4000,
        'Stocktake short mismatch: '.json_encode($filmLatest)
    );

    // 进销存低库存筛选校验（$box 当前 43 < 安全库存 60，仍属低库存；$film 18 >= 10 正常）
    $invView = $invCtrl->index($makeReq($admin, 'GET', '/admin/inventory', ['low_stock' => '1']));
    $invData = $invView->getData();
    checkWh($invData['lowStockCount'] >= 1 && $invData['onlyLowStock'] === true, 'Inventory low_stock context mismatch');
    echo "  [4] 可视化批量盘点：同批次盘盈(+3×15元)与盘亏(-2×20元)、移动均价核算及幂等防重 ✓\n";

    // =========================================================
    // 5. 单供应商月结对账单（期初欠款 + 本月入库/退货 + 有效/作废付款 + 期末应付 + Excel 导出）
    // =========================================================
    $supId = (int) DB::table('upstream_suppliers')->insertGetId([
        'name' => '苏州精工包装材料厂',
        'category' => $cat0,
        'contact' => '周经理',
        'phone' => '13800138888',
        'active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $prevMonth = Carbon::now()->subMonth()->startOfMonth();
    $currPeriod = Carbon::now()->format('Y-m');
    $prevPeriod = $prevMonth->format('Y-m');

    // 上月采购 1000.00 元，上月已付 400.00 元 => 本月期初欠款应为 600.00 元 (60000 cents)
    $invCtrl->store($makeReq($admin, 'POST', '/admin/inventory', [
        'token' => (string) Str::uuid(),
        'kind' => 'purchase',
        'product_id' => (string) $box->id,
        'supplier_id' => (string) $supId,
        'quantity' => '50',
        'unit_cost' => '20.00',
        'note' => '上月采购入库',
    ]));
    $prevMoveId = DB::table('stock_movements')->where('supplier_id', $supId)->latest('id')->value('id');
    DB::table('stock_movements')->whereId($prevMoveId)->update(['created_at' => $prevMonth->copy()->addDays(5)->toDateTimeString()]);

    $finCtrl = new FinanceController();
    $finCtrl->storePayment($makeReq($admin, 'POST', '/admin/supplier-payments', [
        'supplier_id' => (string) $supId,
        'period' => $prevPeriod,
        'paid_on' => $prevMonth->copy()->addDays(20)->toDateString(),
        'amount' => '400.00',
        'method' => PayablesLedger::PAYMENT_METHODS[0],
        'token' => (string) Str::uuid(),
        'note' => '上月部分结算',
    ]));

    // 本月采购 30 只 × 20.00 = 600.00 元，退货 5 只（当前均价冲减），并登记一笔有效付款 250.00 元 + 一笔作废付款 100.00 元
    $invCtrl->store($makeReq($admin, 'POST', '/admin/inventory', [
        'token' => (string) Str::uuid(),
        'kind' => 'purchase',
        'product_id' => (string) $box->id,
        'supplier_id' => (string) $supId,
        'quantity' => '30',
        'unit_cost' => '20.00',
        'note' => '本月补货入库',
    ]));
    $invCtrl->store($makeReq($admin, 'POST', '/admin/inventory', [
        'token' => (string) Str::uuid(),
        'kind' => 'return',
        'product_id' => (string) $box->id,
        'supplier_id' => (string) $supId,
        'quantity' => '5',
        'note' => '外箱破损退回',
    ]));
    $returnMove = DB::table('stock_movements')->where('supplier_id', $supId)->where('kind', 'return')->latest('id')->first();
    $returnedCents = -(int) $returnMove->value_cents;

    $finCtrl->storePayment($makeReq($admin, 'POST', '/admin/supplier-payments', [
        'supplier_id' => (string) $supId,
        'period' => $currPeriod,
        'paid_on' => today()->toDateString(),
        'amount' => '250.00',
        'method' => PayablesLedger::PAYMENT_METHODS[0],
        'token' => (string) Str::uuid(),
        'note' => '本月进度款',
    ]));
    $finCtrl->storePayment($makeReq($admin, 'POST', '/admin/supplier-payments', [
        'supplier_id' => (string) $supId,
        'period' => $currPeriod,
        'paid_on' => today()->toDateString(),
        'amount' => '100.00',
        'method' => PayablesLedger::PAYMENT_METHODS[0],
        'token' => (string) Str::uuid(),
        'note' => '误录待作废',
    ]));
    $voidPayId = DB::table('supplier_payments')->where('supplier_id', $supId)->where('amount_cents', 10000)->value('id');
    $finCtrl->voidPayment($makeReq($admin, 'POST', "/admin/supplier-payments/{$voidPayId}/void", ['reason' => '重复录入作废']), (int) $voidPayId);

    $stmt = PayablesLedger::supplierStatement($supId, $currPeriod);
    $expectedDue = 60000 - $returnedCents;
    $expectedClosing = 60000 + $expectedDue - 25000;
    checkWh(
        $stmt !== null
        && $stmt['opening_cents'] === 60000
        && $stmt['purchased_cents'] === 60000
        && $stmt['returned_cents'] === $returnedCents
        && $stmt['paid_cents'] === 25000
        && $stmt['closing_cents'] === $expectedClosing,
        'Supplier statement ledger mismatch: '.json_encode($stmt)
    );

    $stmtExport = $finCtrl->supplierExport($makeReq($admin, 'GET', "/admin/finance/suppliers/{$supId}/export", ['period' => $currPeriod]), $supId);
    $stmtRows = Workbook::read($stmtExport->getFile()->getPathname());
    checkWh(
        str_contains(json_encode($stmtRows, JSON_UNESCAPED_UNICODE), '苏州精工包装材料厂')
        && str_contains(json_encode($stmtRows, JSON_UNESCAPED_UNICODE), '期末未结余额'),
        'Supplier statement Excel export missing supplier summary rows'
    );
    echo "  [5] 单供应商月结对账单：期初结转(600元)、入库退货、作废付款剔除与三表对账单导出 ✓\n";

    // =========================================================
    // 6. 批次 30 天临期与已过期预警筛选 + 工作台待办联动
    // =========================================================
    $targetOrderId = $batchIds[0];
    $targetLine = DB::table('order_lines')->where('order_id', $targetOrderId)->where('product_id', $box->id)->first();
    $supCtrl = new Supplier();

    // 订单1（明日交付）：登记一条 10 天后到期（30天内临期）的交付批次
    $supCtrl->batch($makeReq($admin, 'POST', "/admin/orders/{$targetOrderId}/batches", [
        'line_id' => $targetLine->id,
        'lot' => 'LOT-SOON-10D',
        'quantity' => '25',
        'expires_on' => today()->addDays(10)->toDateString(),
    ]), (int) $targetOrderId);

    $targetOrder = DB::table('orders')->whereId($targetOrderId)->first();
    $fulfillCtrl->deliver($makeReq($admin, 'POST', "/admin/orders/{$targetOrderId}/deliver", [
        'version' => (string) $targetOrder->version,
        'items' => [$targetLine->id => '25'],
    ]), (int) $targetOrderId);

    // 订单2（模拟 20 天前交付的历史订单，其批次在 5 天前已过有效期）
    $histOrderId = $batchIds[1];
    DB::table('orders')->whereId($histOrderId)->update(['delivery_date' => today()->subDays(20)->toDateString()]);
    $histLine = DB::table('order_lines')->where('order_id', $histOrderId)->where('product_id', $box->id)->first();
    $supCtrl->batch($makeReq($admin, 'POST', "/admin/orders/{$histOrderId}/batches", [
        'line_id' => $histLine->id,
        'lot' => 'LOT-EXP-5D',
        'quantity' => '15',
        'expires_on' => today()->subDays(5)->toDateString(),
    ]), (int) $histOrderId);
    $histOrder = DB::table('orders')->whereId($histOrderId)->first();
    $fulfillCtrl->deliver($makeReq($admin, 'POST', "/admin/orders/{$histOrderId}/deliver", [
        'version' => (string) $histOrder->version,
        'items' => [$histLine->id => '15'],
    ]), (int) $histOrderId);
    $expiringView = $supCtrl->index($makeReq($admin, 'GET', '/admin/supplier', ['tab' => 'batches', 'expiry' => 'expiring']));
    $expiringData = $expiringView->getData();
    checkWh(
        $expiringData['expiringCount'] >= 1
        && $expiringData['expiredCount'] >= 1
        && collect($expiringData['batches']->items())->pluck('lot')->contains('LOT-SOON-10D')
        && !collect($expiringData['batches']->items())->pluck('lot')->contains('LOT-EXP-5D'),
        'Expiring batch filter mismatch'
    );

    $expiredView = $supCtrl->index($makeReq($admin, 'GET', '/admin/supplier', ['tab' => 'batches', 'expiry' => 'expired']));
    $expiredLots = collect($expiredView->getData()['batches']->items())->pluck('lot');
    checkWh($expiredLots->contains('LOT-EXP-5D') && !$expiredLots->contains('LOT-SOON-10D'), 'Expired batch filter mismatch');

    $dashCtrl = new DashboardController();
    $dashHtml = $dashCtrl->index($makeReq($admin, 'GET', '/admin/dashboard'))->render();
    checkWh(
        str_contains($dashHtml, '库存低于安全线')
        && str_contains($dashHtml, '批次临期/已过期'),
        'Dashboard tasks missing low-stock or batch expiry alert links'
    );
    echo "  [6] 批次效期与工作台预警：30天临期筛选、已过期筛选与工作台待办联动 ✓\n";

    // 7. V1.3.5.1 回归验证：零库存盘盈成本、无差异盘点日志、拣货单排除已送达、批量派单跳过已发车、供应商名含斜杠导出
    // 7a. 零库存盘盈应沿用历史入库成本而非销售价
    $zeroCostProdId = DB::table('products')->insertGetId([
        'sku' => 'SKU-ZERO-GAIN',
        'name' => '零库存测试菜',
        'category' => '叶菜类',
        'spec' => '500g/份',
        'measure' => '份',
        'price_cents' => 2500, // 销售价 25 元
        'tax_rate_bp' => 900,
        'active' => true,
        'trace_required' => false,
    ]);
    Inventory::record([
        'token' => (string) Str::uuid(),
        'kind' => 'purchase',
        'product_id' => $zeroCostProdId,
        'quantity' => '10',
        'unit_cost' => '8.50',
        'supplier_id' => $supplierAId,
        'note' => '测试入库',
    ], $admin->id);
    Inventory::record([
        'token' => (string) Str::uuid(),
        'kind' => 'loss',
        'product_id' => $zeroCostProdId,
        'quantity' => '10',
        'note' => '清空库存至0',
    ], $admin->id);
    $zeroGainToken = (string) Str::uuid();
    $zeroGainRes = Inventory::stocktake([$zeroCostProdId => 200], $zeroGainToken, '零库存盘盈测试', $admin->id);
    checkWh($zeroGainRes['gain'] === 1, 'Zero-stock stocktake gain count mismatch');
    $zeroGainMove = DB::table('stock_movements')->where('product_id', $zeroCostProdId)->latest('id')->first();
    checkWh((int) $zeroGainMove->unit_cost_cents === 850, 'Zero-stock gain should use historical inbound cost 850 instead of selling price 2500');

    // 7b. 无差异盘点不写 operation_logs
    $noDiffToken = (string) Str::uuid();
    $noDiffRes = Inventory::stocktake([$zeroCostProdId => 200], $noDiffToken, '无差异盘点测试', $admin->id);
    checkWh($noDiffRes['adjusted'] === 0, 'Zero-diff stocktake should adjust 0 items');
    checkWh(!DB::table('operation_logs')->where('target', '盘点单 '.$noDiffToken)->exists(), 'Zero-diff stocktake should not write operation_logs');

    // 7c. 拣货单排除已送达订单
    $picklistRes = $reportCtrl->picklist($makeReq($admin, 'GET', '/admin/procurement/picklist', ['day' => today()->toDateString()]));
    $picklistOrders = collect($picklistRes->getData()['orders']);
    checkWh(!$picklistOrders->pluck('status')->contains('delivered'), 'Picklist should exclude delivered orders');

    // 7d. 批量派单跳过已发车订单
    $sampleOrder = DB::table('orders')->first();
    $dispatchedOrderId = DB::table('orders')->insertGetId([
        'number' => 'ORD-DISPATCHED-TEST',
        'unit_id' => $sampleOrder->unit_id,
        'unit_name' => $sampleOrder->unit_name,
        'billing_entity_id' => $sampleOrder->billing_entity_id,
        'user_id' => $admin->id,
        'delivery_date' => today()->toDateString(),
        'cutoff_at' => $sampleOrder->cutoff_at,
        'contact' => $sampleOrder->contact,
        'phone' => $sampleOrder->phone,
        'address' => $sampleOrder->address,
        'status' => 'submitted',
        'submit_token' => (string) Str::uuid(),
        'dispatched_at' => now(),
        'version' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $beforeVer = (int) DB::table('orders')->whereId($dispatchedOrderId)->value('version');
    $staffCtrl->batchAssign($makeReq($admin, 'POST', '/admin/orders/batch-assign', [
        'ids' => [(int) $dispatchedOrderId],
        'driver_id' => '',
    ]));
    checkWh((int) DB::table('orders')->whereId($dispatchedOrderId)->value('version') === $beforeVer, 'batchAssign should skip already-dispatched orders');

    // 7e. 供应商名称含斜杠导出对账单不报错
    $slashSupId = DB::table('upstream_suppliers')->insertGetId([
        'name' => 'A/B测试\\供应商',
        'category' => '综合',
        'contact' => '张三',
        'phone' => '13800000000',
        'active' => true,
    ]);
    $slashExport = $finCtrl->supplierExport($makeReq($admin, 'GET', "/admin/finance/suppliers/{$slashSupId}/export"), (int) $slashSupId);
    checkWh($slashExport->getStatusCode() === 200, 'Supplier statement export with slash in name failed');
    echo "  [7] V1.3.5.1 修复回归：零库存盘盈成本、无差异日志、拣货单口径、派单拦截、文件名转义 ✓\n";

    echo "Warehouse V1.3.5 OK\n";
} finally {
    (new Illuminate\Filesystem\Filesystem())->deleteDirectory($tmp);
}
