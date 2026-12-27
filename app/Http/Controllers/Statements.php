<?php

namespace App\Http\Controllers;

use App\Services\Billing;
use App\Services\Money;
use App\Services\OperationLog;
use App\Services\Pricing;
use App\Services\Workbook;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Statements
{
    public function show(Request $request, string $subject)
    {
        [$period, $name, $orders, $statement, $unitOnly, $kind, $id, $unitOnlyId] = $this->readContext($request, $subject);
        [$rows, $amount, $pending] = $statement
            ? [json_decode($statement->snapshot, true, flags: JSON_THROW_ON_ERROR), (int) $statement->amount_cents, false]
            : $this->details($orders, $kind, $id, $period, $unitOnlyId);
        [$netAmount, $taxAmount] = $this->summarizeTax($rows, $amount);
        $receipts = $statement ? DB::table('receipts')->where('period', $period)
            ->where(function ($query) use ($statement, $subject) {
                $query->where('statement_id', $statement->id);
                if (str_starts_with($subject, 'unit-')) {
                    $query->orWhere(fn ($q) => $q->whereNull('statement_id')->where('unit_id', substr($subject, 5)));
                }
            })->latest('id')->get() : collect();
        $paid = $receipts->whereNull('voided_at')->sum(fn ($r) => (int) $r->amount_cents + (int) ($r->write_off_cents ?? 0));
        $writeOff = $receipts->whereNull('voided_at')->sum(fn ($r) => (int) ($r->write_off_cents ?? 0));
        return view('portal', compact('unitOnly', 'receipts', 'paid', 'writeOff', 'subject', 'period', 'name', 'statement', 'rows', 'amount', 'netAmount', 'taxAmount', 'pending') + ['page' => 'statement']);
    }

    public function export(Request $request, string $subject)
    {
        [$period, $name, $orders, $statement, $unitOnly, $kind, $id, $unitOnlyId] = $this->readContext($request, $subject);
        [$rows, $amount, $pending] = $statement
            ? [json_decode($statement->snapshot, true, flags: JSON_THROW_ON_ERROR), (int) $statement->amount_cents, false]
            : $this->details($orders, $kind, $id, $period, $unitOnlyId);
        [$netAmount, $taxAmount] = $this->summarizeTax($rows, $amount);

        $detail = [['交付日期', '单位', '收货点', '订单号', '商品编码', '商品', '规格', '计量单位', '实送量', '含税单价（元）', '税率', '含税金额（元）', '不含税金额（元）', '税额（元）']];
        foreach ($rows as $row) {
            $isReturn = !empty($row['is_return']);
            $taxBp = (int) ($row['tax_rate_bp'] ?? 0);
            $gross = $row['amount'] ?? null;
            [$net, $tax] = $gross === null ? [null, null] : Billing::splitTax((int) $gross, $taxBp);
            $detail[] = [
                $row['day'],
                $row['unit'],
                $row['site'],
                $row['number'],
                $row['sku'] ?? '',
                $row['name'],
                $row['spec'],
                $row['measure'],
                $row['quantity'] === null ? ($isReturn ? '—' : '待登记') : $row['quantity'] / 100,
                $row['price'] === null ? ($isReturn ? '—' : '待定价') : $row['price'] / 100,
                Pricing::formatTaxRate($taxBp),
                $gross === null ? '待定价' : $gross / 100,
                $net === null ? '待定价' : $net / 100,
                $tax === null ? '待定价' : $tax / 100,
            ];
        }
        $summary = [
            ['结算主体', $name],
            ['账期', $period],
            ['状态', $unitOnly ? '仅本单位明细' : ($statement ? ($statement->invoice_path ? '已开票' : '已确认') : '待核对')],
            [$pending ? '已计价含税部分（元）' : '应收含税合计（元）', $amount / 100],
            ['不含税合计（元）', $netAmount / 100],
            ['税额合计（元）', $taxAmount / 100],
        ];
        return response()->download(Workbook::make(['对账汇总' => $summary, '实送明细' => $detail]),
            '月度对账单-'.$period.'.xlsx')->deleteFileAfterSend();
    }

    private function readContext(Request $request, string $subject): array
    {
        [$period, $name, $orders, $kind, $id] = $this->context($request, $subject);
        $unitOnly = $kind === 'entity' && $request->user()->role === 'unit_finance';
        if ($unitOnly) {
            // Group snapshots and receipts include other units, even after reassignment.
            $orders->where('orders.unit_id', $request->user()->unit_id);
            return [$period, $name, $orders, null, true, $kind, (int) $id, (int) $request->user()->unit_id];
        }
        $statement = DB::table('statements')->where(compact('subject', 'period'))->first();
        return [$period, $name, $orders, $statement, false, $kind, (int) $id, null];
    }

    public function confirm(Request $request, string $subject)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'finance'], true), 403);
        [$period, $name, $orders, $kind, $id] = $this->context($request, $subject);
        DB::transaction(function () use ($request, $subject, $period, $name, $orders, $kind, $id) {
            DB::table($kind === 'entity' ? 'billing_entities' : 'units')->lockForUpdate()->find($id);
            if (DB::table('statements')->where(compact('subject', 'period'))->lockForUpdate()->first()) return;

            $eligible = (clone $orders)->where('status', '!=', 'cancelled')->lockForUpdate()->get(['id', 'status']);
            [$rows, $amount, $pending] = $this->details($orders, $kind, (int) $id, $period, null);
            if (!$rows || $pending || $eligible->contains('status', 'submitted')) {
                throw ValidationException::withMessages(['period' => '该账期须有实送记录，且所有有效订单均已完成并已定价。']);
            }
            if ($amount < 0) {
                throw ValidationException::withMessages(['period' => '该账期退货扣减大于实送金额（净应收为负），请核对退货单后再确认对账。']);
            }
            $lines = DB::table('order_lines')->whereIn('order_id', $eligible->pluck('id'))->where('requested', '>', 0)
                ->get(['id', 'actual', 'trace_required']);
            $batchTotals = DB::table('delivery_batches')->whereIn('order_line_id', $lines->pluck('id'))
                ->groupBy('order_line_id')->selectRaw('order_line_id, SUM(quantity) AS total')->pluck('total', 'order_line_id');
            foreach ($lines as $line) {
                if (($line->trace_required || $batchTotals->has($line->id)) && (int) ($batchTotals[$line->id] ?? 0) !== (int) $line->actual) {
                    throw ValidationException::withMessages(['period' => '存在批次数量与实送数量不一致的订单，请先核对。']);
                }
            }
            $statementId = DB::table('statements')->insertGetId(compact('subject', 'period', 'name') + [
                'snapshot' => json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'amount_cents' => $amount, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('orders')->whereIn('id', $eligible->pluck('id'))->update(['statement_id' => $statementId]);
            OperationLog::record($request->user()->id, '确认月度对账单', '对账单 #'.$statementId,
                ['账期' => $period, '主体' => $name, '应收（分）' => $amount]);
        }, 3);
        return back()->with('message', '对账单已确认。');
    }

    public function reopen(Request $request, int $id)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'finance'], true), 403);
        $data = $request->validate(['reason' => 'required|string|max:200']);
        $proofFilesToDelete = [];
        DB::transaction(function () use ($request, $id, $data, &$proofFilesToDelete) {
            $statement = DB::table('statements')->lockForUpdate()->find($id);
            abort_unless($statement, 404);
            $this->authorizeSubject($request, $statement->subject);
            $hasActiveReceipts = DB::table('receipts')
                ->whereNull('voided_at')
                ->where(function ($query) use ($statement) {
                    $query->where('statement_id', $statement->id);
                    if (str_starts_with($statement->subject, 'unit-')) {
                        $query->orWhere(fn ($q) => $q->whereNull('statement_id')
                            ->where('period', $statement->period)
                            ->where('unit_id', substr($statement->subject, 5)));
                    }
                })->exists();
            $proofs = Schema::hasTable('payment_proofs')
                ? DB::table('payment_proofs')->where('statement_id', $id)->lockForUpdate()->get(['id', 'status', 'amount_cents', 'note', 'file_path', 'created_at'])
                : collect();
            if ($proofs->contains('status', 'pending')) {
                throw ValidationException::withMessages(['reason' => '存在待核销的客户付款水单，请先在应收账款页面核销或驳回后再重新打开账期。']);
            }
            if ($statement->invoice_path || $hasActiveReceipts) {
                throw ValidationException::withMessages(['reason' => '已有发票或有效收款记录的对账单无法重新打开。']);
            }
            $proofFilesToDelete = $proofs->pluck('file_path')
                ->filter(fn ($path) => is_string($path) && str_starts_with($path, 'payment-proofs/'))
                ->values()
                ->all();
            DB::table('orders')->where('statement_id', $id)->update(['statement_id' => null]);
            DB::table('statements')->whereId($id)->delete();
            $details = [
                '原对账单' => $statement->id, '账期' => $statement->period,
                '原应收（分）' => $statement->amount_cents, '原明细' => json_decode($statement->snapshot, true),
                '原因' => $data['reason'],
            ];
            if ($proofs->isNotEmpty()) {
                $details['随单清理水单'] = $proofs->map(fn ($p) => [
                    'id' => $p->id, '状态' => $p->status, '金额（分）' => $p->amount_cents, '备注' => $p->note, '提交时间' => $p->created_at,
                ])->values()->all();
            }
            OperationLog::record($request->user()->id, '重新打开账期', $statement->name, $details);
        }, 3);
        if ($proofFilesToDelete) {
            $disk = Storage::disk('local');
            foreach ($proofFilesToDelete as $filePath) {
                $disk->delete($filePath);
            }
        }
        return back()->with('message', '账期已重新打开。');
    }

    public function invoice(Request $request, int $id)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'finance'], true), 403);
        $data = $request->validate(['number' => 'required|string|max:80', 'amount' => 'required', 'pdf' => 'required|file|mimes:pdf|max:10240']);
        $invoiceAmount = Money::parse($data['amount'], 'amount', '发票金额');
        $disk = Storage::disk('local');
        $path = $request->file('pdf')->storeAs('statement-invoices', Str::uuid().'.pdf', 'local');
        if (!$path) throw ValidationException::withMessages(['pdf' => '发票保存失败。']);
        try {
            DB::transaction(function () use ($request, $data, $id, $path, $invoiceAmount) {
                $statement = DB::table('statements')->lockForUpdate()->find($id);
                abort_unless($statement, 404);
                $this->authorizeSubject($request, $statement->subject);
                if ($statement->invoice_path) {
                    throw ValidationException::withMessages(['pdf' => '此对账单已关联发票。']);
                }
                DB::table('statements')->whereId($id)->update([
                    'invoice_amount_cents' => $invoiceAmount, 'invoice_number' => $data['number'], 'invoice_path' => $path, 'updated_at' => now(),
                ]);
                OperationLog::record($request->user()->id, '关联统一发票', '对账单 #'.$id, ['发票号' => $data['number']]);
            }, 3);
        } catch (\Throwable $error) {
            $disk->delete($path);
            throw $error;
        }
        return back()->with('message', '发票已关联。');
    }

    public function download(Request $request, int $id)
    {
        $statement = DB::table('statements')->whereId($id)->first();
        abort_unless($statement, 404);
        $this->authorizeSubject($request, $statement->subject);
        if ($request->user()->role === 'unit_finance') {
            abort_unless($statement->subject === 'unit-'.$request->user()->unit_id, 403);
        }
        $path = $statement->invoice_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->download($path, '对账发票-'.$id.'.pdf');
    }

    /**
     * 结算主体访问授权：admin 与供应商财务可访问全部主体，
     * 单位财务仅限本单位及本单位订单归属的结算主体。
     */
    private function authorizeSubject(Request $request, string $subject): void
    {
        $user = $request->user();
        if (in_array($user->role, ['admin', 'finance'], true)) {
            return;
        }
        abort_unless($user->role === 'unit_finance', 403);
        abort_unless(in_array($subject, $this->allowedSubjects((int) $user->unit_id), true), 403);
    }

    /**
     * @return list<string>
     */
    private function allowedSubjects(int $unitId): array
    {
        $unit = DB::table('units')->find($unitId);
        $entityIds = DB::table('orders')->where('unit_id', $unitId)
            ->whereNotNull('billing_entity_id')->distinct()->pluck('billing_entity_id')->all();
        if ($unit?->billing_entity_id) {
            $entityIds[] = $unit->billing_entity_id;
        }
        $subjects = ['unit-'.$unitId];
        foreach (array_unique($entityIds) as $entityId) {
            $subjects[] = 'entity-'.$entityId;
        }
        return $subjects;
    }

    private function context(Request $request, string $subject): array
    {
        $this->authorizeSubject($request, $subject);
        $data = $request->validate(['period' => 'required|date_format:Y-m']);
        $period = $data['period'];
        [$kind, $id] = explode('-', $subject);
        $entity = DB::table($kind === 'entity' ? 'billing_entities' : 'units')->find($id);
        abort_unless($entity, 404);
        $start = Carbon::createFromFormat('!Y-m', $period);
        $orders = DB::table('orders')->where('delivery_date', '>=', $start->toDateString())
            ->where('delivery_date', '<', $start->copy()->addMonth()->toDateString());
        if ($kind === 'entity') {
            $orders->where('billing_entity_id', $id);
        } else {
            $orders->where('unit_id', $id)->whereNull('billing_entity_id');
        }
        return [$period, $entity->name, $orders, $kind, $id];
    }

    private function details($orders, ?string $kind = null, ?int $subjectId = null, ?string $period = null, ?int $unitOnlyId = null): array
    {
        $hasTaxCols = Schema::hasColumn('order_lines', 'tax_rate_bp');
        $columns = [
            'orders.delivery_date', 'orders.unit_name', 'orders.delivery_site_name', 'orders.number',
            'l.name', 'l.spec', 'l.measure', 'l.actual', 'l.price_cents',
        ];
        if ($hasTaxCols) {
            $columns[] = 'l.sku';
            $columns[] = 'l.tax_rate_bp';
        }
        $lines = (clone $orders)->where('orders.status', 'delivered')
            ->join('order_lines as l', 'l.order_id', '=', 'orders.id')
            ->where('l.requested', '>', 0)->orderBy('orders.delivery_date')->orderBy('orders.id')->orderBy('l.id')
            ->get($columns);
        $rows = [];
        $total = 0;
        $pending = false;
        foreach ($lines as $line) {
            $amount = Billing::line($line->price_cents, $line->actual);
            $pending = $pending || $amount === null;
            $total += $amount ?? 0;
            $rows[] = [
                'day' => $line->delivery_date,
                'unit' => $line->unit_name,
                'site' => $line->delivery_site_name ?? '',
                'number' => $line->number,
                'sku' => $line->sku ?? '',
                'name' => $line->name,
                'spec' => $line->spec,
                'measure' => $line->measure,
                'quantity' => $line->actual,
                'price' => $line->price_cents,
                'tax_rate_bp' => (int) ($line->tax_rate_bp ?? 0),
                'amount' => $amount,
            ];
        }

        if ($kind !== null && $subjectId !== null && $period !== null && Schema::hasTable('return_orders')) {
            $start = Carbon::createFromFormat('!Y-m', $period);
            $returnQuery = DB::table('return_orders as r')
                ->join('units as u', 'u.id', '=', 'r.unit_id')
                ->leftJoin('products as p', 'p.id', '=', 'r.product_id')
                ->whereNull('r.voided_at')
                ->where('r.occurred_on', '>=', $start->toDateString())
                ->where('r.occurred_on', '<', $start->copy()->addMonth()->toDateString());
            if ($kind === 'entity') {
                $returnQuery->where('r.billing_entity_id', $subjectId);
                if ($unitOnlyId !== null) {
                    $returnQuery->where('r.unit_id', $unitOnlyId);
                }
            } else {
                $returnQuery->where('r.unit_id', $subjectId)->whereNull('r.billing_entity_id');
            }
            $selectCols = ['r.*', 'u.name as unit_name'];
            if (Schema::hasColumn('products', 'tax_rate_bp')) {
                $selectCols[] = 'p.tax_rate_bp';
                $selectCols[] = 'p.sku';
            }
            foreach ($returnQuery->orderBy('r.occurred_on')->orderBy('r.id')->get($selectCols) as $ret) {
                $negAmount = -(int) $ret->amount_cents;
                $total += $negAmount;
                $rows[] = [
                    'is_return' => true,
                    'day' => $ret->occurred_on,
                    'unit' => $ret->unit_name,
                    'site' => '售后退货/折让',
                    'number' => $ret->number,
                    'sku' => $ret->sku ?? '',
                    'name' => $ret->product_name,
                    'spec' => $ret->reason,
                    'measure' => $ret->measure,
                    'quantity' => $ret->quantity > 0 ? -(int) $ret->quantity : null,
                    'price' => null,
                    'tax_rate_bp' => (int) ($ret->tax_rate_bp ?? 0),
                    'amount' => $negAmount,
                ];
            }
        }

        return [$rows, $total, $pending];
    }

    private function summarizeTax(array $rows, int $grossTotal): array
    {
        if (!$rows) {
            return [$grossTotal, 0];
        }
        $tax = 0;
        foreach ($rows as $row) {
            if (($row['amount'] ?? null) === null) continue;
            [, $lineTax] = Billing::splitTax((int) $row['amount'], (int) ($row['tax_rate_bp'] ?? 0));
            $tax += $lineTax;
        }
        return [$grossTotal - $tax, $tax];
    }
}
