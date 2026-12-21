<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MonthlyLedger
{
    public static function report(string $period): array
    {
        $start = Carbon::createFromFormat('!Y-m', $period);
        $rows = [];
        foreach (['unit' => 'units', 'entity' => 'billing_entities'] as $kind => $table) {
            foreach (DB::table($table)->orderBy('name')->get(['id','name']) as $item) {
                $rows[$kind.'-'.$item->id] = [
                    'name' => $item->name, 'merged' => $kind === 'entity',
                    'due' => 0, 'paid' => 0, 'pending' => [],
                ];
            }
        }
        $lines = DB::table('orders as o')->join('order_lines as l','l.order_id','=','o.id')
            ->where('o.delivery_date','>=',$start->toDateString())
            ->where('o.delivery_date','<',$start->copy()->addMonth()->toDateString())
            ->where('o.status','delivered')->where('l.requested','>',0)
            ->select('o.unit_id','o.billing_entity_id','o.id','l.price_cents','l.actual')->cursor();
        foreach ($lines as $line) {
            $key = $line->billing_entity_id ? 'entity-'.$line->billing_entity_id : 'unit-'.$line->unit_id;
            $amount = Billing::line($line->price_cents, $line->actual);
            if ($amount === null) {
                $rows[$key]['pending'][$line->id] = true;
            } else {
                $rows[$key]['due'] += $amount;
            }
        }
        $returns = DB::table('return_orders')
            ->where('occurred_on', '>=', $start->toDateString())
            ->where('occurred_on', '<', $start->copy()->addMonth()->toDateString())
            ->whereNull('voided_at')
            ->select('unit_id', 'billing_entity_id', 'amount_cents')
            ->cursor();
        foreach ($returns as $ret) {
            $key = $ret->billing_entity_id ? 'entity-'.$ret->billing_entity_id : 'unit-'.$ret->unit_id;
            if (isset($rows[$key])) {
                $rows[$key]['due'] -= (int) $ret->amount_cents;
            }
        }
        $payments = DB::table('receipts as r')->leftJoin('statements as s','s.id','=','r.statement_id')
            ->where('r.period',$period)->whereNull('r.voided_at')
            ->select('s.subject','r.unit_id','r.amount_cents','r.write_off_cents')->cursor();
        foreach ($payments as $payment) {
            $key = $payment->subject ?? 'unit-'.$payment->unit_id;
            $rows[$key]['paid'] += (int) $payment->amount_cents + (int) ($payment->write_off_cents ?? 0);
        }
        $totals = ['due'=>0,'paid'=>0,'open'=>0,'over'=>0,'pending'=>0];
        foreach ($rows as $row) {
            $totals['due'] += $row['due'];
            $totals['paid'] += $row['paid'];
            $totals['pending'] += count($row['pending']);
            if (!$row['pending']) {
                $totals['open'] += max(0, $row['due'] - $row['paid']);
                $totals['over'] += max(0, $row['paid'] - $row['due']);
            }
        }
        return compact('rows','totals');
    }
}
