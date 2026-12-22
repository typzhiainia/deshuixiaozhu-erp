<?php

namespace App\Http\Controllers;

use App\Services\MonthlyLedger;
use App\Services\OperationLog;
use App\Services\Quantity;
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
        $cents = Quantity::parse($data['amount']);
        $writeOffCents = isset($data['write_off']) && $data['write_off'] !== '' ? Quantity::parse($data['write_off']) : 0;
        if ($cents === 0 && $writeOffCents === 0) {
            throw ValidationException::withMessages(['amount' => '收款金额与抹零金额不能同时为 0。']);
        }

        try {
            DB::transaction(function () use ($request, $data, $cents, $writeOffCents) {
                $statement = null;
                if (!empty($data['statement_id'])) {
                    $statement = DB::table('statements')->lockForUpdate()->find($data['statement_id']);
                    abort_unless($statement && $statement->period === $data['period'], 404);
                } else {
                    DB::table('units')->lockForUpdate()->find($data['unit_id']);
                }
                if (DB::table('receipts')->where('token', $data['token'])->lockForUpdate()->exists()) return;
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
            if (\Illuminate\Support\Facades\Schema::hasTable('payment_proofs')) {
                DB::table('payment_proofs')->where('receipt_id', $id)->where('status', 'approved')->update([
                    'status' => 'voided',
                    'review_note' => '对应收款已作废：'.$data['reason'],
                    'updated_at' => now(),
                ]);
            }
            OperationLog::record($request->user()->id, '作废线下收款', '收款 #'.$id, [
                '原金额（分）' => $receipt->amount_cents,
                '原抹零（分）' => (int) ($receipt->write_off_cents ?? 0),
                '原因' => $data['reason'],
            ]);
        }, 3);
        return back()->with('message', '收款已作废，可重新登记正确金额。');
    }
}
