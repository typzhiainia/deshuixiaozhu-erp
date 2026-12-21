<?php


use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Http\Controllers\Accounts;
use App\Http\Controllers\Statements;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'ledger_test','database.connections.ledger_test'=>[
    'driver'=>'sqlite','database'=>':memory:',
]]);
DB::unprepared(<<<'SQL'
CREATE TABLE units (id INTEGER, name TEXT);
CREATE TABLE billing_entities (id INTEGER, name TEXT);
CREATE TABLE orders (id INTEGER, unit_id INTEGER, billing_entity_id INTEGER, delivery_date TEXT, status TEXT);
CREATE TABLE order_lines (order_id INTEGER, price_cents INTEGER, requested INTEGER, actual INTEGER);
CREATE TABLE statements (id INTEGER, name TEXT, subject TEXT, period TEXT, snapshot TEXT, amount_cents INTEGER);
CREATE TABLE receipts (id INTEGER, unit_id INTEGER, statement_id INTEGER, period TEXT, amount_cents INTEGER, write_off_cents INTEGER DEFAULT 0, voided_at TEXT, created_at TEXT, note TEXT);
CREATE TABLE return_orders (id INTEGER, unit_id INTEGER, billing_entity_id INTEGER, occurred_on TEXT, amount_cents INTEGER, voided_at TEXT);
INSERT INTO units VALUES (1,'甲'),(2,'乙');
INSERT INTO billing_entities VALUES (1,'集团');
INSERT INTO orders VALUES (1,1,NULL,'2026-12-01','delivered'),(2,1,1,'2026-12-31','delivered'),
(3,2,NULL,'2026-12-15','delivered'),(4,1,NULL,'2027-01-01','delivered'),(5,1,NULL,'2026-12-01','cancelled');
INSERT INTO order_lines VALUES (1,201,200,150),(2,500,100,100),(3,NULL,100,100),(3,NULL,200,200),(4,800,100,100),(5,900,100,100);
INSERT INTO statements VALUES (1,'甲','unit-1','2026-12','[]',302),(2,'集团','entity-1','2026-12','[]',500);
INSERT INTO receipts VALUES (1,1,NULL,'2026-12',100,0,NULL,'',''),(2,NULL,1,'2026-12',250,0,NULL,'',''),
(3,NULL,2,'2026-12',300,0,NULL,'',''),(4,NULL,2,'2026-12',300,0,'void','',''),(5,1,NULL,'2026-11',100,0,NULL,'','');
SQL);
$request = Request::create('/admin/accounts?period=2026-12');
$request->setUserResolver(fn () => new \App\Models\User(['role' => 'admin']));
$data = (new Accounts)->index($request)->getData();
if ($data['ledger']['totals'] !== ['due'=>802,'paid'=>650,'open'=>200,'over'=>48,'pending'=>1]) {
    throw new RuntimeException(json_encode($data['ledger']));
}
foreach (['unit-1'=>350,'entity-1'=>300] as $subject=>$expected) {
    $view = (new Statements)->show($request,$subject);
    if ($view['paid'] !== $expected) throw new RuntimeException($subject);
}
// Console rendering skips Laravel's ShareErrorsFromSession middleware.
$data['errors'] ??= new \Illuminate\Support\ViewErrorBag();
$html = view('accounts',$data)->render();
$text = strip_tags($html);
foreach (['¥8.02','超收 ¥0.48','合并对账单','待核算','集团 · 对账单','已作废'] as $label) {
    if (!str_contains($text,$label)) throw new RuntimeException($label);
}
echo "Ledger OK\n";
