<?php
use App\Http\Controllers\Accounts;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\DeliveryPrintController;
use App\Http\Controllers\FulfillmentController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProcurementReportController;
use App\Http\Controllers\PurchasePlanController;
use App\Http\Controllers\PurchaseStatisticsController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\Statements;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\Supplier;
use App\Http\Controllers\UpstreamSupplierController;
use Illuminate\Support\Facades\Route;
Route::get('/brand-assets/{file}',[SetupController::class,'brandAsset'])
    ->where('file','[a-f0-9-]{36}\.(?:jpg|jpeg|png|webp)');
Route::get('/trace/{lot}',[\App\Http\Controllers\TraceController::class,'publicTrace'])->middleware('throttle:60,1');
Route::prefix('api/v1')->middleware('throttle:60,1')->group(function () {
    Route::get('/products',[\App\Http\Controllers\ApiController::class,'products']);
    Route::get('/units',[\App\Http\Controllers\ApiController::class,'units']);
    Route::get('/suppliers',[\App\Http\Controllers\ApiController::class,'suppliers']);
    Route::get('/orders',[\App\Http\Controllers\ApiController::class,'orders']);
    Route::get('/orders/{id}',[\App\Http\Controllers\ApiController::class,'orderDetail'])->whereNumber('id');
    Route::post('/orders',[\App\Http\Controllers\ApiController::class,'createOrder']);
    Route::get('/stock',[\App\Http\Controllers\ApiController::class,'stock']);
    Route::get('/statements',[\App\Http\Controllers\ApiController::class,'statements']);
    Route::get('/returns',[\App\Http\Controllers\ApiController::class,'returns']);
    Route::get('/containers',[\App\Http\Controllers\ApiController::class,'containers']);
});
Route::get('/login',[SessionController::class,'login'])->name('login')->middleware('guest');
Route::post('/login',[SessionController::class,'authenticate'])->middleware(['guest','throttle:login']);
Route::post('/logout',[SessionController::class,'logout'])->middleware('auth');
Route::post('/password',[SessionController::class,'updatePassword'])
    ->middleware(['auth','role:admin,buyer,driver,finance,unit_finance','throttle:8,1']);
Route::get('/',[SessionController::class,'home'])->name('home')->middleware(['auth','role:admin,buyer,driver,finance,unit_finance']);
Route::get('/app-version',[\App\Http\Controllers\UpdateController::class,'version'])
    ->middleware(['auth','role:admin,buyer,driver,finance,unit_finance']);
Route::middleware(['auth','role:buyer'])->group(function () {
    Route::get('/catalog',[CatalogController::class,'catalog']);
    Route::post('/catalog/{id}/favorite',[CatalogController::class,'favorite'])->whereNumber('id');
    Route::get('/plans',[PurchasePlanController::class,'index']);
    Route::post('/plans',[PurchasePlanController::class,'save']);
    Route::post('/plans/{id}/active',[PurchasePlanController::class,'setActive'])->whereNumber('id');
    Route::post('/orders',[OrderController::class,'submit']);
    Route::get('/orders',[OrderController::class,'orders']);
    Route::post('/orders/{id}/change',[OrderController::class,'change'])->whereNumber('id');
    Route::post('/orders/{id}/cancel',[OrderController::class,'cancel'])->whereNumber('id');
});
Route::middleware(['auth','role:admin,buyer,driver,finance'])->group(function () {
    Route::get('/orders/{id}',[OrderController::class,'detail'])->whereNumber('id');
    Route::get('/orders/{id}/pod',[FulfillmentController::class,'showPod'])->whereNumber('id');
    Route::get('/product-images/{file}',[CatalogController::class,'productImage'])
        ->where('file','[a-f0-9-]{36}\.(?:jpg|jpeg|png|webp)');
});
Route::middleware(['auth','role:admin,finance,unit_finance'])->group(function () {
    Route::get('/invoices',[InvoiceController::class,'invoices']);
    Route::get('/invoices/statements/{id}/download',[InvoiceController::class,'downloadStatement'])->whereNumber('id');
    Route::post('/invoices/statements/{id}/proof',[\App\Http\Controllers\PaymentProofController::class,'submit'])->whereNumber('id');
    Route::get('/payment-proofs/{id}/download',[\App\Http\Controllers\PaymentProofController::class,'download'])->whereNumber('id');
    Route::get('/invoices/{id}/download',[InvoiceController::class,'download'])->whereNumber('id');
});
Route::middleware(['auth','role:admin'])->prefix('admin')->group(function () {
    Route::post('/inventory',[\App\Http\Controllers\InventoryController::class,'store']);
    Route::post('/inventory/stocktake',[\App\Http\Controllers\InventoryController::class,'stocktake']);
    Route::get('/updates',[\App\Http\Controllers\UpdateController::class,'index']);
    Route::post('/updates/check',[\App\Http\Controllers\UpdateController::class,'check'])->middleware('throttle:6,1');
    Route::post('/updates/notice',[\App\Http\Controllers\UpdateController::class,'publishNotice'])->middleware('throttle:10,1');
    Route::post('/updates/install',[\App\Http\Controllers\UpdateController::class,'install'])->middleware('throttle:3,1');
    Route::get('/dashboard',[\App\Http\Controllers\DashboardController::class,'index']);
    Route::get('/management',[\App\Http\Controllers\ManagementController::class,'index']);
    Route::get('/management/export',[\App\Http\Controllers\ManagementController::class,'export']);
    Route::get('/statistics',[PurchaseStatisticsController::class,'index']);
    Route::get('/upstream-suppliers',[UpstreamSupplierController::class,'index']);
    Route::post('/upstream-suppliers',[UpstreamSupplierController::class,'save']);
    Route::post('/upstream-suppliers/{id}',[UpstreamSupplierController::class,'save'])->whereNumber('id');
    Route::get('/supplier',[Supplier::class,'index']);
    Route::post('/supplier/entities',[Supplier::class,'entity']);
    Route::post('/supplier/assign',[Supplier::class,'assign']);
    Route::post('/supplier/sites',[Supplier::class,'site']);
    Route::post('/supplier/prices',[Supplier::class,'price']);
    Route::get('/supplier/prices/export',[Supplier::class,'exportPrices']);
    Route::get('/supplier/prices/quote',[Supplier::class,'quote']);
    Route::post('/supplier/prices/import',[Supplier::class,'importPrices']);
    Route::get('/summary',[ProcurementReportController::class,'summary']);
    Route::get('/summary/picklist',[ProcurementReportController::class,'picklist']);
    Route::post('/summary/restock-inbound',[ProcurementReportController::class,'restockInbound']);
    Route::get('/export',[ProcurementReportController::class,'export']);
    Route::get('/manage',[SetupController::class,'manage']);
    Route::post('/settings',[SetupController::class,'saveSettings']);
    Route::post('/settings/webhook-test',[SetupController::class,'testWebhook'])->middleware('throttle:6,1');
    Route::post('/settings/webhook-alerts',[SetupController::class,'pushAlerts'])->middleware('throttle:6,1');
    Route::post('/settings/branding',[SetupController::class,'saveBranding']);
    Route::post('/settings/preset',[SetupController::class,'applyPreset']);
    Route::post('/units',[SetupController::class,'unit']);
    Route::post('/products',[SetupController::class,'product']);
    Route::get('/products/export',[SetupController::class,'exportProducts']);
    Route::post('/products/import',[SetupController::class,'importProducts']);
    Route::post('/staff',[StaffController::class,'save']);
    Route::get('/orders/new',[OrderController::class,'adminCreate']);
    Route::post('/orders/parse-text',[OrderController::class,'parseOrderText']);
    Route::post('/orders',[OrderController::class,'adminSubmit']);
    Route::get('/api-tokens',[\App\Http\Controllers\ApiController::class,'tokens']);
    Route::post('/api-tokens',[\App\Http\Controllers\ApiController::class,'createToken']);
    Route::post('/api-tokens/{id}/revoke',[\App\Http\Controllers\ApiController::class,'revokeToken'])->whereNumber('id');
    Route::get('/certificates',[\App\Http\Controllers\TraceController::class,'certificates']);
    Route::post('/certificates',[\App\Http\Controllers\TraceController::class,'storeCertificate']);
    Route::get('/certificates/{id}/download',[\App\Http\Controllers\TraceController::class,'downloadCertificate'])->whereNumber('id');
    Route::post('/orders/{id}/cancel',[OrderController::class,'adminCancel'])->whereNumber('id');
    Route::post('/orders/{id}/driver',[StaffController::class,'assign'])->whereNumber('id');
    Route::post('/deliveries/batch-driver',[StaffController::class,'batchAssign']);
});
Route::middleware(['auth','role:admin,driver,finance'])->prefix('admin')->group(function () {
    Route::get('/containers',[\App\Http\Controllers\ContainerController::class,'index']);
    Route::post('/containers',[\App\Http\Controllers\ContainerController::class,'store']);
});
Route::middleware(['auth','role:admin,driver'])->prefix('admin')->group(function () {
    Route::get('/deliveries',[FulfillmentController::class,'index']);
    Route::post('/deliveries/batch-dispatch',[FulfillmentController::class,'batchDispatch']);
    Route::get('/deliveries/print',[DeliveryPrintController::class,'preview']);
    Route::get('/deliveries/loading-sheet',[ProcurementReportController::class,'loadingSheet']);
    Route::get('/supplier/batches/{id}/label',[\App\Http\Controllers\TraceController::class,'label'])->whereNumber('id');
    Route::post('/deliveries/print/confirm',[DeliveryPrintController::class,'confirm']);
    Route::post('/orders/{id}/dispatch',[FulfillmentController::class,'dispatch'])->whereNumber('id');
    Route::get('/supplier/batches/{id}/document',[Supplier::class,'document'])->whereNumber('id');
    Route::post('/orders/{id}/batches',[Supplier::class,'batch'])->whereNumber('id');
    Route::post('/orders/{id}/batches/{batch}/remove',[Supplier::class,'removeBatch'])->whereNumber(['id','batch']);
    Route::post('/orders/{id}/deliver',[FulfillmentController::class,'deliver'])->whereNumber('id');
    Route::post('/orders/{id}/pod',[FulfillmentController::class,'uploadPod'])->whereNumber('id');
});
Route::middleware(['auth','role:admin,finance'])->prefix('admin')->group(function () {
    Route::get('/inventory',[\App\Http\Controllers\InventoryController::class,'index']);
    Route::get('/inventory/export',[\App\Http\Controllers\InventoryController::class,'export']);
    Route::get('/finance',[\App\Http\Controllers\FinanceController::class,'index']);
    Route::get('/finance/export',[\App\Http\Controllers\FinanceController::class,'export']);
    Route::get('/finance/suppliers/{id}/export',[\App\Http\Controllers\FinanceController::class,'supplierExport'])->whereNumber('id');
    Route::post('/supplier-payments',[\App\Http\Controllers\FinanceController::class,'storePayment']);
    Route::post('/supplier-payments/{id}/void',[\App\Http\Controllers\FinanceController::class,'voidPayment'])->whereNumber('id');
    Route::post('/expenses',[\App\Http\Controllers\FinanceController::class,'storeExpense']);
    Route::post('/expenses/{id}/void',[\App\Http\Controllers\FinanceController::class,'voidExpense'])->whereNumber('id');
    Route::get('/accounts',[Accounts::class,'index']);
    Route::post('/payment-proofs/{id}/approve',[\App\Http\Controllers\PaymentProofController::class,'approve'])->whereNumber('id');
    Route::post('/payment-proofs/{id}/reject',[\App\Http\Controllers\PaymentProofController::class,'reject'])->whereNumber('id');
    Route::get('/returns',[\App\Http\Controllers\ReturnOrderController::class,'index']);
    Route::post('/returns',[\App\Http\Controllers\ReturnOrderController::class,'store']);
    Route::post('/returns/{id}/void',[\App\Http\Controllers\ReturnOrderController::class,'void'])->whereNumber('id');
    Route::post('/receipts/{id}/void',[Accounts::class,'voidReceipt'])->whereNumber('id');
    Route::post('/statements/{subject}/confirm',[Statements::class,'confirm'])->where('subject','(?:unit|entity)-[0-9]+');
    Route::post('/statements/{id}/reopen',[Statements::class,'reopen'])->whereNumber('id');
    Route::post('/statements/{id}/invoice',[Statements::class,'invoice'])->whereNumber('id');
    Route::post('/receipts',[Accounts::class,'store']);
    Route::post('/orders/{id}/lines/{line}/legacy-price',[FulfillmentController::class,'priceLegacyLine'])->whereNumber(['id','line']);
    Route::post('/invoices',[InvoiceController::class,'upload']);
});
Route::middleware(['auth','role:admin,finance,unit_finance'])->prefix('admin')->group(function () {
    Route::get('/statements/{subject}',[Statements::class,'show'])->where('subject','(?:unit|entity)-[0-9]+');
    Route::get('/statements/{subject}/export',[Statements::class,'export'])->where('subject','(?:unit|entity)-[0-9]+');
    Route::get('/statements/{id}/invoice',[Statements::class,'download'])->whereNumber('id');
});

Route::match(['get','post'], '/install', \App\Http\Controllers\InstallController::class)
    ->middleware(['guest','throttle:10,1']);
