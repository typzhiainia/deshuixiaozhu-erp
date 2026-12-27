<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TraceController
{
    public const DOC_TYPES = ['营业执照', '食品经营许可证', '农残检测报告', '质检合格证', '其他资质'];

    public function publicTrace(string $lot)
    {
        $cleanLot = trim($lot);
        abort_unless($cleanLot !== '' && strlen($cleanLot) <= 80, 404);

        $batches = DB::table('delivery_batches as b')
            ->join('order_lines as l', 'l.id', '=', 'b.order_line_id')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->leftJoin('products as p', 'p.id', '=', 'l.product_id')
            ->leftJoin('upstream_suppliers as s', 's.id', '=', 'p.default_supplier_id')
            ->where('b.lot', $cleanLot)
            ->where('o.status', '!=', 'cancelled')
            ->select('b.id', 'b.lot', 'b.quantity', 'b.expires_on', 'l.name as product_name', 'l.spec', 'l.measure', 'o.delivery_date', 's.id as supplier_id', 's.name as supplier_name')
            ->get();

        $supplierIds = $batches->pluck('supplier_id')->filter()->unique()->values();
        $certs = $supplierIds->isNotEmpty()
            ? DB::table('supplier_certificates')
                ->whereIn('supplier_id', $supplierIds)
                ->orderBy('expires_on')
                ->get(['id', 'supplier_id', 'doc_type', 'expires_on'])
            : collect();

        return view('trace', [
            'lot' => $cleanLot,
            'batches' => $batches,
            'certs' => $certs,
        ]);
    }

    public function label(Request $request, int $id)
    {
        $batch = DB::table('delivery_batches as b')
            ->join('order_lines as l', 'l.id', '=', 'b.order_line_id')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->leftJoin('units as u', 'u.id', '=', 'o.unit_id')
            ->where('b.id', $id)
            ->select('b.*', 'l.order_id', 'l.name as product_name', 'l.spec', 'l.measure', 'o.number', 'o.unit_name', 'o.delivery_date', 'u.route_name')
            ->first();
        abort_unless($batch, 404);
        \App\Services\OrderRecords::findFor($request->user(), (int) $batch->order_id, false);

        return view('label-print', ['batch' => $batch]);
    }

    public function certificates(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'nullable|integer|exists:upstream_suppliers,id',
            'filter' => 'nullable|in:expiring,expired',
        ]);
        $selectedSupplier = isset($data['supplier_id']) ? (int) $data['supplier_id'] : null;
        $filter = $data['filter'] ?? '';
        $today = today()->toDateString();
        $soon = today()->addDays(30)->toDateString();

        $suppliers = DB::table('upstream_suppliers')->orderByDesc('active')->orderBy('name')->get(['id', 'name', 'active']);
        $certs = DB::table('supplier_certificates as c')
            ->join('upstream_suppliers as s', 's.id', '=', 'c.supplier_id')
            ->when($selectedSupplier, fn ($q) => $q->where('c.supplier_id', $selectedSupplier))
            ->when($filter === 'expiring', fn ($q) => $q->whereNotNull('c.expires_on')->whereBetween('c.expires_on', [$today, $soon]))
            ->when($filter === 'expired', fn ($q) => $q->whereNotNull('c.expires_on')->where('c.expires_on', '<', $today))
            ->select('c.*', 's.name as supplier_name')
            ->orderByRaw('CASE WHEN c.expires_on IS NULL THEN 1 ELSE 0 END')
            ->orderBy('c.expires_on')
            ->paginate(25)
            ->withQueryString();

        $expiringCount = DB::table('supplier_certificates')->whereNotNull('expires_on')->whereBetween('expires_on', [$today, $soon])->count();
        $expiredCount = DB::table('supplier_certificates')->whereNotNull('expires_on')->where('expires_on', '<', $today)->count();

        return view('portal', [
            'page' => 'certificates',
            'suppliers' => $suppliers,
            'certs' => $certs,
            'selectedSupplier' => $selectedSupplier,
            'filter' => $filter,
            'expiringCount' => $expiringCount,
            'expiredCount' => $expiredCount,
        ]);
    }

    public function storeCertificate(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:upstream_suppliers,id',
            'doc_type' => 'required|string|max:40',
            'doc_no' => 'nullable|string|max:80',
            'expires_on' => 'nullable|date_format:Y-m-d',
            'note' => 'nullable|string|max:200',
            'file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp|max:5120',
        ]);

        $path = null;
        if ($file = $request->file('file')) {
            $path = $file->storeAs('supplier-certs', Str::uuid().'.'.$file->extension(), 'local');
        }

        $id = DB::table('supplier_certificates')->insertGetId([
            'supplier_id' => (int) $data['supplier_id'],
            'doc_type' => trim($data['doc_type']),
            'doc_no' => trim((string) ($data['doc_no'] ?? '')),
            'expires_on' => $data['expires_on'] ?: null,
            'file_path' => $path,
            'note' => trim((string) ($data['note'] ?? '')),
            'user_id' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        OperationLog::record($request->user()->id, '上传供应商资质', '资质 #'.$id, [
            '类型' => trim($data['doc_type']),
            '有效期' => $data['expires_on'] ?: '长期',
        ]);

        return back()->with('message', '资质证照已保存。');
    }

    public function downloadCertificate(int $id)
    {
        $cert = DB::table('supplier_certificates')->find($id);
        abort_unless($cert && $cert->file_path && str_starts_with($cert->file_path, 'supplier-certs/') && !str_contains($cert->file_path, '..'), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($cert->file_path), 404);
        return $disk->response($cert->file_path, null, ['X-Content-Type-Options' => 'nosniff']);
    }
}
