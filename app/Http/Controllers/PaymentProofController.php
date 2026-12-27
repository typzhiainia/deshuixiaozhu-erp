<?php

namespace App\Http\Controllers;

use App\Services\Money;
use App\Services\OperationLog;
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

        if (!str_starts_with($statement->subject, 'unit-')) {
            throw ValidationException::withMessages(['proof' => '合并结算主体对账单暂不支持上传单店转账凭证，请联系供货方财务直接登记收款。']);
        }
        $unitId = (int) substr($statement->subject, 5);
        abort_unless($unitId > 0, 422);

        $cents = Money::parse($data['amount']);
        $disk = Storage::disk('local');
        $path = $request->file('proof')->storeAs('payment-proofs', Str::uuid().'.'.$request->file('proof')->extension(), 'local');
        if (!$path) {
            throw ValidationException::withMessages(['proof' => '转账水单上传失败，请重试。']);
        }

        try {
            DB::transaction(function () use ($user, $statementId, $unitId, $cents, $path, $data) {
                $lockedStatement = DB::table('statements')->lockForUpdate()->find($statementId);
                abort_unless($lockedStatement, 404);
                if ($user->role === 'unit_finance') {
                    abort_unless($lockedStatement->subject === 'unit-'.$user->unit_id, 403);
                }
                if (!str_starts_with($lockedStatement->subject, 'unit-')) {
                    throw ValidationException::withMessages(['proof' => '合并结算主体对账单暂不支持上传单店转账凭证，请联系供货方财务直接登记收款。']);
                }

                $id = DB::table('payment_proofs')->insertGetId([
                    'statement_id' => $lockedStatement->id,
                    'unit_id' => $unitId,
                    'amount_cents' => $cents,
                    'file_path' => $path,
                    'note' => trim((string) ($data['note'] ?? '')),
                    'status' => 'pending',
                    'submitted_by' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                OperationLog::record($user->id, '上传转账凭证', '对账单 #'.$lockedStatement->id, [
                    '凭证ID' => $id,
                    '金额（分）' => $cents,
                ]);
            }, 3);
        } catch (\Throwable $e) {
            $disk->delete($path);
            throw $e;
        }

        return back()->with('message', '转账凭证已上传，等待供货方财务核销。');
    }

    public function download(Request $request, int $id)
    {
        $proof = DB::table('payment_proofs as p')
            ->join('statements as s', 's.id', '=', 'p.statement_id')
            ->where('p.id', $id)
            ->select('p.*', 's.subject as statement_subject')
            ->first();
        abort_unless($proof && str_starts_with($proof->file_path, 'payment-proofs/') && !str_contains($proof->file_path, '..'), 404);
        $user = $request->user();
        if ($user->role === 'unit_finance') {
            abort_unless($proof->statement_subject === 'unit-'.$user->unit_id, 403);
        }
        $disk = Storage::disk('local');
        abort_unless($disk->exists($proof->file_path), 404);
        return $disk->response($proof->file_path, null, ['X-Content-Type-Options' => 'nosniff']);
    }

    public function approve(Request $request, int $id)
    {
        $token = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5('proof:'.$id), 4));
        try {
            DB::transaction(function () use ($request, $id, $token) {
                $statementId = DB::table('payment_proofs')->whereId($id)->value('statement_id');
                abort_unless($statementId, 404);
                $statement = DB::table('statements')->lockForUpdate()->find($statementId);
                abort_unless($statement, 404);
                $proof = DB::table('payment_proofs')->lockForUpdate()->find($id);
                abort_unless($proof && (int) $proof->statement_id === (int) $statement->id, 404);
                if ($proof->status !== 'pending') {
                    throw ValidationException::withMessages(['proof' => '该转账凭证已处理，请刷新页面。']);
                }

                $alreadyPaid = (int) DB::table('receipts')
                    ->where('period', $statement->period)
                    ->whereNull('voided_at')
                    ->where(function ($query) use ($statement) {
                        $query->where('statement_id', $statement->id);
                        if (str_starts_with($statement->subject, 'unit-')) {
                            $query->orWhere(fn ($q) => $q->whereNull('statement_id')->where('unit_id', substr($statement->subject, 5)));
                        }
                    })
                    ->selectRaw('COALESCE(SUM(amount_cents + write_off_cents), 0) as total')
                    ->value('total');
                $remaining = max(0, (int) $statement->amount_cents - $alreadyPaid);
                if ((int) $proof->amount_cents > $remaining) {
                    throw ValidationException::withMessages([
                        'proof' => '核销金额 '.\App\Services\Billing::show((int) $proof->amount_cents).' 超过对账单当前待收余额 '.\App\Services\Billing::show($remaining).'，请核对后驳回或先作废重复收款。',
                    ]);
                }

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
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if (!DB::table('receipts')->where('token', $token)->exists()) {
                throw $e;
            }
        }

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
