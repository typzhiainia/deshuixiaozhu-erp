<?php

namespace App\Http\Controllers;

use App\Services\Billing;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PurchaseStatisticsController
{
    public function index(Request $request)
    {
        $data = $request->validate(['period' => 'nullable|date_format:Y-m', 'unit_id' => 'nullable|exists:units,id']);
        $period = $data['period'] ?? now()->format('Y-m');
        $unitId = $data['unit_id'] ?? null;
        $month = Carbon::createFromFormat('!Y-m', $period);
        $months = [];
        for ($offset = 5; $offset >= 0; $offset--) {
            $months[$month->copy()->subMonths($offset)->format('Y-m')] = 0;
        }

        $lines = DB::table('orders as o')->join('order_lines as l', 'l.order_id', '=', 'o.id')
            ->where('o.status', 'delivered')
            ->where('o.delivery_date', '>=', $month->copy()->subMonths(5)->toDateString())
            ->where('o.delivery_date', '<', $month->copy()->addMonth()->toDateString())
            ->when($unitId !== null, fn ($query) => $query->where('o.unit_id', $unitId))
            ->where('l.requested', '>', 0)
            ->select('o.id', 'o.delivery_date', 'o.unit_id', 'o.unit_name', 'l.product_id', 'l.actual', 'l.price_cents')
            ->cursor();

        $products = [];
        $byUnit = [];
        $unknownByMonth = [];
        foreach ($lines as $line) {
            $lineMonth = substr($line->delivery_date, 0, 7);
            $amount = Billing::line($line->price_cents, $line->actual);
            $months[$lineMonth] += $amount ?? 0;
            if ($amount === null) {
                $unknownByMonth[$lineMonth][$line->id] = true;
            }
            if ($lineMonth !== $period) {
                continue;
            }

            $summary = $byUnit[$line->unit_id] ?? [
                'name' => $line->unit_name, 'orders' => [], 'unpriced' => [], 'amount' => 0,
            ];
            $summary['orders'][$line->id] = true;
            $summary['amount'] += $amount ?? 0;
            if ($amount === null) {
                $summary['unpriced'][$line->id] = true;
            }
            $byUnit[$line->unit_id] = $summary;
            if ($line->actual > 0) {
                $products[$line->product_id] = true;
            }
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('return_orders')) {
            $returns = DB::table('return_orders as r')
                ->join('units as u', 'u.id', '=', 'r.unit_id')
                ->whereNull('r.voided_at')
                ->where('r.occurred_on', '>=', $month->copy()->subMonths(5)->toDateString())
                ->where('r.occurred_on', '<', $month->copy()->addMonth()->toDateString())
                ->when($unitId !== null, fn ($query) => $query->where('r.unit_id', $unitId))
                ->select('r.occurred_on', 'r.unit_id', 'u.name as unit_name', 'r.amount_cents')
                ->cursor();
            foreach ($returns as $ret) {
                $rMonth = substr((string) $ret->occurred_on, 0, 7);
                if (isset($months[$rMonth])) {
                    $months[$rMonth] -= (int) $ret->amount_cents;
                }
                if ($rMonth !== $period) {
                    continue;
                }
                $summary = $byUnit[$ret->unit_id] ?? [
                    'name' => $ret->unit_name, 'orders' => [], 'unpriced' => [], 'amount' => 0,
                ];
                $summary['amount'] -= (int) $ret->amount_cents;
                $byUnit[$ret->unit_id] = $summary;
            }
        }

        uasort($byUnit, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        $orderCount = array_sum(array_map(fn ($unit) => count($unit['orders']), $byUnit));
        $productCount = count($products);
        $units = DB::table('units')->orderBy('name')->get(['id', 'name']);
        $scale = max(1, max($months));

        return view('portal', compact('period', 'unitId', 'months', 'byUnit', 'unknownByMonth', 'orderCount', 'productCount', 'units', 'scale')
            + ['page' => 'statistics']);
    }
}
