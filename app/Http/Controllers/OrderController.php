<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use App\Services\OrderRecords;
use App\Services\Quantity;
use App\Services\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderController
{
    public function submit(Request $request)
    {
        $data=$request->validate(['delivery_date'=>'required|date_format:Y-m-d','token'=>'required|uuid','note'=>'nullable|string|max:500','site_id'=>'nullable|integer']);
        $items=array_filter(Quantity::fromRequest($request));
        $user=$request->user();
        $id=DB::transaction(function () use ($data,$items,$user) {
            $unit=DB::table('units')->lockForUpdate()->find($user->unit_id);
            abort_unless($unit,403);
            $prior=DB::table('orders')->where(['unit_id'=>$unit->id,'submit_token'=>$data['token']])->first();
            if ($prior) return $prior->id;
            $day=$data['delivery_date'];
            if ($day<Schedule::firstDay() || $day>now()->addDays(60)->toDateString()) {
                throw ValidationException::withMessages(['delivery_date'=>'请选择可订范围内的送货日期。']);
            }
            $site=null;
            if (!empty($data['site_id'])) {
                $site=DB::table('delivery_sites')->where('unit_id',$unit->id)->where('active',true)->find($data['site_id']);
                if (!$site) throw ValidationException::withMessages(['site_id'=>'请选择本单位启用的收货点。']);
            }
            if ($unit->billing_entity_id) DB::table('billing_entities')->lockForUpdate()->find($unit->billing_entity_id);
            $subject=$unit->billing_entity_id ? 'entity-'.$unit->billing_entity_id : 'unit-'.$unit->id;
            if (DB::table('statements')->where(['subject'=>$subject,'period'=>substr($day,0,7)])->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['delivery_date'=>'该送货月份已确认对账，请选择其他日期或联系配送方。']);
            }
            $prices=DB::table('contract_prices')->where('unit_id',$unit->id)->whereIn('product_id',array_keys($items))
                ->where('effective_on','<=',$day)->orderByDesc('effective_on')->get()->unique('product_id')->keyBy('product_id');
            $products=DB::table('products')->whereIn('id',array_keys($items))->where('active',true)->get();
            if (!$items || $products->count()!==count($items)) {
                throw ValidationException::withMessages(['items'=>'请至少选择一种可订商品，下架商品需清除。']);
            }
            if ($products->contains(fn($product) => $product->price_cents === null && !$prices->has($product->id))) {
                throw ValidationException::withMessages(['items'=>'部分商品暂不可订，请刷新商品目录后重新选择。']);
            }
            $number='CG'.now()->format('ymd').strtoupper(Str::random(12));
            $id=DB::table('orders')->insertGetId([
                'unit_id'=>$unit->id,'user_id'=>$user->id,'submit_token'=>$data['token'],
                'number'=>$number,
                'delivery_date'=>$day,'cutoff_at'=>Schedule::cutoff($day)->toDateTimeString(),
                'unit_name'=>$unit->name,'contact'=>$site->contact??$unit->contact,'phone'=>$site->phone??$unit->phone,
                'address'=>$site->address??$unit->address,'delivery_site_name'=>$site->name??null,
                'billing_entity_id'=>$unit->billing_entity_id,
                'note'=>$data['note']??'','created_at'=>now(),'updated_at'=>now(),
            ]);
            foreach ($products as $p) {
                DB::table('order_lines')->insert(['order_id'=>$id,'product_id'=>$p->id,'name'=>$p->name,
                    'price_cents'=>$prices->get($p->id)->price_cents??$p->price_cents,'trace_required'=>$p->trace_required,'spec'=>$p->spec,'measure'=>$p->measure,'requested'=>$items[$p->id]]);
            }
            OperationLog::record($user->id, '提交订货单', $number, [
                '送货日期'=>$day, '商品数量（百分之一计量单位）'=>$items,
            ]);
            return $id;
        },3);
        return redirect('/orders/'.$id)->with('message','订货单已提交。');
    }

    public function orders(Request $request)
    {
        $data = $request->validate(['status' => 'nullable|in:submitted,dispatching,delivered,cancelled']);
        $selectedStatus = $data['status'] ?? null;
        $orders = OrderRecords::filterProgress(OrderRecords::visibleTo($request->user()), $selectedStatus)
            ->latest('id')->paginate(20)->withQueryString();

        return view('portal',compact('orders', 'selectedStatus')+['page'=>'orders']);
    }

    public function detail(Request $request,int $id)
    {
        $order=OrderRecords::findFor($request->user(),$id);
        $lines=DB::table('order_lines')->where('order_id',$id)->orderBy('id')->get();
        $invoices=$request->user()->canReadInvoices() ? DB::table('invoices')->join('invoice_orders','invoice_orders.invoice_id','=','invoices.id')
            ->where('invoice_orders.order_id',$id)->where('invoices.unit_id',$order->unit_id)->get(['invoices.*']) : collect();
        $statementInvoice = $request->user()->canReadInvoices() && $order->statement_id
            ? DB::table('statements')->whereId($order->statement_id)->whereNotNull('invoice_path')->first(['id','invoice_number']) : null;
        $drivers=$request->user()->role === 'admin' ? DB::table('users')->where('role','driver')->where('active',true)->orderBy('name')->get(['id','name']) : collect();
        $batches=$request->user()->canFulfill()
            ? DB::table('delivery_batches')->whereIn('order_line_id',$lines->pluck('id'))->orderBy('id')->get()
            : collect();
        $visible = OrderRecords::visibleTo($request->user());
        $sourceOrder = $order->source_order_id ? (clone $visible)->find($order->source_order_id) : null;
        $supplementOrder = $visible->where('source_order_id',$id)->first();
        return view('portal',compact('sourceOrder','supplementOrder','order','lines','invoices','batches','drivers','statementInvoice')+['page'=>'detail']);
    }

    public function change(Request $request,int $id) { return $this->revise($request,$id,false); }

    public function cancel(Request $request,int $id) { return $this->revise($request,$id,true); }

    private function revise(Request $request,int $id,bool $cancel)
    {
        $data=$request->validate(['version'=>'required|integer|min:1','note'=>'nullable|string|max:500']);
        $items=$cancel?[]:Quantity::fromRequest($request);
        DB::transaction(function () use ($request,$id,$cancel,$data,$items) {
            $order=OrderRecords::findFor($request->user(),$id,true);
            OrderRecords::requireSubmittedVersion($order,$data['version']);
            if ($order->source_order_id) {
                throw ValidationException::withMessages(['order' => '补送数量由原单的实送差额生成，请联系配送方调整。']);
            }
            if ($order->dispatched_at) {
                throw ValidationException::withMessages(['order' => '订单已进入配送，请联系配送方处理。']);
            }
            Schedule::requireOpen($order->cutoff_at);
            $changes = ['原版本'=>$order->version, '新版本'=>$order->version + 1];
            if (!$cancel) {
                $lines=DB::table('order_lines')->where('order_id',$id)->get();
                if (array_diff(array_keys($items), $lines->pluck('id')->all())) {
                    throw ValidationException::withMessages(['items'=>'商品与当前订单不符，请刷新后重试。']);
                }
                $changes['备注变更'] = $order->note !== ($data['note'] ?? '');
                $total=$lines->sum(fn($line)=>$items[$line->id]??$line->requested);
                if (!$total) throw ValidationException::withMessages(['items'=>'请保留至少一种商品，或使用撤单。']);
                foreach ($lines as $line) {
                    $next = $items[$line->id] ?? $line->requested;
                    if ($next === (int) $line->requested) continue;
                    $changes['数量（百分之一计量单位）'][] = [
                        '商品ID'=>$line->product_id, '原数量'=>$line->requested, '新数量'=>$next,
                    ];
                    DB::table('order_lines')->where('id',$line->id)->update(['requested'=>$next]);
                }
            }
            DB::table('orders')->whereId($id)->update(['status'=>$cancel?'cancelled':'submitted','version'=>$order->version+1,
                'updated_at'=>now(),'note'=>$cancel?$order->note:($data['note']??'')]);
            OperationLog::record($request->user()->id, $cancel ? '撤销订货单' : '修改订货单', $order->number, $changes);
        },3);
        return redirect('/orders/'.$id)->with('message',$cancel?'订货单已撤销。':'订货数量已更新。');
    }
}
