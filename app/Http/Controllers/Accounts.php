<?php

namespace App\Http\Controllers;

use App\Services\Billing;
use App\Services\Money;
use App\Services\MonthlyLedger;
use App\Services\OperationLog;
use Illuminate\Http\Request;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Accounts
{
    public function index(Request $request)
    {
        $data = $request->validate(['period' => 'sometimes|required|date_format:Y-m']);
        $period = $data['period'] ?? now()->format('Y-m');
        $ledger = MonthlyLedger::report($period);
        $units = DB::table('units')->orderBy('name')->get();
        $receipts = DB::table('receipts')->leftJoin('units', 'units.id', '=', 'receipts.unit_id')
            ->leftJoin('statements', 'statements.id', '=', 'receipts.statement_id')
            ->where('receipts.period', $period)->orderByDesc('receipts.id')
            ->select('receipts.*', 'units.name as unit_name', 'statements.name as statement_name', 'statements.subject')->paginate(20)->withQueryString();

        $pendingProofs = \Illuminate\Support\Facades\Schema::hasTable('payment_proofs')
            ? DB::table('payment_proofs as p')
                ->join('units as u', 'u.id', '=', 'p.unit_id')
                ->join('statements as s', 's.id', '=', 'p.statement_id')
                ->where('p.status', 'pending')
                ->select('p.*', 'u.name as unit_name', 's.name as statement_name', 's.period as statement_period')
                ->latest('p.id')
                ->get()
            : collect();

        return view('portal', compact('period', 'units', 'ledger', 'receipts', 'pendingProofs') + [
            'page' => 'accounts',
            'statementPaid' => DB::table('receipts')->where('period', $period)->whereNotNull('statement_id')->whereNull('voided_at')->selectRaw('COALESCE(SUM(amount_cents + write_off_cents), 0) as total')->value('total'),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'integer|required_without:statement_id|prohibits:statement_id|nullable|exists:units,id',
            'statement_id' => 'nullable|integer|min:1',
            'period' => 'required|date_format:Y-m',
            'amount' => 'required|numeric|min:0|max:999999.99|decimal:0,2',
            'write_off' => 'nullable|numeric|min:0|max:99999.99|decimal:0,2',
            'token' => 'required|uuid',
            'note' => 'nullable|string|max:200',
        ]);
        $cents = Money::parse($data['amount'], 'amount', '收款金额');
        $writeOffCents = isset($data['write_off']) && $data['write_off'] !== '' ? Money::parse($data['write_off'], 'write_off', '抹零金额', 5) : 0;
        if ($cents === 0 && $writeOffCents === 0) {
            throw ValidationException::withMessages(['amount' => '收款金额与抹零金额不能同时为 0。']);
        }
        if ($writeOffCents > 0 && trim((string) ($data['note'] ?? '')) === '') {
            throw ValidationException::withMessages(['note' => '填写抹零金额时，请填写备注说明抹零原因。']);
        }

        try {
            DB::transaction(function () use ($request, $data, $cents, $writeOffCents) {
                $statement = null;
                if (!empty($data['statement_id'])) {
                    $statement = DB::table('statements')->lockForUpdate()->find($data['statement_id']);
                    abort_unless($statement && $statement->period === $data['period'], 404);
                } else {
                    $unit = DB::table('units')->lockForUpdate()->find($data['unit_id']);
                    abort_unless($unit, 404);
                    if ($unit->billing_entity_id) {
                        throw ValidationException::withMessages([
                            'unit_id' => '该单位归属合并结算主体，请前往对应结算主体的对账单登记收款。',
                        ]);
                    }
                    if (DB::table('statements')->where(['subject' => 'unit-'.$unit->id, 'period' => $data['period']])->lockForUpdate()->exists()) {
                        throw ValidationException::withMessages([
                            'period' => '该单位在 '.$data['period'].' 账期已确认对账，请前往对账单页面登记收款。',
                        ]);
                    }
                }
                if (DB::table('receipts')->where('token', $data['token'])->lockForUpdate()->exists()) return;
                if ($statement) {
                    $paid = (int) DB::table('receipts')
                        ->where('period', $statement->period)
                        ->whereNull('voided_at')
                        ->where(function ($query) use ($statement) {
                            $query->where('statement_id', $statement->id);
                            if (str_starts_with($statement->subject, 'unit-')) {
                                $query->orWhere(fn ($q) => $q->whereNull('statement_id')
                                    ->where('unit_id', (int) substr($statement->subject, 5)));
                            }
                        })
                        ->lockForUpdate()
                        ->selectRaw('COALESCE(SUM(amount_cents + write_off_cents), 0) as total')
                        ->value('total');
                    $remaining = max(0, (int) $statement->amount_cents - $paid);
                    if ($cents + $writeOffCents > $remaining) {
                        throw ValidationException::withMessages([
                            'amount' => '本次收款与抹零合计超过对账单剩余应收（'.Billing::show($remaining).'）。',
                        ]);
                    }
                }
                $id = DB::table('receipts')->insertGetId([
                'unit_id' => $data['unit_id'] ?? null,
                'statement_id' => $statement?->id,
                'period' => $data['period'],
                'amount_cents' => $cents,
                'write_off_cents' => $writeOffCents,
                'token' => $data['token'],
                'note' => $data['note'] ?? '',
                'user_id' => $request->user()->id,
                'created_at' => now(),
                ]);
                OperationLog::record($request->user()->id, '登记线下收款', '收款 #'.$id, [
                    '单位' => $data['unit_id'] ?? null, '对账单' => $statement?->id, '账期' => $data['period'], '金额（分）' => $cents, '抹零（分）' => $writeOffCents, '备注' => $data['note'] ?? '',
                ]);
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if (!DB::table('receipts')->where('token', $data['token'])->exists()) {
                throw $e;
            }
        }

        if (!empty($data['statement_id'])) return back()->with('message', '对账单收款已登记。');
        return redirect('/admin/accounts?period='.$data['period'])->with('message', '线下收款已登记。');
    }
    public function voidReceipt(Request $request, int $id)
    {
        $data = $request->validate(['reason' => 'required|string|max:200']);
        DB::transaction(function () use ($request, $id, $data) {
            $receipt = DB::table('receipts')->lockForUpdate()->find($id);
            abort_unless($receipt, 404);
            if ($receipt->voided_at) return;
            DB::table('receipts')->whereId($id)->update(['voided_at' => now()]);
            $previousProofs = [];
            if (\Illuminate\Support\Facades\Schema::hasTable('payment_proofs')) {
                $proofs = DB::table('payment_proofs')
                    ->where('receipt_id', $id)
                    ->where('status', 'approved')
                    ->lockForUpdate()
                    ->get(['id', 'review_note']);
                $previousProofs = $proofs->map(fn ($p) => ['id' => $p->id, '原审核备注' => $p->review_note])->values()->all();
                if ($proofs->isNotEmpty()) {
                    DB::table('payment_proofs')->where('receipt_id', $id)->where('status', 'approved')->update([
                        'status' => 'voided',
                        'review_note' => '对应收款已作废：'.$data['reason'],
                        'updated_at' => now(),
                    ]);
                }
            }
            $changes = [
                '原金额（分）' => $receipt->amount_cents,
                '原抹零（分）' => (int) ($receipt->write_off_cents ?? 0),
                '原因' => $data['reason'],
            ];
            if ($previousProofs) {
                $changes['关联水单原备注'] = $previousProofs;
            }
            OperationLog::record($request->user()->id, '作废线下收款', '收款 #'.$id, $changes);
        }, 3);
        return back()->with('message', '收款已作废，可重新登记正确金额。');
    }
}
