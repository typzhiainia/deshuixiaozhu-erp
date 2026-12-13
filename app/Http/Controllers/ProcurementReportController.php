<?php

namespace App\Http\Controllers;

use App\Services\Billing;
use App\Services\Schedule;
use App\Services\Workbook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProcurementReportController
{
    public function summary(Request $request)
    {
        [$day,$orders,$summary,$lines]=$this->summaryData($request);
        $amount = $lines->sum(fn ($line) => Billing::line($line->price_cents, $line->requested) ?? 0);
        $unpriced = $lines->whereNull('price_cents')->count();
        return view('portal',compact('day','orders','summary','amount','unpriced')+['page'=>'summary']);
    }

    public function export(Request $request)
    {
        [$day,$orders,$summary,$lines]=$this->summaryData($request);
        $details=$lines->groupBy('order_id');
        $totals=[['商品','规格','单位','采购数量']];
        foreach ($summary as $r) $totals[]=[$r->name,$r->spec,$r->measure,$r->total/100];
        $items=[['订单号','单位','商品','规格','计量单位','订购数量','实送数量','单价（元）','订购金额（元）','实送金额（元）','备注']];
        foreach ($orders as $o) {
            foreach ($details->get($o->id,[]) as $r) {
                $items[]=[$o->number,$o->unit_name,$r->name,$r->spec,$r->measure,$r->requested/100,
                    $r->actual===null?'':$r->actual/100,
                    $r->price_cents===null?'':$r->price_cents/100,
                    $r->price_cents===null?'':Billing::line($r->price_cents,$r->requested)/100,
                    $r->actual===null || $r->price_cents===null?'':Billing::line($r->price_cents,$r->actual)/100,
                    $o->note];
            }
        }
        return response()->download(Workbook::make(['采购总表'=>$totals,'单位明细'=>$items]),'采购清单-'.$day.'.xlsx',
            ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    private function summaryData(Request $request): array
    {
        $request->validate(['day'=>'nullable|date_format:Y-m-d']);
        $day=$request->query('day')?:Schedule::firstDay();
        $orders=DB::table('orders')->where('delivery_date',$day)->where('status','!=','cancelled')->orderBy('unit_name')->orderBy('id')->get();
        $rows=DB::table('order_lines')->whereIn('order_id',$orders->pluck('id'))->where('requested','>',0)->orderBy('name')->get();
        $summary=$rows->groupBy(fn($r)=>json_encode([$r->product_id,$r->name,$r->spec,$r->measure]))->map(function ($lines) {
            $line=clone $lines->first();
            $line->total=$lines->sum('requested');
            return $line;
        })->values();
        return [$day,$orders,$summary,$rows];
    }
}
