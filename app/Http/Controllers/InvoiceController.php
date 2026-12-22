<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class InvoiceController
{
    private function statementInvoices(Request $request)
    {
        $query = DB::table('statements')->whereNotNull('invoice_path');
        if ($request->user()->role === 'unit_finance') {
            // A consolidated PDF cannot be filtered down to one unit.
            $query->where('subject', 'unit-'.(int) $request->user()->unit_id);
        }
        return $query;
    }

    private function legacyInvoices(Request $request)
    {
        $query = DB::table('invoices')->join('units', 'invoices.unit_id', '=', 'units.id');
        if ($request->user()->role === 'unit_finance') {
            $query->where('invoices.unit_id', $request->user()->unit_id);
        }
        return $query;
    }

    public function invoices(Request $request)
    {
        $data = $request->validate(['period' => 'nullable|date_format:Y-m', 'number' => 'nullable|string|max:80']);
        $legacy = $this->legacyInvoices($request)->selectRaw(
            "invoices.id, number, period, units.name as unit_name, NULL as subject, NULL as amount_cents, invoices.created_at as filed_at, 'legacy' as source"
        );
        $statements = $this->statementInvoices($request)->selectRaw(
            "id, invoice_number as number, period, name as unit_name, subject, invoice_amount_cents as amount_cents, updated_at as filed_at, 'statement' as source"
        );
        $invoices = DB::query()->fromSub($legacy->unionAll($statements), 'archive')
            ->when($data['period'] ?? null, fn ($q, $period) => $q->where('period', $period))
            ->when(filled($data['number'] ?? ''), fn ($q) => \App\Services\Money::whereContains($q, 'number', trim((string) $data['number'])))
            ->orderByDesc('filed_at')->orderBy('source')->orderByDesc('id')->paginate(20)->withQueryString();
        $invoiceOrders = DB::table('invoice_orders')->join('orders','orders.id','=','invoice_orders.order_id')
            ->whereIn('invoice_id', $invoices->where('source','legacy')->pluck('id'))
            ->get(['invoice_id','order_id','number'])->groupBy('invoice_id');
        $unitEntities = collect();
        if ($request->user()->role === 'unit_finance') {
            $month = $data['period'] ?? now()->format('Y-m');
            $unitEntities = DB::table('orders as o')
                ->join('billing_entities as e', 'e.id', '=', 'o.billing_entity_id')
                ->where('o.unit_id', $request->user()->unit_id)
                ->where('o.status', '!=', 'cancelled')
                ->where('o.delivery_date', '>=', $month.'-01')
                ->where('o.delivery_date', '<', \Illuminate\Support\Carbon::parse($month.'-01')->addMonth()->toDateString())
                ->distinct()->get(['e.id', 'e.name']);
        }
        return view('portal', compact('invoices', 'invoiceOrders', 'unitEntities') + ['page' => 'invoices']);
    }

    public function upload(Request $request, Statements $statements)
    {
        $data = $request->validate(['statement_id' => 'required|integer|min:1']);
        return $statements->invoice($request, $data['statement_id']);
    }

    public function download(Request $request, int $id)
    {
        $invoice = $this->legacyInvoices($request)->where('invoices.id',$id)->first(['invoices.path', 'invoices.period']);
        abort_unless($invoice && Storage::disk('local')->exists($invoice->path),404);
        return Storage::disk('local')->download($invoice->path,'发票-'.$invoice->period.'-'.$id.'.pdf',['Content-Type'=>'application/pdf']);
    }

    public function downloadStatement(Request $request, int $id)
    {
        $statement = $this->statementInvoices($request)->find($id);
        abort_unless($statement && Storage::disk('local')->exists($statement->invoice_path), 404);
        return Storage::disk('local')->download($statement->invoice_path, '统一发票-'.$statement->period.'-'.$id.'.pdf', ['Content-Type'=>'application/pdf']);
    }
}
