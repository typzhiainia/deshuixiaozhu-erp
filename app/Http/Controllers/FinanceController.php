<?php

namespace App\Http\Controllers;

use App\Services\Money;
use App\Services\OperationLog;
use App\Services\PayablesLedger;
use App\Services\Workbook;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FinanceController
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'tab' => 'nullable|in:payables,aging,expenses',
            'period' => 'nullable|date_format:Y-m',
            'supplier_id' => 'nullable|integer|exists:upstream_suppliers,id',
            'category' => 'nullable|string|max:32',
            'as_of' => 'nullable|date_format:Y-m-d',
        ]);

        $period = $data['period'] ?? now()->format('Y-m');
        $activeTab = $data['tab'] ?? ($request->has('expense_page') ? 'expenses' : 'payables');
        $selectedSupplier = isset($data['supplier_id']) ? (int) $data['supplier_id'] : null;
        $selectedCategory = $data['category'] ?? '';
        $asOf = $data['as_of'] ?? today()->toDateString();

        $payables = PayablesLedger::monthlyPayables($period);
        $expenseSummary = PayablesLedger::monthlyExpenses($period);
        $aging = PayablesLedger::aging($asOf);

        $overdueCount = 0;
        foreach ([$aging['receivables']['rows'], $aging['payables']['rows']] as $group) {
            foreach ($group as $item) {
                if (($item['d31_60'] + $item['d61_90'] + $item['d90_plus']) > 0) {
                    $overdueCount++;
                }
            }
        }
        $tabCounts = [
            'payables' => collect($payables['rows'])->filter(fn ($r) => $r['due'] > $r['paid'])->count(),
            'aging' => $overdueCount,
            'expenses' => $expenseSummary['count'],
        ];

        $activeOrUsedSupplierIds = collect($payables['rows'])
            ->filter(fn ($r) => $r['active'] || $r['purchased'] > 0 || $r['returned'] > 0 || $r['paid'] > 0 || $r['due'] !== $r['paid'])
            ->pluck('id')
            ->all();
        if ($selectedSupplier) {
            $activeOrUsedSupplierIds[] = $selectedSupplier;
        }
        $activeOrUsedSupplierIds = array_values(array_unique($activeOrUsedSupplierIds));
        $suppliers = $activeOrUsedSupplierIds
            ? DB::table('upstream_suppliers')->whereIn('id', $activeOrUsedSupplierIds)->orderByDesc('active')->orderBy('name')->get(['id', 'name', 'active'])
            : collect();
        $payments = $activeTab === 'payables'
            ? DB::table('supplier_payments as p')
                ->join('upstream_suppliers as s', 's.id', '=', 'p.supplier_id')
                ->where('p.period', $period)
                ->when($selectedSupplier, fn ($q) => $q->where('p.supplier_id', $selectedSupplier))
                ->select('p.*', 's.name as supplier_name')
                ->latest('p.id')
                ->paginate(20, ['*'], 'payment_page')->withQueryString()
            : null;

        $start = Carbon::createFromFormat('!Y-m', $period);
        $expenses = $activeTab === 'expenses'
            ? DB::table('expenses as e')
                ->join('users as u', 'u.id', '=', 'e.user_id')
                ->where('e.occurred_on', '>=', $start->toDateString())
                ->where('e.occurred_on', '<', $start->copy()->addMonth()->toDateString())
                ->when($selectedCategory !== '', fn ($q) => $q->where('e.category', $selectedCategory))
                ->select('e.*', 'u.name as actor')
                ->latest('e.occurred_on')->latest('e.id')
                ->paginate(20, ['*'], 'expense_page')->withQueryString()
            : null;

        $supplierStatement = ($activeTab === 'payables' && $selectedSupplier)
            ? PayablesLedger::supplierStatement($selectedSupplier, $period)
            : null;

        return view('portal', compact(
            'activeTab', 'tabCounts', 'period', 'asOf',
            'payables', 'suppliers', 'payments', 'selectedSupplier', 'supplierStatement',
            'aging', 'expenseSummary', 'expenses', 'selectedCategory'
        ) + [
            'page' => 'finance',
            'token' => (string) Str::uuid(),
        ]);
    }

    public function storePayment(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:upstream_suppliers,id',
            'period' => 'required|date_format:Y-m',
            'paid_on' => 'required|date_format:Y-m-d',
            'amount' => 'required|numeric|min:0.01|max:999999.99|decimal:0,2',
            'method' => ['required', Rule::in(PayablesLedger::PAYMENT_METHODS)],
            'token' => 'required|uuid',
            'note' => 'nullable|string|max:200',
        ]);
        $cents = Money::parse($data['amount'], 'amount', '付款金额');
        if ($cents <= 0) {
            throw ValidationException::withMessages(['amount' => '付款金额须大于 0。']);
        }

        try {
            DB::transaction(function () use ($request, $data, $cents) {
                $supplier = DB::table('upstream_suppliers')->lockForUpdate()->find($data['supplier_id']);
                abort_unless($supplier, 404);
                if (DB::table('supplier_payments')->where('token', $data['token'])->lockForUpdate()->exists()) {
                    return;
                }
                $id = DB::table('supplier_payments')->insertGetId([
                    'supplier_id' => $supplier->id,
                    'user_id' => $request->user()->id,
                    'period' => $data['period'],
                    'paid_on' => $data['paid_on'],
                    'amount_cents' => $cents,
                    'method' => $data['method'],
                    'token' => $data['token'],
                    'note' => $data['note'] ?? '',
                    'created_at' => now(),
                ]);
                OperationLog::record($request->user()->id, '登记供应商付款', '付款 #'.$id, [
                    '供应商' => $supplier->name, '核销账期' => $data['period'], '付款日期' => $data['paid_on'],
                    '结算方式' => $data['method'], '金额（分）' => $cents, '备注' => $data['note'] ?? '',
                ]);
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if (!DB::table('supplier_payments')->where('token', $data['token'])->exists()) {
                throw $e;
            }
        }

        return redirect('/admin/finance?tab=payables&period='.$data['period'])->with('message', '供应商付款已登记。');
    }

    public function voidPayment(Request $request, int $id)
    {
        $data = $request->validate(['reason' => 'required|string|max:200']);
        DB::transaction(function () use ($request, $id, $data) {
            $payment = DB::table('supplier_payments')->lockForUpdate()->find($id);
            abort_unless($payment, 404);
            if ($payment->voided_at) return;
            DB::table('supplier_payments')->whereId($id)->update([
                'voided_at' => now(),
                'void_reason' => $data['reason'],
            ]);
            OperationLog::record($request->user()->id, '作废供应商付款', '付款 #'.$id, [
                '原金额（分）' => $payment->amount_cents, '账期' => $payment->period, '原因' => $data['reason'],
            ]);
        }, 3);

        return back()->with('message', '供应商付款已作废。');
    }

    public function storeExpense(Request $request)
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(PayablesLedger::expenseCategories())],
            'occurred_on' => 'required|date_format:Y-m-d',
            'amount' => 'required|numeric|min:0.01|max:999999.99|decimal:0,2',
            'payee' => 'nullable|string|max:80',
            'token' => 'required|uuid',
            'note' => 'nullable|string|max:200',
        ]);
        $cents = Money::parse($data['amount'], 'amount', '费用金额');
        if ($cents <= 0) {
            throw ValidationException::withMessages(['amount' => '费用金额须大于 0。']);
        }

        try {
            DB::transaction(function () use ($request, $data, $cents) {
                if (DB::table('expenses')->where('token', $data['token'])->lockForUpdate()->exists()) {
                    return;
                }
                $id = DB::table('expenses')->insertGetId([
                    'user_id' => $request->user()->id,
                    'category' => $data['category'],
                    'occurred_on' => $data['occurred_on'],
                    'amount_cents' => $cents,
                    'payee' => $data['payee'] ?? '',
                    'token' => $data['token'],
                    'note' => $data['note'] ?? '',
                    'created_at' => now(),
                ]);
                OperationLog::record($request->user()->id, '登记经营费用', '费用 #'.$id, [
                    '费用分类' => $data['category'], '发生日期' => $data['occurred_on'],
                    '金额（分）' => $cents, '收款方' => $data['payee'] ?? '', '备注' => $data['note'] ?? '',
                ]);
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if (!DB::table('expenses')->where('token', $data['token'])->exists()) {
                throw $e;
            }
        }

        $period = substr($data['occurred_on'], 0, 7);
        return redirect('/admin/finance?tab=expenses&period='.$period)->with('message', '经营费用已登记。');
    }

    public function voidExpense(Request $request, int $id)
    {
        $data = $request->validate(['reason' => 'required|string|max:200']);
        DB::transaction(function () use ($request, $id, $data) {
            $expense = DB::table('expenses')->lockForUpdate()->find($id);
            abort_unless($expense, 404);
            if ($expense->voided_at) return;
            DB::table('expenses')->whereId($id)->update([
                'voided_at' => now(),
                'void_reason' => $data['reason'],
            ]);
            OperationLog::record($request->user()->id, '作废经营费用', '费用 #'.$id, [
                '原金额（分）' => $expense->amount_cents, '分类' => $expense->category, '原因' => $data['reason'],
            ]);
        }, 3);

        return back()->with('message', '经营费用已作废。');
    }

    public function export(Request $request)
    {
        $data = $request->validate([
            'period' => 'nullable|date_format:Y-m',
            'as_of' => 'nullable|date_format:Y-m-d',
        ]);
        $period = $data['period'] ?? now()->format('Y-m');
        $asOf = $data['as_of'] ?? today()->toDateString();

        $payables = PayablesLedger::monthlyPayables($period);
        $aging = PayablesLedger::aging($asOf);
        $start = Carbon::createFromFormat('!Y-m', $period);

        $apRows = [['供应商', '主营品类', '采购入库（元）', '采购退货（元）', '本期应付（元）', '本期已付（元）', '待付余额（元）']];
        foreach ($payables['rows'] as $row) {
            $apRows[] = [
                $row['name'], $row['category'],
                $row['purchased'] / 100, $row['returned'] / 100,
                $row['due'] / 100, $row['paid'] / 100,
                ($row['due'] - $row['paid']) / 100,
            ];
        }

        $arAgingRows = [['结算对象', '结算类型', '累计应收（元）', '累计已收（元）', '未结余额（元）', '0-30天', '31-60天', '61-90天', '90天以上', '最早欠款账期']];
        foreach ($aging['receivables']['rows'] as $r) {
            $arAgingRows[] = [
                $r['name'], $r['merged'] ? '合并主体' : '独立单位',
                $r['total_due'] / 100, $r['total_paid'] / 100, $r['open'] / 100,
                $r['d0_30'] / 100, $r['d31_60'] / 100, $r['d61_90'] / 100, $r['d90_plus'] / 100,
                $r['oldest_period'] ?? '已结清',
            ];
        }

        $apAgingRows = [['供应商', '主营品类', '累计应付（元）', '累计已付（元）', '未付余额（元）', '0-30天', '31-60天', '61-90天', '90天以上', '最早欠款账期']];
        foreach ($aging['payables']['rows'] as $r) {
            $apAgingRows[] = [
                $r['name'], $r['category'],
                $r['total_due'] / 100, $r['total_paid'] / 100, $r['open'] / 100,
                $r['d0_30'] / 100, $r['d31_60'] / 100, $r['d61_90'] / 100, $r['d90_plus'] / 100,
                $r['oldest_period'] ?? '已结清',
            ];
        }

        $expRows = [['发生日期', '费用分类', '金额（元）', '收款方', '经办人', '状态', '备注']];
        $expenses = DB::table('expenses as e')->join('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.occurred_on', '>=', $start->toDateString())
            ->where('e.occurred_on', '<', $start->copy()->addMonth()->toDateString())
            ->orderBy('e.occurred_on')->orderBy('e.id')
            ->select('e.*', 'u.name as actor')->cursor();
        foreach ($expenses as $e) {
            $expRows[] = [
                $e->occurred_on, $e->category, $e->amount_cents / 100,
                $e->payee, $e->actor, $e->voided_at ? '已作废' : '有效', $e->note,
            ];
        }

        return response()->download(
            Workbook::make([
                '应付账款汇总' => $apRows,
                '应收账龄分析' => $arAgingRows,
                '应付账龄分析' => $apAgingRows,
                '月度经营费用' => $expRows,
            ]),
            '财务应付账龄与费用-'.$period.'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend();
    }

    public function supplierExport(Request $request, int $id)
    {
        $data = $request->validate(['period' => 'nullable|date_format:Y-m']);
        $period = $data['period'] ?? now()->format('Y-m');
        $stmt = PayablesLedger::supplierStatement($id, $period);
        abort_unless($stmt !== null, 404);
        $sup = $stmt['supplier'];

        $summary = [
            ['供应商名称', $sup->name],
            ['供货类别', $sup->category],
            ['联系人 / 电话', trim(($sup->contact ?? '').' '.($sup->phone ?? '')) ?: '—'],
            ['对账账期', $period],
            ['期初未结余额（元）', $stmt['opening_cents'] / 100],
            ['本期采购入库（元）', $stmt['purchased_cents'] / 100],
            ['本期采购退货（元）', $stmt['returned_cents'] / 100],
            ['本期净应付（元）', $stmt['due_cents'] / 100],
            ['本期有效已付（元）', $stmt['paid_cents'] / 100],
            ['期末未结余额（元）', $stmt['closing_cents'] / 100],
        ];

        $moveRows = [['流水号', '登记时间', '业务类型', '商品编码', '商品名称', '规格', '计量单位', '数量', '单价（元）', '应付变动（元）', '经办人', '备注']];
        foreach ($stmt['movements'] as $m) {
            $moveRows[] = [
                (int) $m->id,
                (string) $m->created_at,
                $m->kind === 'purchase' ? '采购入库' : '采购退货',
                $m->sku ?? '',
                $m->name,
                $m->spec,
                $m->measure,
                $m->quantity / 100,
                $m->unit_cost_cents === null ? '' : $m->unit_cost_cents / 100,
                $m->value_cents / 100,
                $m->actor,
                $m->note,
            ];
        }

        $payRows = [['付款编号', '付款日期', '结算方式', '付款金额（元）', '状态', '经办人', '备注 / 作废原因']];
        foreach ($stmt['payments'] as $p) {
            $payRows[] = [
                (int) $p->id,
                $p->paid_on,
                $p->method,
                $p->amount_cents / 100,
                $p->voided_at ? '已作废' : '有效',
                $p->actor,
                $p->voided_at ? ($p->void_reason ?? '') : $p->note,
            ];
        }

        $safeName = trim((string) preg_replace('/[\/\\\\:*?"<>|\r\n]+/u', '-', $sup->name), '- ') ?: 'supplier';

        return response()->download(
            Workbook::make([
                '供应商对账汇总' => $summary,
                '入库与退货明细' => $moveRows,
                '付款核销记录' => $payRows,
            ]),
            '供应商对账单-'.$safeName.'-'.$period.'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend();
    }
}
