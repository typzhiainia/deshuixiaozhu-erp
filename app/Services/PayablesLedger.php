<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PayablesLedger
{
    public const PAYMENT_METHODS = ['银行转账', '微信/支付宝', '现金', '承兑/其他'];

    public const EXPENSE_CATEGORIES = [
        '物流运输与快递费',
        '仓库房租与水电',
        '仓储分拣人工',
        '包装耗材',
        '平台与办公杂费',
        '其他经营费用',
    ];

    public static function expenseCategories(): array
    {
        return SystemSettings::get('expense_categories') ?: self::EXPENSE_CATEGORIES;
    }

    public static function monthlyPayables(string $period): array
    {
        $start = Carbon::createFromFormat('!Y-m', $period);
        $end = $start->copy()->addMonth();

        $rows = [];
        foreach (DB::table('upstream_suppliers')->orderBy('name')->get(['id', 'name', 'category', 'active']) as $s) {
            $rows[(int) $s->id] = [
                'id' => (int) $s->id,
                'name' => $s->name,
                'category' => $s->category,
                'active' => (bool) $s->active,
                'purchased' => 0,
                'returned' => 0,
                'due' => 0,
                'paid' => 0,
            ];
        }

        $movements = DB::table('stock_movements')
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->whereNotNull('supplier_id')
            ->whereIn('kind', ['purchase', 'return'])
            ->select('supplier_id', 'kind', 'value_cents')
            ->cursor();
        foreach ($movements as $m) {
            $sid = (int) $m->supplier_id;
            if (!isset($rows[$sid])) continue;
            if ($m->kind === 'purchase') {
                $rows[$sid]['purchased'] += (int) $m->value_cents;
            } else {
                $rows[$sid]['returned'] += -(int) $m->value_cents;
            }
            $rows[$sid]['due'] = $rows[$sid]['purchased'] - $rows[$sid]['returned'];
        }

        $payments = DB::table('supplier_payments')
            ->where('period', $period)->whereNull('voided_at')
            ->select('supplier_id', 'amount_cents')->cursor();
        foreach ($payments as $p) {
            $sid = (int) $p->supplier_id;
            if (isset($rows[$sid])) {
                $rows[$sid]['paid'] += (int) $p->amount_cents;
            }
        }

        $totals = ['purchased' => 0, 'returned' => 0, 'due' => 0, 'paid' => 0, 'open' => 0, 'over' => 0];
        foreach ($rows as $row) {
            $totals['purchased'] += $row['purchased'];
            $totals['returned'] += $row['returned'];
            $totals['due'] += $row['due'];
            $totals['paid'] += $row['paid'];
            $totals['open'] += max(0, $row['due'] - $row['paid']);
            $totals['over'] += max(0, $row['paid'] - $row['due']);
        }

        return compact('rows', 'totals');
    }

    public static function supplierStatement(int $supplierId, string $period): ?array
    {
        $supplier = DB::table('upstream_suppliers')->find($supplierId);
        if (!$supplier) {
            return null;
        }
        $start = Carbon::createFromFormat('!Y-m', $period);
        $end = $start->copy()->addMonth();

        // Prior net balance before $start
        $priorDue = (int) DB::table('stock_movements')
            ->where('supplier_id', $supplierId)
            ->whereIn('kind', ['purchase', 'return'])
            ->where('created_at', '<', $start)
            ->sum('value_cents');
        $priorPaid = (int) DB::table('supplier_payments')
            ->where('supplier_id', $supplierId)
            ->whereNull('voided_at')
            ->where('period', '<', $period)
            ->sum('amount_cents');
        $openingCents = $priorDue - $priorPaid;

        $movements = DB::table('stock_movements as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.supplier_id', $supplierId)
            ->whereIn('m.kind', ['purchase', 'return'])
            ->where('m.created_at', '>=', $start)
            ->where('m.created_at', '<', $end)
            ->orderBy('m.created_at')
            ->orderBy('m.id')
            ->get(['m.id', 'm.kind', 'm.quantity', 'm.unit_cost_cents', 'm.value_cents', 'm.note', 'm.created_at', 'p.sku', 'p.name', 'p.spec', 'p.measure', 'u.name as actor']);

        $purchased = $returned = 0;
        foreach ($movements as $m) {
            if ($m->kind === 'purchase') {
                $purchased += (int) $m->value_cents;
            } else {
                $returned += -(int) $m->value_cents;
            }
        }
        $periodDue = $purchased - $returned;

        $payments = DB::table('supplier_payments as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.supplier_id', $supplierId)
            ->where('p.period', $period)
            ->orderBy('p.paid_on')
            ->orderBy('p.id')
            ->get(['p.*', 'u.name as actor']);

        $periodPaid = (int) $payments->whereNull('voided_at')->sum('amount_cents');
        $closingCents = $openingCents + $periodDue - $periodPaid;

        return [
            'supplier' => $supplier,
            'period' => $period,
            'opening_cents' => $openingCents,
            'purchased_cents' => $purchased,
            'returned_cents' => $returned,
            'due_cents' => $periodDue,
            'paid_cents' => $periodPaid,
            'closing_cents' => $closingCents,
            'movements' => $movements,
            'payments' => $payments,
        ];
    }

    public static function monthlyExpenses(string $period): array
    {
        $start = Carbon::createFromFormat('!Y-m', $period);
        $end = $start->copy()->addMonth();

        $byCategory = array_fill_keys(self::expenseCategories(), 0);
        $total = 0;
        $count = 0;

        $records = DB::table('expenses')
            ->where('occurred_on', '>=', $start->toDateString())
            ->where('occurred_on', '<', $end->toDateString())
            ->whereNull('voided_at')
            ->select('category', 'amount_cents')
            ->cursor();
        foreach ($records as $item) {
            $amt = (int) $item->amount_cents;
            $byCategory[$item->category] = ($byCategory[$item->category] ?? 0) + $amt;
            $total += $amt;
            $count++;
        }

        return ['byCategory' => $byCategory, 'total_cents' => $total, 'count' => $count];
    }

    public static function aging(?string $asOfDate = null): array
    {
        $asOf = Carbon::parse($asOfDate ?? today()->toDateString())->startOfDay();

        // 1. 下游应收账龄（按结算主体或独立单位）
        $arMeta = [];
        $arDue = [];
        $arPaid = [];
        $arPending = [];
        foreach (['unit' => 'units', 'entity' => 'billing_entities'] as $kind => $table) {
            foreach (DB::table($table)->orderBy('name')->get(['id', 'name']) as $item) {
                $key = $kind.'-'.$item->id;
                $arMeta[$key] = ['key' => $key, 'name' => $item->name, 'merged' => $kind === 'entity'];
                $arDue[$key] = [];
                $arPaid[$key] = [];
                $arPending[$key] = [];
            }
        }

        $arLines = DB::table('orders as o')->join('order_lines as l', 'l.order_id', '=', 'o.id')
            ->where('o.status', 'delivered')
            ->where('o.delivery_date', '<=', $asOf->toDateString())
            ->where('l.requested', '>', 0)
            ->select('o.id', 'l.id as line_id', 'o.unit_id', 'o.billing_entity_id', 'o.delivery_date', 'l.price_cents', 'l.actual')
            ->cursor();
        foreach ($arLines as $line) {
            $key = $line->billing_entity_id ? 'entity-'.$line->billing_entity_id : 'unit-'.$line->unit_id;
            if (!isset($arMeta[$key])) continue;
            $amt = Billing::line($line->price_cents, $line->actual);
            if ($amt === null) {
                $arPending[$key][$line->line_id] = true;
                continue;
            }
            $period = substr($line->delivery_date, 0, 7);
            $arDue[$key][$period] = ($arDue[$key][$period] ?? 0) + $amt;
        }

        $arReturns = DB::table('return_orders')
            ->whereNull('voided_at')
            ->where('occurred_on', '<=', $asOf->toDateString())
            ->select('unit_id', 'billing_entity_id', 'occurred_on', 'amount_cents')
            ->cursor();
        foreach ($arReturns as $ret) {
            $key = $ret->billing_entity_id ? 'entity-'.$ret->billing_entity_id : 'unit-'.$ret->unit_id;
            if (!isset($arMeta[$key])) continue;
            $period = substr((string) $ret->occurred_on, 0, 7);
            $arDue[$key][$period] = ($arDue[$key][$period] ?? 0) - (int) $ret->amount_cents;
        }

        $arReceipts = DB::table('receipts as r')->leftJoin('statements as s', 's.id', '=', 'r.statement_id')
            ->whereNull('r.voided_at')
            ->where('r.created_at', '<', $asOf->copy()->addDay()->startOfDay()->format('Y-m-d H:i:s'))
            ->select('s.subject', 'r.unit_id', 'r.period', 'r.amount_cents', 'r.write_off_cents')
            ->cursor();
        foreach ($arReceipts as $r) {
            $key = $r->subject ?? 'unit-'.$r->unit_id;
            if (!isset($arMeta[$key])) continue;
            $arPaid[$key][$r->period] = ($arPaid[$key][$r->period] ?? 0) + (int) $r->amount_cents + (int) ($r->write_off_cents ?? 0);
        }

        $receivables = [];
        foreach ($arMeta as $key => $meta) {
            $buckets = self::bucketize($arDue[$key], $arPaid[$key], $asOf);
            $pendingCount = count($arPending[$key]);
            if ($buckets['total_due'] === 0 && $buckets['total_paid'] === 0 && $pendingCount === 0) {
                continue;
            }
            $receivables[] = $meta + $buckets + ['pending_orders' => $pendingCount];
        }
        usort($receivables, fn ($a, $b) => ($b['open'] <=> $a['open']) ?: ($b['d90_plus'] <=> $a['d90_plus']) ?: strcmp($a['name'], $b['name']));

        // 2. 上游应付账龄（按供应商）
        $apMeta = [];
        $apDue = [];
        $apPaid = [];
        foreach (DB::table('upstream_suppliers')->orderBy('name')->get(['id', 'name', 'category']) as $s) {
            $apMeta[$s->id] = ['id' => (int) $s->id, 'name' => $s->name, 'category' => $s->category];
            $apDue[$s->id] = [];
            $apPaid[$s->id] = [];
        }

        $apMovements = DB::table('stock_movements')
            ->whereIn('kind', ['purchase', 'return'])
            ->whereNotNull('supplier_id')
            ->where('created_at', '<', $asOf->copy()->addDay())
            ->select('supplier_id', 'value_cents', 'created_at')
            ->cursor();
        foreach ($apMovements as $m) {
            $sid = (int) $m->supplier_id;
            if (!isset($apMeta[$sid])) continue;
            $period = substr((string) $m->created_at, 0, 7);
            $apDue[$sid][$period] = ($apDue[$sid][$period] ?? 0) + (int) $m->value_cents;
        }

        $apPayments = DB::table('supplier_payments')->whereNull('voided_at')
            ->where('paid_on', '<=', $asOf->toDateString())
            ->select('supplier_id', 'period', 'amount_cents')->cursor();
        foreach ($apPayments as $p) {
            $sid = (int) $p->supplier_id;
            if (!isset($apMeta[$sid])) continue;
            $apPaid[$sid][$p->period] = ($apPaid[$sid][$p->period] ?? 0) + (int) $p->amount_cents;
        }

        $payables = [];
        foreach ($apMeta as $sid => $meta) {
            $buckets = self::bucketize($apDue[$sid], $apPaid[$sid], $asOf);
            if ($buckets['total_due'] === 0 && $buckets['total_paid'] === 0) {
                continue;
            }
            $payables[] = $meta + $buckets;
        }
        usort($payables, fn ($a, $b) => ($b['open'] <=> $a['open']) ?: ($b['d90_plus'] <=> $a['d90_plus']) ?: strcmp($a['name'], $b['name']));

        return [
            'as_of' => $asOf->toDateString(),
            'receivables' => ['rows' => $receivables, 'totals' => self::sumAging($receivables)],
            'payables' => ['rows' => $payables, 'totals' => self::sumAging($payables)],
        ];
    }

    /**
     * 仅核算单个结算主体（unit-{id} 或 entity-{id}）的跨期应收账龄，供代客下单风控快速调用。
     */
    public static function agingForSubject(string $subjectKey, string $asOfDate): array
    {
        $asOf = Carbon::createFromFormat('!Y-m-d', $asOfDate);
        [$kind, $rawId] = explode('-', $subjectKey, 2);
        $id = (int) $rawId;
        $isEntity = $kind === 'entity';

        $dueByPeriod = [];
        $paidByPeriod = [];

        $lines = DB::table('orders as o')
            ->join('order_lines as l', 'l.order_id', '=', 'o.id')
            ->where('o.status', 'delivered')
            ->where('o.delivery_date', '<=', $asOf->toDateString())
            ->where('l.requested', '>', 0)
            ->when($isEntity, fn ($q) => $q->where('o.billing_entity_id', $id), fn ($q) => $q->where('o.unit_id', $id)->whereNull('o.billing_entity_id'))
            ->select('o.delivery_date', 'l.price_cents', 'l.actual')
            ->cursor();
        foreach ($lines as $line) {
            $amt = Billing::line($line->price_cents, $line->actual);
            if ($amt === null) {
                continue;
            }
            $period = substr($line->delivery_date, 0, 7);
            $dueByPeriod[$period] = ($dueByPeriod[$period] ?? 0) + $amt;
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('return_orders')) {
            $returns = DB::table('return_orders')
                ->whereNull('voided_at')
                ->where('occurred_on', '<=', $asOf->toDateString())
                ->when($isEntity, fn ($q) => $q->where('billing_entity_id', $id), fn ($q) => $q->where('unit_id', $id)->whereNull('billing_entity_id'))
                ->select('occurred_on', 'amount_cents')
                ->cursor();
            foreach ($returns as $ret) {
                $period = substr((string) $ret->occurred_on, 0, 7);
                $dueByPeriod[$period] = ($dueByPeriod[$period] ?? 0) - (int) $ret->amount_cents;
            }
        }

        $receipts = DB::table('receipts as r')
            ->leftJoin('statements as s', 's.id', '=', 'r.statement_id')
            ->whereNull('r.voided_at')
            ->where('r.created_at', '<', $asOf->copy()->addDay()->startOfDay()->format('Y-m-d H:i:s'))
            ->where(function ($query) use ($isEntity, $id, $subjectKey) {
                $query->where('s.subject', $subjectKey);
                if (!$isEntity) {
                    $query->orWhere(fn ($q) => $q->whereNull('r.statement_id')->where('r.unit_id', $id));
                }
            })
            ->select('r.period', 'r.amount_cents', 'r.write_off_cents')
            ->cursor();
        foreach ($receipts as $r) {
            $paidByPeriod[$r->period] = ($paidByPeriod[$r->period] ?? 0) + (int) $r->amount_cents + (int) ($r->write_off_cents ?? 0);
        }

        return self::bucketize($dueByPeriod, $paidByPeriod, $asOf);
    }

    /**
     * 同账期优先抵扣，富余回款/退货按先进先出（FIFO）冲抵最早未结清账期。
     */
    public static function bucketize(array $dueByPeriod, array $paidByPeriod, Carbon $asOf): array
    {
        $periods = array_values(array_unique(array_merge(array_keys($dueByPeriod), array_keys($paidByPeriod))));
        sort($periods, SORT_STRING);

        $totalDue = 0;
        $totalPaid = 0;
        $surplus = 0;
        $openByPeriod = [];

        foreach ($periods as $p) {
            $due = (int) ($dueByPeriod[$p] ?? 0);
            $paid = (int) ($paidByPeriod[$p] ?? 0);
            $totalDue += $due;
            $totalPaid += $paid;
            if ($due < 0) {
                $surplus += (-$due) + $paid;
                $openByPeriod[$p] = 0;
            } elseif ($paid >= $due) {
                $surplus += ($paid - $due);
                $openByPeriod[$p] = 0;
            } else {
                $openByPeriod[$p] = $due - $paid;
            }
        }

        foreach ($periods as $p) {
            if ($surplus <= 0) break;
            if ($openByPeriod[$p] > 0) {
                $use = min($surplus, $openByPeriod[$p]);
                $openByPeriod[$p] -= $use;
                $surplus -= $use;
            }
        }

        $buckets = ['d0_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0];
        $oldestPeriod = null;
        foreach ($periods as $p) {
            $open = $openByPeriod[$p];
            if ($open <= 0) continue;
            $oldestPeriod ??= $p;
            $periodEnd = Carbon::createFromFormat('!Y-m', $p)->endOfMonth()->startOfDay();
            $days = $asOf->lte($periodEnd) ? 0 : (int) round($periodEnd->diffInDays($asOf));
            if ($days <= 30) {
                $buckets['d0_30'] += $open;
            } elseif ($days <= 60) {
                $buckets['d31_60'] += $open;
            } elseif ($days <= 90) {
                $buckets['d61_90'] += $open;
            } else {
                $buckets['d90_plus'] += $open;
            }
        }

        return $buckets + [
            'total_due' => $totalDue,
            'total_paid' => $totalPaid,
            'open' => array_sum($buckets),
            'credit' => $surplus,
            'oldest_period' => $oldestPeriod,
        ];
    }

    private static function sumAging(array $rows): array
    {
        $totals = ['total_due' => 0, 'total_paid' => 0, 'open' => 0, 'credit' => 0, 'd0_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0];
        foreach ($rows as $row) {
            foreach ($totals as $key => $unused) {
                $totals[$key] += $row[$key];
            }
        }
        return $totals;
    }
}
