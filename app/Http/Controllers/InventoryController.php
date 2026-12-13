<?php

namespace App\Http\Controllers;

use App\Services\Billing;
use App\Services\Inventory;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InventoryController
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'month'=>'nullable|date_format:Y-m','product'=>'nullable|integer|exists:products,id',
        ]);
        $month = $data['month'] ?? now()->format('Y-m');
        $start = Carbon::createFromFormat('!Y-m',$month);
        $end = $start->copy()->addMonth();
        $selected = $data['product'] ?? null;
        $products = DB::table('products')->orderBy('name')->get();
        $suppliers = DB::table('upstream_suppliers')->where('active',true)->orderBy('name')->get();
        $latest = DB::table('stock_movements')->selectRaw('MAX(id)')->groupBy('product_id');
        $stock = DB::table('stock_movements')->whereIn('id',$latest)
            ->when($selected,fn($q)=>$q->where('product_id',$selected))->get()->keyBy('product_id');
        $history = DB::table('stock_movements as m')
            ->where('m.created_at','>=',$start)->where('m.created_at','<',$end)
            ->when($selected,fn($q)=>$q->where('m.product_id',$selected))
            ->join('products as p','p.id','=','m.product_id')->join('users as u','u.id','=','m.user_id')
            ->leftJoin('upstream_suppliers as s','s.id','=','m.supplier_id')
            ->leftJoin('order_lines as l','l.id','=','m.order_line_id')->leftJoin('orders as o','o.id','=','l.order_id')
            ->select('m.*','p.name','p.spec','p.measure','u.name as actor','s.name as supplier','o.number','l.order_id')
            ->latest('m.id')->paginate(25)->withQueryString();

        $sales = DB::table('orders as o')->join('order_lines as l','o.id','=','l.order_id')
            ->where('o.status','delivered')->where('l.actual','>',0)
            ->where('o.delivery_date','>=',$start->toDateString())->where('o.delivery_date','<',$end->toDateString())
            ->when($selected,fn($q)=>$q->where('l.product_id',$selected))
            ->select('l.price_cents','l.actual','l.cost_cents')->cursor();
        $revenue = $cost = $missing = 0;
        foreach ($sales as $line) {
            if ($line->cost_cents === null || $line->price_cents === null) {
                $missing++;
                continue;
            }
            $revenue += Billing::line($line->price_cents,$line->actual);
            $cost += $line->cost_cents;
        }
        return view('portal',compact('products','suppliers','stock','history','revenue','cost','missing','month','selected')
            + ['page'=>'inventory']);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'token'=>'required|uuid','kind'=>['required',Rule::in(array_keys(Inventory::MANUAL))],
            'product_id'=>'required|integer|exists:products,id',
            'quantity'=>['required','numeric','min:0.01','regex:/^\d{1,6}(\.\d{1,2})?$/D'],
            'unit_cost'=>['required_if:kind,purchase,opening,gain','nullable','numeric','min:0','regex:/^\d{1,6}(\.\d{1,2})?$/D'],
            'supplier_id'=>'required_if:kind,purchase,return|nullable|integer|exists:upstream_suppliers,id',
            'note'=>'required_if:kind,loss,return,short,gain|nullable|string|max:200',
        ]);
        Inventory::record($data,$request->user()->id);
        return redirect('/admin/inventory?product='.$data['product_id'])->with('message','库存流水已登记。');
    }
}
