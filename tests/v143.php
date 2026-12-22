<?php

use App\Http\Controllers\ApiController;
use App\Http\Controllers\DeliveryPrintController;
use App\Http\Controllers\InstallController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\PurchasePlanController;
use App\Http\Controllers\PurchaseStatisticsController;
use App\Http\Controllers\ReturnOrderController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\Statements;
use App\Http\Controllers\Supplier;
use App\Models\User;
use App\Services\Inventory;
use App\Services\Money;
use App\Services\Schedule;
use App\Services\SystemSettings;
use App\Services\Updates\Release;
use App\Services\Updates\Updater;
use App\Services\WebhookNotifier;
use App\Services\Workbook;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require __DIR__.'/../vendor/autoload.php';
foreach (['APP_ENV' => 'local', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'SESSION_DRIVER' => 'array'] as $k => $v) {
    $_SERVER[$k] = $_ENV[$k] = $v;
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function check143(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$makeReq = function (?User $user, string $method, string $uri, array $params = [], array $files = [], array $headers = []) use ($app): Request {
    $req = Request::create($uri, $method, $params, [], $files);
    foreach ($headers as $k => $v) {
        $req->headers->set($k, $v);
    }
    $req->setLaravelSession($app->make('session')->driver());
    if ($user) {
        $req->setUserResolver(fn () => $user);
        $app->make('auth')->setUser($user);
    }
    $app->instance('request', $req);
    View::share('errors', new ViewErrorBag());
    return $req;
};

$expectValidation = function (callable $fn, string $msg): void {
    try {
        $fn();
    } catch (ValidationException) {
        return;
    }
    throw new RuntimeException('Expected ValidationException: '.$msg);
};

$expectHttp = function (int $status, callable $fn, string $msg): void {
    try {
        $fn();
    } catch (HttpException $e) {
        check143($e->getStatusCode() === $status, "{$msg} (got {$e->getStatusCode()})");
        return;
    }
    throw new RuntimeException("Expected HTTP {$status}: {$msg}");
};

Artisan::call('migrate', ['--force' => true]);
Storage::fake('local');

// 1. Money::parse & escapeLike
check143(Money::parse('9999999.99', 'credit_limit', '信用额度', 7) === 999999999, '7-digit credit limit should parse');
check143(Money::parse('0.5', 'price', '单价') === 50, 'Decimal money should parse');
$expectValidation(fn () => Money::parse('-1', 'price', '单价'), 'negative money rejected');
$expectValidation(fn () => Money::parse('1.234', 'price', '单价'), '3-decimal money rejected');
check143(Money::escapeLike('100%_a\\b') === '100\\%\\_a\\\\b', 'escapeLike should escape wildcards');

// 2. Workbook hardening: MAX_COLUMNS, ruby stripping, sci-notation, UTF-16LE CSV
$buildXlsx = function (string $sheetXml, string $sharedXml): string {
    $path = tempnam(sys_get_temp_dir(), 'wb143_').'.xlsx';
    $zip = new ZipArchive();
    check143($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'create xlsx');
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/sharedStrings.xml', $sharedXml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();
    return $path;
};

$goodXlsx = $buildXlsx(
    '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1"><v>1.23E+5</v></c><c r="C1"><v>1.25E-2</v></c></row></sheetData></worksheet>',
    '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="1" uniqueCount="1"><si><r><t>苹果</t></r><rPh sb="0" eb="2"><t>PINGGUO</t></rPh><phoneticPr fontId="0"/></si></sst>'
);
$parsedWb = Workbook::read($goodXlsx);
@unlink($goodXlsx);
check143(($parsedWb[0][0] ?? '') === '苹果', 'Workbook should strip <rPh> ruby phonetic text');
check143(($parsedWb[0][1] ?? '') === '123000', 'Workbook should expand positive scientific notation');
check143(($parsedWb[0][2] ?? '') === '0.0125', 'Workbook should expand negative scientific notation');

$wideXlsx = $buildXlsx(
    '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="HA1"><v>1</v></c></row></sheetData></worksheet>',
    '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="0" uniqueCount="0"></sst>'
);
$wideRejected = false;
try {
    Workbook::read($wideXlsx);
} catch (ValidationException) {
    $wideRejected = true;
} finally {
    @unlink($wideXlsx);
}
check143($wideRejected, 'Workbook should reject columns beyond MAX_COLUMNS=128');

$csvPath = tempnam(sys_get_temp_dir(), 'csv143_').'.csv';
file_put_contents($csvPath, "\xFF\xFE".mb_convert_encoding("名称,价格\n大米,5.50\n", 'UTF-16LE', 'UTF-8'));
$csvRows = Workbook::read($csvPath);
@unlink($csvPath);
check143(($csvRows[0][0] ?? '') === '名称' && ($csvRows[1][0] ?? '') === '大米', 'Workbook should decode UTF-16LE CSV');

// 3. SystemSettings order_cutoff & batch_lookback_days
SystemSettings::save(['cutoff_enabled' => true, 'order_cutoff' => '19:30', 'batch_lookback_days' => 180]);
check143(SystemSettings::get('order_cutoff') === '19:30', 'order_cutoff saved');
check143(SystemSettings::get('batch_lookback_days') === 180, 'batch_lookback_days saved');
check143(Schedule::cutoff(today()->toDateString())->format('H:i') === '19:30', 'Schedule::cutoff uses SystemSettings');
SystemSettings::applyPreset('general');
check143(SystemSettings::get('order_cutoff') === '19:30' && SystemSettings::get('batch_lookback_days') === 180, 'applyPreset keeps cutoff and lookback');

// Seed base actors
$admin = User::create([
    'name' => '管理员', 'username' => 'admin', 'password' => 'Secret-Pass-123!', 'role' => 'admin', 'active' => true,
]);
$driver = User::create([
    'name' => '司机甲', 'username' => 'driver1', 'password' => 'Secret-Pass-123!', 'role' => 'driver', 'active' => true,
]);
$entityId = DB::table('billing_entities')->insertGetId(['name' => '集团结算']);
$unitId = DB::table('units')->insertGetId([
    'name' => '第一单位', 'contact' => '张三', 'phone' => '13800001111', 'address' => '主路1号',
    'billing_entity_id' => $entityId, 'created_at' => now(), 'updated_at' => now(),
]);
$buyer = User::create([
    'name' => '第一单位', 'username' => 'buyer1', 'password' => 'Secret-Pass-123!', 'role' => 'buyer', 'unit_id' => $unitId, 'active' => true,
]);
$unitFinance = User::create([
    'name' => '单位财务', 'username' => 'uf1', 'password' => 'Secret-Pass-123!', 'role' => 'unit_finance', 'unit_id' => $unitId, 'active' => true,
]);
$noUnitUser = User::create([
    'name' => '无单位账号', 'username' => 'nounit', 'password' => 'Secret-Pass-123!', 'role' => 'buyer', 'unit_id' => null, 'active' => true,
]);
$supplierId = DB::table('upstream_suppliers')->insertGetId([
    'name' => '基地A', 'category' => '蔬果', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
]);

// 4. PurchasePlanController missing unit guard
$expectHttp(403, fn () => app(PurchasePlanController::class)->save($makeReq($noUnitUser, 'POST', '/plans', [
    'plan_name' => '计划', 'items' => [],
])), 'PurchasePlanController requires unit');

// 5. SetupController::importProducts: preserve omitted columns, case-insensitive SKU, cross-key dedup
$p1 = DB::table('products')->insertGetId([
    'sku' => 'SKU-AB', 'barcode' => '690001', 'name' => '特级大米', 'category' => '粮油', 'spec' => '25kg/袋', 'measure' => '袋',
    'price_cents' => 12500, 'tax_rate_bp' => 900, 'active' => false, 'trace_required' => true, 'expiry_required' => true,
    'created_at' => now(), 'updated_at' => now(),
]);
$p2 = DB::table('products')->insertGetId([
    'sku' => 'SKU-CD', 'name' => '大豆油', 'category' => '粮油', 'spec' => '5L/桶', 'measure' => '桶',
    'price_cents' => 6000, 'tax_rate_bp' => 900, 'active' => true, 'trace_required' => false,
    'created_at' => now(), 'updated_at' => now(),
]);
$omitCsv = tempnam(sys_get_temp_dir(), 'imp143_').'.csv';
file_put_contents($omitCsv, "商品编码,商品名称,分类,规格,计量单位\nsku-ab,特级大米,粮油,25kg/袋,袋\n");
app(SetupController::class)->importProducts($makeReq($admin, 'POST', '/admin/products/import', [], [
    'file' => new UploadedFile($omitCsv, 'omit.csv', 'text/csv', null, true),
]));
@unlink($omitCsv);
$afterP1 = DB::table('products')->find($p1);
check143((int) $afterP1->price_cents === 12500, 'Omitted price column must preserve price_cents');
check143((int) $afterP1->active === 0, 'Omitted active column must preserve inactive state');
check143((int) $afterP1->trace_required === 1, 'Omitted trace column must preserve trace_required');

$dupCsv = tempnam(sys_get_temp_dir(), 'dup143_').'.csv';
file_put_contents($dupCsv, "商品ID,商品编码,商品名称,分类,规格,计量单位\n{$p1},,特级大米,粮油,25kg/袋,袋\n,sku-ab,另一个名,粮油,10kg/袋,袋\n");
$expectValidation(fn () => app(SetupController::class)->importProducts($makeReq($admin, 'POST', '/admin/products/import', [], [
    'file' => new UploadedFile($dupCsv, 'dup.csv', 'text/csv', null, true),
])), 'Cross-key duplicate product rows must be rejected');
@unlink($dupCsv);

// 6. StaffController::batchAssign skips express/pickup orders
$day = today()->toDateString();
$oDelivery = DB::table('orders')->insertGetId([
    'number' => 'ORD-DEL', 'unit_id' => $unitId, 'unit_name' => '第一单位', 'user_id' => $buyer->id,
    'delivery_date' => $day, 'cutoff_at' => now(), 'contact' => 'a', 'phone' => '1', 'address' => 'x',
    'status' => 'submitted', 'fulfillment_method' => 'delivery', 'submit_token' => (string) Str::uuid(), 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
]);
$oExpress = DB::table('orders')->insertGetId([
    'number' => 'ORD-EXP', 'unit_id' => $unitId, 'unit_name' => '第一单位', 'user_id' => $buyer->id,
    'delivery_date' => $day, 'cutoff_at' => now(), 'contact' => 'a', 'phone' => '1', 'address' => 'x',
    'status' => 'submitted', 'fulfillment_method' => 'express', 'submit_token' => (string) Str::uuid(), 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
]);
$oPickup = DB::table('orders')->insertGetId([
    'number' => 'ORD-PKP', 'unit_id' => $unitId, 'unit_name' => '第一单位', 'user_id' => $buyer->id,
    'delivery_date' => $day, 'cutoff_at' => now(), 'contact' => 'a', 'phone' => '1', 'address' => 'x',
    'status' => 'submitted', 'fulfillment_method' => 'pickup', 'submit_token' => (string) Str::uuid(), 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
]);
app(StaffController::class)->batchAssign($makeReq($admin, 'POST', '/admin/deliveries/batch-driver', [
    'ids' => [$oDelivery, $oExpress, $oPickup], 'driver_id' => $driver->id,
]));
check143((int) DB::table('orders')->whereId($oDelivery)->value('assigned_driver_id') === (int) $driver->id, 'delivery assigned');
check143(DB::table('orders')->whereId($oExpress)->value('assigned_driver_id') === null, 'express skipped');
check143(DB::table('orders')->whereId($oPickup)->value('assigned_driver_id') === null, 'pickup skipped');

// 7. Supplier::batch supplement cap, removeBatch PDF cleanup, editableOrder blocks delivered
$oSupp = DB::table('orders')->insertGetId([
    'number' => 'ORD-SUP', 'unit_id' => $unitId, 'unit_name' => '第一单位', 'user_id' => $buyer->id,
    'source_order_id' => $oDelivery, 'delivery_date' => $day, 'cutoff_at' => now(), 'contact' => 'a', 'phone' => '1', 'address' => 'x',
    'status' => 'submitted', 'submit_token' => (string) Str::uuid(), 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
]);
$lineSupp = DB::table('order_lines')->insertGetId([
    'order_id' => $oSupp, 'product_id' => $p2, 'name' => '大豆油', 'spec' => '5L/桶', 'measure' => '桶',
    'requested' => 500, 'actual' => null, 'price_cents' => 6000, 'tax_rate_bp' => 900,
]);
$expectValidation(fn () => app(Supplier::class)->batch($makeReq($admin, 'POST', "/admin/orders/{$oSupp}/batches", [
    'line_id' => $lineSupp, 'lot' => 'LOT-OVER', 'quantity' => '6',
]), $oSupp), 'supplement batch cannot exceed requested');
$pdfFile = UploadedFile::fake()->create('qc.pdf', 10, 'application/pdf');
app(Supplier::class)->batch($makeReq($admin, 'POST', "/admin/orders/{$oSupp}/batches", [
    'line_id' => $lineSupp, 'lot' => 'LOT-OK', 'quantity' => '5',
], ['pdf' => $pdfFile]), $oSupp);
$batchRow = DB::table('delivery_batches')->where('order_line_id', $lineSupp)->first();
check143($batchRow && $batchRow->document_path && Storage::disk('local')->exists($batchRow->document_path), 'batch PDF stored');
app(Supplier::class)->removeBatch($makeReq($admin, 'POST', "/admin/orders/{$oSupp}/batches/{$batchRow->id}/remove", [
    'reason' => '录入错误',
]), $oSupp, $batchRow->id);
check143(!Storage::disk('local')->exists($batchRow->document_path), 'orphaned batch PDF deleted on removeBatch');

// 8. Dedicated return_in/return_loss/return_out + unitCostCents overflow safety + InventoryController & PurchaseStatisticsController deduction
$costSafe = Inventory::unitCostCents(PHP_INT_MAX - 10, 1000);
check143($costSafe > 0, 'unitCostCents handles huge balance without overflow');

DB::table('stock_movements')->insert([
    'product_id' => $p2, 'supplier_id' => $supplierId, 'user_id' => $admin->id, 'token' => (string) Str::uuid(),
    'kind' => 'opening', 'quantity' => 1000, 'value_cents' => 40000, 'unit_cost_cents' => 4000,
    'balance' => 1000, 'balance_cents' => 40000, 'note' => '期初', 'created_at' => now(),
]);
$oDone = DB::table('orders')->insertGetId([
    'number' => 'ORD-DONE', 'unit_id' => $unitId, 'unit_name' => '第一单位', 'user_id' => $buyer->id,
    'delivery_date' => $day, 'cutoff_at' => now(), 'contact' => 'a', 'phone' => '1', 'address' => 'x',
    'status' => 'delivered', 'delivered_at' => now(), 'submit_token' => (string) Str::uuid(), 'version' => 2, 'created_at' => now(), 'updated_at' => now(),
]);
DB::table('order_lines')->insert([
    'order_id' => $oDone, 'product_id' => $p2, 'name' => '大豆油', 'spec' => '5L/桶', 'measure' => '桶',
    'requested' => 500, 'actual' => 500, 'price_cents' => 6000, 'tax_rate_bp' => 900, 'cost_cents' => 20000,
]);
$expectValidation(fn () => app(Supplier::class)->batch($makeReq($admin, 'POST', "/admin/orders/{$oDone}/batches", [
    'line_id' => $lineSupp, 'lot' => 'LOT-DELIV', 'quantity' => '1',
]), $oDone), 'Supplier::editableOrder must block delivered orders');

$period = now()->format('Y-m');
app(ReturnOrderController::class)->store($makeReq($admin, 'POST', '/admin/returns', [
    'token' => (string) Str::uuid(), 'unit_id' => $unitId, 'order_id' => $oDone, 'product_id' => $p2,
    'quantity' => '1', 'amount' => '60.00', 'disposition' => 'restock', 'occurred_on' => $day, 'reason' => '破损退回',
]));
$retRow = DB::table('return_orders')->latest('id')->first();
check143(DB::table('stock_movements')->where('product_id', $p2)->latest('id')->value('kind') === 'return_in', 'restock return uses return_in kind');
$invView = app(InventoryController::class)->index($makeReq($admin, 'GET', '/admin/inventory', ['month' => $period]));
$invData = $invView->getData();
check143($invData['revenue'] === 24000, "Inventory revenue deducts return (30000-6000=24000, got {$invData['revenue']})");
check143($invData['shrinkage'] === 0, "return_in does not distort shrinkage (got {$invData['shrinkage']})");

$statView = app(PurchaseStatisticsController::class)->index($makeReq($admin, 'GET', '/admin/statistics', ['period' => $period]));
$statData = $statView->getData();
check143($statData['months'][$period] === 24000, "PurchaseStatistics months deducts return (got {$statData['months'][$period]})");
$firstUnit = reset($statData['byUnit']);
check143($firstUnit && $firstUnit['amount'] === 24000, 'PurchaseStatistics byUnit deducts return (got '.($firstUnit['amount'] ?? 'null').')');

app(ReturnOrderController::class)->void($makeReq($admin, 'POST', "/admin/returns/{$retRow->id}/void", [
    'reason' => '误录冲回',
]), $retRow->id);
check143(DB::table('stock_movements')->where('product_id', $p2)->latest('id')->value('kind') === 'return_out', 'voiding restock return uses return_out kind');

// 9. WebhookNotifier IP checks
check143(!WebhookNotifier::isPublicIp('::ffff:127.0.0.1'), 'IPv4-mapped loopback blocked');
check143(!WebhookNotifier::isPublicIp('::ffff:169.254.169.254'), 'IPv4-mapped metadata blocked');
check143(!WebhookNotifier::isPublicIp('100.64.0.10'), 'CGNAT blocked');
check143(!WebhookNotifier::isPublicIp('198.18.0.1'), 'benchmarking range blocked');
check143(!WebhookNotifier::isPublicIp('fd00::1'), 'IPv6 ULA blocked');
check143(!WebhookNotifier::isPublicIp('fe80::1'), 'IPv6 link-local blocked');
check143(!WebhookNotifier::isPublicIp('ff02::1'), 'IPv6 multicast blocked');
check143(WebhookNotifier::isPublicIp('1.1.1.1'), 'public IPv4 allowed');

// 10. DeliveryPrintController::confirm returns actual updated count
DB::table('orders')->whereId($oDelivery)->update(['version' => 2, 'last_printed_version' => 2, 'last_printed_at' => now()]);
$printResp = app(DeliveryPrintController::class)->confirm($makeReq($admin, 'POST', '/admin/deliveries/print/confirm', [
    'slips' => [
        ['id' => $oDelivery, 'version' => 1],
        ['id' => $oExpress, 'version' => 1],
    ],
]));
check143(str_contains($printResp->getSession()->get('message', ''), '1 张'), 'confirm reports actual updated count (1 张)');

// 11. InvoiceController partial escaped search & excludes cancelled orders from unitEntities
$oCancelled = DB::table('orders')->insertGetId([
    'number' => 'ORD-CXL', 'unit_id' => $unitId, 'unit_name' => '第一单位', 'billing_entity_id' => $entityId, 'user_id' => $buyer->id,
    'delivery_date' => $day, 'cutoff_at' => now(), 'contact' => 'a', 'phone' => '1', 'address' => 'x',
    'status' => 'cancelled', 'submit_token' => (string) Str::uuid(), 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
]);
$invId = DB::table('invoices')->insertGetId([
    'unit_id' => $unitId, 'user_id' => $admin->id, 'period' => $period, 'number' => 'INV_100%_TEST',
    'path' => 'invoices/fake.pdf', 'created_at' => now(), 'updated_at' => now(),
]);
$invPartial = app(InvoiceController::class)->invoices($makeReq($admin, 'GET', '/invoices', ['number' => '100%_T']));
check143($invPartial->getData()['invoices']->total() === 1, 'partial escaped invoice number match works');
$invMiss = app(InvoiceController::class)->invoices($makeReq($admin, 'GET', '/invoices', ['number' => '100XXT']));
check143($invMiss->getData()['invoices']->total() === 0, 'escaped %/_ wildcards do not overmatch');
$ufInv = app(InvoiceController::class)->invoices($makeReq($unitFinance, 'GET', '/invoices'));
check143($ufInv->getData()['unitEntities']->isEmpty(), 'cancelled orders excluded from unitEntities');

// 12. ApiController pagination meta & LIKE escape
$plain = 'dsk_'.Str::random(40);
DB::table('api_tokens')->insert([
    'name' => 'Test', 'token_hash' => hash('sha256', $plain), 'prefix' => substr($plain, 0, 12),
    'user_id' => $admin->id, 'created_at' => now(), 'updated_at' => now(),
]);
$apiJson = app(ApiController::class)->products($makeReq(null, 'GET', '/api/v1/products?per_page=1&page=1', [], [], ['Authorization' => 'Bearer '.$plain]))->getData(true);
check143(($apiJson['meta']['per_page'] ?? 0) === 1 && ($apiJson['meta']['total'] ?? 0) === 1, 'API products returns meta pagination');
DB::table('container_movements')->insert([
    'unit_id' => $unitId, 'container_name' => '周转筐', 'kind' => 'lend', 'quantity' => 5,
    'token' => (string) Str::uuid(), 'user_id' => $admin->id, 'occurred_on' => $day, 'created_at' => now(),
]);
$ctrJson = app(ApiController::class)->containers($makeReq(null, 'GET', '/api/v1/containers?per_page=10&page=1', [], [], ['Authorization' => 'Bearer '.$plain]))->getData(true);
check143(($ctrJson['meta']['total'] ?? 0) === 1 && count($ctrJson['data']) === 1, 'API containers returns meta pagination');

// 13. Statements::reopen blocks pending payment_proofs and logs rejected ones
$stmtId = DB::table('statements')->insertGetId([
    'subject' => 'unit-'.$unitId, 'period' => $period, 'name' => '第一单位',
    'snapshot' => json_encode([]), 'amount_cents' => 10000, 'created_at' => now(), 'updated_at' => now(),
]);
$proofId = DB::table('payment_proofs')->insertGetId([
    'statement_id' => $stmtId, 'unit_id' => $unitId, 'amount_cents' => 10000,
    'file_path' => 'payment-proofs/x.png', 'status' => 'pending', 'submitted_by' => $unitFinance->id,
    'created_at' => now(), 'updated_at' => now(),
]);
$expectValidation(fn () => app(Statements::class)->reopen($makeReq($admin, 'POST', "/admin/statements/{$stmtId}/reopen", [
    'reason' => '测试重开',
]), $stmtId), 'reopen blocked by pending payment proof');
DB::table('payment_proofs')->whereId($proofId)->update(['status' => 'rejected']);
app(Statements::class)->reopen($makeReq($admin, 'POST', "/admin/statements/{$stmtId}/reopen", [
    'reason' => '无待审核水单后重开',
]), $stmtId);
check143(DB::table('statements')->find($stmtId) === null, 'reopen succeeds when proofs rejected');
$reopenLog = DB::table('operation_logs')->where('action', '重新打开账期')->latest('id')->first();
check143($reopenLog && str_contains($reopenLog->changes, '随单清理水单'), 'reopen logs removed rejected proofs');

// 14. Release files whitelist & Updater snapshot coverage
$files = Release::files(base_path());
check143(isset($files['public/manifest.webmanifest']), 'Release includes public/manifest.webmanifest');
check143(isset($files['public/robots.txt']), 'Release includes public/robots.txt');
$snap = Updater::snapshot();
foreach (['return_orders', 'payment_proofs', 'api_tokens', 'receipts.write_off_cents', 'return_orders.amount_cents'] as $k) {
    check143(array_key_exists($k, $snap), "Updater::snapshot includes {$k}");
}
$subset = Updater::snapshot(['users', 'orders']);
check143(array_keys($subset) === ['users', 'orders'], 'Updater::snapshot filters requested keys');

// 15. InstallController corrupt install.key guard
$keyPath = storage_path('framework/install.key');
$origKey = is_file($keyPath) ? file_get_contents($keyPath) : null;
file_put_contents($keyPath, '{corrupt');
try {
    $resp = app(InstallController::class)($makeReq(null, 'POST', '/install', [
        'setup_code' => 'bad', 'name' => 'A', 'username' => 'adm',
        'password' => 'Secret-Pass-123!', 'password_confirmation' => 'Secret-Pass-123!',
    ]));
    check143(false, 'corrupt install.key should not succeed');
} catch (HttpException|ValidationException) {
    // Expected clean abort/validation instead of TypeError
} finally {
    if ($origKey === null) {
        @unlink($keyPath);
    } else {
        file_put_contents($keyPath, $origKey);
    }
}

// 16. Migration rollback smoke test on V1.4.3 migration
Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]);
Artisan::call('migrate', ['--force' => true]);

echo "V1.4.3 audit OK\n";
