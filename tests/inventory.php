<?php

use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\FulfillmentController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// Reuse the isolated migrated database and the pre-inventory deliveries.
require __DIR__.'/orders.php';

$inventory = new InventoryController();
$inventoryView = fn($month) => $inventory->index(orderRequest($admin,['month'=>$month]))->getData();
checkOrder($inventoryView('2026-12')['missing']===2, 'Historical profit was inflated');
Carbon::setTestNow('2027-01-01 09:00:00');
DB::table('upstream_suppliers')->insert(['name'=>'供货商','category'=>'米']);
function movement($kind,$qty,$price=null,$product=1) {
    global $admin,$inventory;
    $request = orderRequest($admin,[
        'kind'=>$kind,'product_id'=>$product,'unit_cost'=>$price,'quantity'=>$qty,'supplier_id'=>1,
        'token'=>(string) Str::uuid(),'note'=>'库存回归',
    ]);
    $inventory->store($request);
    $inventory->store($request);
}
function expectInventoryFailure(callable $fn,string $key) {
    try {
        $fn();
        throw new RuntimeException("Expected rejection: ".$key);
    } catch (ValidationException $e) {
        checkOrder(isset($e->errors()[$key]),'Unexpected validation error '.$e->getMessage());
    }
}
movement('opening','10','2');
movement('purchase','10','4');
checkOrder(DB::table('stock_movements')->count()===2,'Duplicate receipt');
expectInventoryFailure(fn()=>movement('opening','10','2'),'kind');
movement('loss','1');
movement('return','2');
movement('short','1');
movement('gain','1','3');
$balance = fn()=>DB::table('stock_movements')->where('product_id',1)->latest('id')->first();
checkOrder($balance()->balance===1700 && $balance()->balance_cents===5100,'Weighted stock valuation');
expectInventoryFailure(fn()=>movement('loss','18'),'quantity');
movement('opening','1','1',2);
$token = (string) Str::uuid();
(new OrderController())->submit(orderRequest($buyer,['token'=>$token,'delivery_date'=>'2027-01-02','items'=>[1=>'5',2=>'2']]));
$order = DB::table('orders')->where('submit_token',$token)->sole();
$lines = DB::table('order_lines')->where('order_id',$order->id)->pluck('id','product_id');
$deliver = fn($v,$one,$two)=>(new FulfillmentController())->deliver(orderRequest($admin,[
    'version'=>$v,'items'=>[$lines[1]=>$one,$lines[2]=>$two],
    'shortages'=>[$lines[1]=>'close',$lines[2]=>'close'],'reason'=>'实送复核',
]),$order->id);
expectInventoryFailure(fn()=>$deliver(1,'5','2'),'quantity');
checkOrder($balance()->balance===1700 && DB::table('orders')->find($order->id)->status==='submitted','Partial deduction');
$deliver(1,'5','1');
expectInventoryFailure(fn()=>$deliver(1,'5','1'),'reason');
movement('purchase','12','5');
$deliver(2,'3','1');
checkOrder($balance()->balance===2600 && $balance()->balance_cents===10200,'Cost reversal mismatch');
$report = $inventoryView('2027-01');
checkOrder($report['revenue']===2030 && $report['cost']===1000 && !$report['missing'],'Gross profit mismatch');
$report['errors'] = new Illuminate\Support\ViewErrorBag();
checkOrder(str_contains(view('inventory',$report)->render(),'¥10.30'),'Gross profit not rendered');
movement('loss','26');
checkOrder($balance()->balance_cents===0,'Residual rounding cost');
echo "Inventory OK\n";
