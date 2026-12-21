<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use App\Services\Quantity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentProofController
{
    public function submit(Request $request, int $statementId)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:999999.99|decimal:0,2',
            'note' => 'nullable|string|max:200',
            'proof' => 'required|image|mimes:jpg,jpeg,png,webp|max:4096',
        ]);

        $statement = DB::table('statements')->find($statementId);
        abort_unless($statement, 404);

        $user = $request->user();
        if ($user->role === 'unit_finance') {
            abort_unless($statement->subject === 'unit-'.$user->unit_id, 403);
        }

        $unitId = str_starts_with($statement->subject, 'unit-')
            ? (int) substr($statement->subject, 5)
            : (int) (DB::table('units')->where('billing_entity_id', (int) substr($statement->subject, 7))->value('id') ?? 0);
        abort_unless($unitId > 0, 422);

        $cents = Quantity::parse($data['amount']);
        $path = $request->file('proof')->storeAs('payment-proofs', Str::uuid().'.'.$request->file('proof')->extension(), 'local');

        $id = DB::table('payment_proofs')->insertGetId([
            'statement_id' => $statement->id,
            'unit_id' => $unitId,
            'amount_cents' => $cents,
            'file_path' => $path,
            'note' => trim((string) ($data['note'] ?? '')),
            'status' => 'pending',
            'submitted_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        OperationLog::record($user->id, '上传转账凭证', '对账单 #'.$statement->id, [
            '凭证ID' => $id,
            '金额（分）' => $cents,
        ]);

        return back()->with('message', '转账凭证已上传，等待供货方财务核销。');
    }

    public function download(Request $request, int $id)
    {
        $proof = DB::table('payment_proofs')->find($id);
        abort_unless($proof && str_starts_with($proof->file_path, 'payment-proofs/'), 404);
        $user = $request->user();
        if ($user->role === 'unit_finance') {
            abort_unless((int) $proof->unit_id === (int) $user->unit_id, 403);
        }
        $disk = Storage::disk('local');
        abort_unless($disk->exists($proof->file_path), 404);
        return $disk->response($proof->file_path, null, ['X-Content-Type-Options' => 'nosniff']);
    }

    public function approve(Request $request, int $id)
    {
        DB::transaction(function () use ($request, $id) {
            $proof = DB::table('payment_proofs')->lockForUpdate()->find($id);
            abort_unless($proof, 404);
            if ($proof->status !== 'pending') {
                throw ValidationException::withMessages(['proof' => '该转账凭证已处理，请刷新页面。']);
            }
            $statement = DB::table('statements')->lockForUpdate()->find($proof->statement_id);
            abort_unless($statement, 404);

            $token = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5('proof:'.$proof->id), 4));
            $receiptId = DB::table('receipts')->insertGetId([
                'unit_id' => null,
                'statement_id' => $statement->id,
                'period' => $statement->period,
                'amount_cents' => (int) $proof->amount_cents,
                'write_off_cents' => 0,
                'token' => $token,
                'note' => trim('凭证核销 #'.$proof->id.' '.$proof->note),
                'user_id' => $request->user()->id,
                'created_at' => now(),
            ]);

            DB::table('payment_proofs')->whereId($id)->update([
                'status' => 'approved',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_note' => '财务已核销并入账',
                'receipt_id' => $receiptId,
                'updated_at' => now(),
            ]);

            OperationLog::record($request->user()->id, '核销转账凭证', '凭证 #'.$proof->id, [
                '对账单' => $statement->id,
                '收款ID' => $receiptId,
                '金额（分）' => (int) $proof->amount_cents,
            ]);
        }, 3);

        return back()->with('message', '转账凭证已核销，并已自动生成正式收款记录。');
    }

    public function reject(Request $request, int $id)
    {
        $data = $request->validate(['reason' => 'required|string|max:200']);
        DB::transaction(function () use ($request, $id, $data) {
            $proof = DB::table('payment_proofs')->lockForUpdate()->find($id);
            abort_unless($proof, 404);
            if ($proof->status !== 'pending') {
                return;
            }
            DB::table('payment_proofs')->whereId($id)->update([
                'status' => 'rejected',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_note' => trim($data['reason']),
                'updated_at' => now(),
            ]);
            OperationLog::record($request->user()->id, '驳回转账凭证', '凭证 #'.$proof->id, ['原因' => trim($data['reason'])]);
        }, 3);

        return back()->with('message', '转账凭证已驳回。');
    }
}
