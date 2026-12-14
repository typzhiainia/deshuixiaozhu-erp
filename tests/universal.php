<?php

use App\Http\Controllers\CatalogController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\FulfillmentController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\Statements;
use App\Http\Controllers\Supplier;
use App\Models\User;
use App\Services\Billing;
use App\Services\BusinessAnalytics;
use App\Services\SystemSettings;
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

function checkUniv(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$tmp = sys_get_temp_dir().'/erp-univ-'.bin2hex(random_bytes(6));
mkdir($tmp, 0700);
try {
    $app->useStoragePath($tmp);
    mkdir($tmp.'/app', 0700, true);
    mkdir($tmp.'/framework/views', 0700, true);

    checkUniv(DB::connection()->getDatabaseName() === ':memory:' && DB::getDriverName() === 'sqlite', 'Requires in-memory SQLite');
    checkUniv(Artisan::call('migrate', ['--force' => true]) === 0, 'Migration failed');

    // 1. 验证全新空库默认预设为通用商贸批发 (general)
    SystemSettings::flush();
    $defaults = SystemSettings::all();
    checkUniv(
        $defaults['industry_preset'] === 'general'
        && $defaults['cutoff_enabled'] === false
        && $defaults['show_buyer_prices'] === true
        && $defaults['default_tax_rate_bp'] === 1300,
        'Default general preset mismatch: '.json_encode($defaults)
    );

    // 2. 用五金建材预设 (hardware) 初始化演示库
    checkUniv(Artisan::call('procurement:demo', ['--preset' => 'hardware']) === 0, 'Hardware preset demo failed');
    $admin = User::where('username', 'demo-admin')->firstOrFail();
    $buyerA = User::where('username', 'demo-a')->firstOrFail();
    $makeReq = function (User $user, string $method, string $uri, array $data = [], array $files = []): Request {
        $req = Request::create($uri, $method, $data, [], $files);
        $req->setUserResolver(fn () => $user);
        $req->setLaravelSession(app('session.store'));
        return $req;
    };

    $hwSettings = SystemSettings::all();
    checkUniv(
        $hwSettings['industry_preset'] === 'hardware'
        && $hwSettings['default_fulfillment'] === 'express'
        && in_array('紧固件', $hwSettings['categories'], true),
        'Hardware preset settings mismatch'
    );

    // 3. 后台自定义配置 + 动态费用分类验证
    $setupCtrl = new SetupController();
    $setupCtrl->saveSettings($makeReq($admin, 'POST', '/admin/settings', [
        'catalog_title' => '全行业企业集采中心',
        'catalog_subtitle' => '编码条码 · 分级折扣 · 多元物流',
        'catalog_tags' => '正品直供，条码速查，专票月结',
        'categories' => "工业紧固件\n电子耗材\n防护用品",
        'expense_categories' => "专线物流运费，仓储房租水电，打包耗材，其他费用",
        'cutoff_enabled' => '0',
        'show_buyer_prices' => '1',
        'default_fulfillment' => 'express',
        'default_tax_rate' => '13',
    ]));
    checkUniv(SystemSettings::get('catalog_title') === '全行业企业集采中心', 'Custom catalog_title not saved');

    $finCtrl = new FinanceController();
    $finCtrl->storeExpense($makeReq($admin, 'POST', '/admin/expenses', [
        'category' => '专线物流运费',
        'occurred_on' => '2026-12-14',
        'amount' => '180.00',
        'payee' => '顺心捷达',
        'token' => (string) Str::uuid(),
        'note' => '五金件跨省运费',
    ]));
    checkUniv((int) DB::table('expenses')->where('category', '专线物流运费')->value('amount_cents') === 18000, 'Dynamic expense category failed');

    // 4. 商品 SKU / 条码 / 税率 / 效期管理（表单 + CSV 按 SKU 导入更新 + SKU 按合同价导入）
    $setupCtrl->product($makeReq($admin, 'POST', '/admin/products', [
        'sku' => 'HW-9001',
        'barcode' => '6920000090012',
        'name' => '工业级不锈钢卡箍',
        'category' => '工业紧固件',
        'spec' => 'DN50 304材质',
        'measure' => '只',
        'price' => '113.00', // 含13%税 = 不含税 100.00 + 税额 13.00
        'tax_rate' => '13',
        'active' => '1',
        'trace_required' => '1',
        'expiry_required' => '0', // 工业品免填保质期
    ]));
    $clamp = DB::table('products')->where('sku', 'HW-9001')->sole();
    checkUniv((int) $clamp->tax_rate_bp === 1300 && !(bool) $clamp->expiry_required, 'Product SKU/tax/expiry save mismatch');

    // 另建一个有保质期要求的商品（如消毒耗材）
    $setupCtrl->product($makeReq($admin, 'POST', '/admin/products', [
        'sku' => ' MED-2001 ',
        'barcode' => '6920000020019',
        'name' => '医用酒精消毒湿巾',
        'category' => '防护用品',
        'spec' => '80抽/包',
        'measure' => '包',
        'price' => '10.90', // 含9%税
        'tax_rate' => '9',
        'active' => '1',
        'trace_required' => '1',
        'expiry_required' => '1',
    ]));
    $wipes = DB::table('products')->where('sku', 'MED-2001')->sole();

    // CSV 按 SKU 匹配更新单价与条码
    $prodCsv = $tmp.'/products-sku.csv';
    file_put_contents($prodCsv, "商品编码(SKU),条形码,商品名称,分类,规格,计量单位,单价（元）,税率(%),可订状态,批次追溯,效期管理\nHW-9001,6920000090012,工业级不锈钢卡箍,工业紧固件,DN50 304材质,只,200.00,13,可订,实送时必填,不限效期\n");
    $setupCtrl->importProducts($makeReq($admin, 'POST', '/admin/products/import', [], [
        'file' => new UploadedFile($prodCsv, 'products-sku.csv', null, null, true),
    ]));
    checkUniv((int) DB::table('products')->whereId($clamp->id)->value('price_cents') === 20000, 'Product import by SKU failed');

    // 5. 客户等级折扣 (85 折) 与专属合同价优先级验证
    // 给 buyerA 单位设为 85 折 (85.00%)
    $unitA = DB::table('units')->find($buyerA->unit_id);
    $setupCtrl->unit($makeReq($admin, 'POST', '/admin/units', [
        'id' => $unitA->id,
        'name' => $unitA->name,
        'username' => $buyerA->username,
        'contact' => $unitA->contact,
        'phone' => $unitA->phone,
        'address' => $unitA->address,
        'discount' => '85',
        'active' => '1',
    ]));
    checkUniv((int) DB::table('units')->whereId($unitA->id)->value('discount_bp') === 8500, 'Unit discount_bp save failed');

    // HW-9001 基础价 200.00 元 -> 85 折应为 170.00 元 (17000 分)
    // MED-2001 通过 SKU 导入专属合同价 9.81 元 -> 优先走合同价 981 分（不叠加 85 折）
    $priceCsv = $tmp.'/sku-prices.csv';
    file_put_contents($priceCsv, "单位名称,商品编码(SKU),生效日期,合同单价（元）\n{$unitA->name},MED-2001,2026-12-01,9.81\n");
    $supCtrl = new Supplier();
    $supCtrl->importPrices($makeReq($admin, 'POST', '/admin/supplier/prices/import', ['reason' => '按SKU导入合同价'], [
        'file' => new UploadedFile($priceCsv, 'sku-prices.csv', null, null, true),
    ]));

    Carbon::setTestNow('2026-12-14 22:30:00'); // 已过 21:00，但关闭了截单限制，仍可下当日 2026-12-14 订单
    $catCtrl = new CatalogController();
    $catView = $catCtrl->catalog($makeReq($buyerA, 'GET', '/catalog'));
    $catData = $catView->getData();
    $catClamp = $catData['products']->firstWhere('id', $clamp->id);
    $catWipes = $catData['products']->firstWhere('id', $wipes->id);
    checkUniv((int) $catClamp->effective_price_cents === 17000, 'Tier discount price mismatch: '.$catClamp->effective_price_cents);
    checkUniv((int) $catWipes->effective_price_cents === 981, 'Contract price priority over discount failed: '.$catWipes->effective_price_cents);

    $catData['errors'] = new ViewErrorBag();
    $catHtml = view('portal-pages.catalog', $catData + ['role' => 'buyer'])->render();
    checkUniv(str_contains($catHtml, '全行业企业集采中心') && str_contains($catHtml, '¥170.00') && str_contains($catHtml, 'HW-9001'), 'Catalog universal render mismatch');

    // 6. 当日随时下单（无截单拦截）+ 快递物流发货单号 + 无效期批次 vs 必填效期批次
    $orderCtrl = new OrderController();
    $orderTok = (string) Str::uuid();
    $orderCtrl->submit($makeReq($buyerA, 'POST', '/orders', [
        'token' => $orderTok,
        'delivery_date' => '2026-12-14', // 当日急单
        'fulfillment_method' => 'express',
        'note' => '请发顺丰标快',
        'items' => [$clamp->id => '2', $wipes->id => '10'],
    ]));
    $order = DB::table('orders')->where('submit_token', $orderTok)->sole();
    checkUniv($order->fulfillment_method === 'express' && $order->delivery_date === '2026-12-14', 'Same-day express order failed');

    $lines = DB::table('order_lines')->where('order_id', $order->id)->get()->keyBy('product_id');
    $clampLine = $lines[$clamp->id];
    $wipesLine = $lines[$wipes->id];
    checkUniv((int) $clampLine->price_cents === 17000 && (int) $clampLine->tax_rate_bp === 1300 && $clampLine->sku === 'HW-9001', 'Order line snapshot mismatch');

    // 发货并回填快递公司和运单号
    $fulfillCtrl = new FulfillmentController();
    $fulfillCtrl->dispatch($makeReq($admin, 'POST', "/admin/orders/{$order->id}/dispatch", [
        'version' => 1,
        'fulfillment_method' => 'express',
        'carrier' => '顺丰速运',
        'tracking_number' => 'SF1688888888888',
    ]), $order->id);
    $dispatched = DB::table('orders')->find($order->id);
    checkUniv($dispatched->carrier === '顺丰速运' && $dispatched->tracking_number === 'SF1688888888888', 'Carrier tracking save failed');

    // 工业品卡箍免填有效期即可登记批次
    $supCtrl->batch($makeReq($admin, 'POST', "/admin/orders/{$order->id}/batches", [
        'line_id' => $clampLine->id,
        'lot' => 'LOT-304-202612',
        'quantity' => '2',
        'expires_on' => '',
    ]), $order->id);

    // 消毒湿巾启用了 expiry_required，不填有效期应报错拦截
    try {
        $supCtrl->batch($makeReq($admin, 'POST', "/admin/orders/{$order->id}/batches", [
            'line_id' => $wipesLine->id,
            'lot' => 'WIPE-202612',
            'quantity' => '10',
            'expires_on' => '',
        ]), $order->id);
        throw new RuntimeException('Missing expiry accepted for expiry_required product');
    } catch (ValidationException $e) {
        checkUniv(isset($e->errors()['expires_on']), 'Expected expires_on validation error');
    }

    // 补上有效期后登记成功
    $supCtrl->batch($makeReq($admin, 'POST', "/admin/orders/{$order->id}/batches", [
        'line_id' => $wipesLine->id,
        'lot' => 'WIPE-202612',
        'quantity' => '10',
        'expires_on' => '2028-12-14',
    ]), $order->id);

    // 完成实送
    $fulfillCtrl->deliver($makeReq($admin, 'POST', "/admin/orders/{$order->id}/deliver", [
        'version' => 2,
        'items' => [$clampLine->id => '2', $wipesLine->id => '10'],
    ]), $order->id);

    // 7. 对账单含税 / 不含税 / 税额拆分校验
    // 卡箍: 2 * 170.00 = 340.00 元 (34000分, 13%税) => 不含税 round(34000/1.13)=30088, 税额 3912
    // 湿巾: 10 * 9.81 = 98.10 元 (9810分, 9%税)   => 不含税 round(9810/1.09)=9000,   税额 810
    // 合计: 含税 43810 分, 不含税 39088 分, 税额 4722 分
    $stmtCtrl = new Statements();
    $stmtReq = $makeReq($admin, 'GET', "/admin/statements/unit-{$unitA->id}", ['period' => '2026-12']);
    $stmtData = $stmtCtrl->show($stmtReq, 'unit-'.$unitA->id)->getData();
    checkUniv(
        $stmtData['amount'] === 43810 && $stmtData['netAmount'] === 39088 && $stmtData['taxAmount'] === 4722,
        sprintf('Statement tax split mismatch: gross=%d net=%d tax=%d', $stmtData['amount'], $stmtData['netAmount'], $stmtData['taxAmount'])
    );
    $stmtXlsx = $stmtCtrl->export($stmtReq, 'unit-'.$unitA->id)->getFile()->getPathname();
    $stmtSheets = Workbook::read($stmtXlsx);
    @unlink($stmtXlsx);
    checkUniv(count($stmtSheets) === 6, 'Statement summary sheet row count mismatch');

    // 8. 客户等级折扣触发的价格倒挂预警校验
    // 卡箍基础价 200.00 元，若库存均价 180.00 元：基础价(200)不倒挂，但 buyerA 的 85 折价(170)低于成本(180)，应触发折扣倒挂预警！
    $supId = DB::table('upstream_suppliers')->insertGetId([
        'name' => '精工不锈钢厂', 'category' => '工业紧固件', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    (new InventoryController())->store($makeReq($admin, 'POST', '/admin/inventory', [
        'token' => (string) Str::uuid(),
        'kind' => 'purchase',
        'product_id' => $clamp->id,
        'quantity' => '10',
        'unit_cost' => '180.00',
        'supplier_id' => $supId,
    ]));
    $analytics = BusinessAnalytics::report('2026-12');
    $discountAlert = collect($analytics['invertedPrices'])->first(fn ($a) => $a['product_id'] === (int) $clamp->id && str_contains($a['scope'], '折扣价'));
    // 85 折后含税 170.00 元，还原为不含税 150.44 元（17000 − 1956 税）后与不含税均价 180.00 元比较，仍然倒挂。
    checkUniv($discountAlert !== null && $discountAlert['sell_cents'] === 15044 && $discountAlert['avg_cost_cents'] === 18000, 'Discount price inversion alert missing');
    // 基础价含税 200.00 元，还原为不含税 176.99 元后已低于均价 180.00 元，必须同样报出倒挂（此前按含税价比较会漏报）。
    $baseAlert = collect($analytics['invertedPrices'])->first(fn ($a) => $a['product_id'] === (int) $clamp->id && $a['scope'] === '基础售价');
    checkUniv($baseAlert !== null && $baseAlert['sell_cents'] === 17699, 'Base price inversion alert missing after tax normalisation');

    echo "Universal V1.3 OK\n";
} finally {
    File::deleteDirectory($tmp);
}
