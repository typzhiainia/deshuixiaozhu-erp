<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use App\Services\Quantity;
use Illuminate\Http\Request;
use App\Services\OrderRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class Supplier
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'tab' => 'nullable|in:entities,sites,prices,batches,logs',
            'actor' => 'nullable|string|max:80',
            'target' => 'nullable|string|max:120',
            'lot' => 'nullable|string|max:80',
        ]);
        $lot = $data['lot'] ?? null;
        $activeTab = $data['tab']
            ?? ($lot !== null || $request->has('batch_page') ? 'batches'
            : ($request->has('price_page') ? 'prices'
            : ($request->has('log_page') ? 'logs' : 'entities')));

        $tabCounts = [
            'entities' => DB::table('billing_entities')->count(),
            'sites' => DB::table('delivery_sites')->count(),
            'prices' => DB::table('contract_prices')->count(),
            'batches' => DB::table('delivery_batches')->count(),
            'logs' => DB::table('operation_logs')->count(),
        ];

        $units = in_array($activeTab, ['entities', 'sites', 'prices'], true)
            ? DB::table('units')->orderBy('name')->get()
            : collect();
        $products = $activeTab === 'prices'
            ? DB::table('products')->orderBy('name')->get()
            : collect();
        $entities = $activeTab === 'entities'
            ? DB::table('billing_entities')->orderBy('name')->get()
            : collect();
        $sites = $activeTab === 'sites'
            ? DB::table('delivery_sites as s')->join('units as u', 'u.id', '=', 's.unit_id')
                ->select('s.*', 'u.name as unit_name')->orderBy('s.id')->get()
            : collect();
        $prices = $activeTab === 'prices'
            ? DB::table('contract_prices as c')->join('units as u', 'u.id', '=', 'c.unit_id')
                ->join('products as p', 'p.id', '=', 'c.product_id')
                ->select('c.*', 'u.name as unit_name', 'p.name as product_name')
                ->latest('c.effective_on')->paginate(20, ['*'], 'price_page')->withQueryString()
            : null;
        $batches = $activeTab === 'batches'
            ? DB::table('delivery_batches as b')
                ->join('order_lines as l', 'l.id', '=', 'b.order_line_id')
                ->join('orders as o', 'o.id', '=', 'l.order_id')
                ->when($lot !== null && $lot !== '', fn ($query) => $query->where('b.lot', $lot))
                ->select('b.*', 'l.name', 'l.measure', 'o.number', 'o.id as order_id', 'o.unit_name', 'o.delivery_date')
                ->latest('b.id')->paginate(20, ['*'], 'batch_page')->withQueryString()
            : null;
        $logs = $activeTab === 'logs'
            ? DB::table('operation_logs as l')->join('users as u', 'u.id', '=', 'l.user_id')
                ->when(filled($data['actor'] ?? null), fn($q) => $q->where(function ($sub) use ($data) {
                    $term = '%'.$data['actor'].'%';
                    $sub->whereLike('u.name', $term)->orWhereLike('u.username', $term);
                }))
                ->when(filled($data['target'] ?? null), fn($q) => $q->whereLike('l.target', '%'.$data['target'].'%'))
                ->select('u.username', 'l.*', 'u.name as actor')->latest('l.id')->paginate(20, ['*'], 'log_page')->withQueryString()
            : null;

        return view('portal', compact('activeTab', 'tabCounts', 'lot', 'units', 'products', 'entities', 'sites', 'prices', 'batches', 'logs') + ['page' => 'supplier']);
    }

    public function entity(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:120|unique:billing_entities,name']);
        DB::transaction(function () use ($data, $request) {
            $id = DB::table('billing_entities')->insertGetId($data);
            OperationLog::record($request->user()->id, '新增结算主体', '主体 #'.$id, ['新增' => $data]);
        });
        return back()->with('message', '结算主体已新增。');
    }

    public function assign(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'required|exists:units,id',
            'billing_entity_id' => 'nullable|exists:billing_entities,id',
        ]);
        DB::transaction(function () use ($data, $request) {
            $unit = DB::table('units')->lockForUpdate()->find($data['unit_id']);
            $next = $data['billing_entity_id'] ?? null;
            DB::table('units')->whereId($unit->id)->update(['billing_entity_id' => $next]);
            OperationLog::record($request->user()->id, '修改结算主体', $unit->name, [
                '原值' => $unit->billing_entity_id, '新值' => $next,
            ]);
        });
        return back()->with('message', '结算主体已更新，适用于后续新订单。');
    }

    public function site(Request $request)
    {
        $id = $request->integer('id');
        $data = $request->validate([
            'id' => 'nullable|exists:delivery_sites,id',
            'unit_id' => 'required|exists:units,id',
            'name' => ['required', 'string', 'max:100', Rule::unique('delivery_sites')->where('unit_id', $request->integer('unit_id'))->ignore($id)],
            'contact' => 'required|string|max:60', 'phone' => 'required|string|max:40',
            'address' => 'required|string|max:220', 'active' => 'required|boolean',
        ]);
        unset($data['id']);
        DB::transaction(function () use ($data, $id, $request) {
            $original = $id ? DB::table('delivery_sites')->lockForUpdate()->find($id) : null;
            if ($id) {
                abort_unless($original && (int) $original->unit_id === (int) $data['unit_id'], 404);
                DB::table('delivery_sites')->whereId($id)->update($data);
            } else {
                $id = DB::table('delivery_sites')->insertGetId($data);
            }
            OperationLog::record($request->user()->id, '保存收货点', '收货点 #'.$id, ['原值' => $original, '新值' => $data]);
        });
        return back()->with('message', '收货点已保存。');
    }

    public function price(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'required|exists:units,id', 'product_id' => 'required|exists:products,id',
            'effective_on' => 'required|date_format:Y-m-d', 'price' => 'required', 'reason' => 'required|string|max:200',
        ]);
        $keys = array_intersect_key($data, array_flip(['unit_id', 'product_id', 'effective_on']));
        $price = Quantity::parse($data['price']);
        DB::transaction(function () use ($keys, $price, $request, $data) {
            $unit = DB::table('units')->lockForUpdate()->find($keys['unit_id']);
            $old = DB::table('contract_prices')->where($keys)->value('price_cents');
            DB::table('contract_prices')->updateOrInsert($keys, ['price_cents' => $price]);
            OperationLog::record($request->user()->id, '维护合同价', $unit->name, $keys + [
                '原单价（分）' => $old, '新单价（分）' => $price, '原因' => $data['reason'],
            ]);
        });
        return back()->with('message', '合同价已保存。');
    }

    public function batch(Request $request, int $id)
    {
        $data = $request->validate([
            'line_id' => 'required|integer', 'lot' => 'required|string|max:80',
            'quantity' => 'required', 'expires_on' => 'required|date_format:Y-m-d',
            'pdf' => 'nullable|file|mimes:pdf|max:10240',
        ]);
        $qty = Quantity::parse($data['quantity']);
        if (!$qty) throw ValidationException::withMessages(['quantity' => '批次数量须大于零。']);
        $path = null;
        $disk = Storage::disk('local');
        if ($request->hasFile('pdf')) {
            $path = $request->file('pdf')->storeAs('batch-documents', Str::uuid().'.pdf', 'local');
            if (!$path) throw ValidationException::withMessages(['pdf' => '凭证保存失败。']);
        }
        try {
            DB::transaction(function () use ($request, $id, $data, $qty, $path) {
                $order = $this->editableOrder($request, $id);
                $line = DB::table('order_lines')->where('order_id', $id)->where('requested', '>', 0)->find($data['line_id']);
                abort_unless($line, 404);
                if ($data['expires_on'] < $order->delivery_date) {
                    throw ValidationException::withMessages(['expires_on' => '有效期不得早于送货日期。']);
                }
                $record = ['order_line_id' => $line->id, 'lot' => $data['lot'], 'quantity' => $qty,
                    'expires_on' => $data['expires_on'], 'document_path' => $path];
                $batch = DB::table('delivery_batches')->insertGetId($record);
                OperationLog::record($request->user()->id, '登记配送批次', '批次 #'.$batch, $record);
            }, 3);
        } catch (\Throwable $error) {
            if ($path) $disk->delete($path);
            throw $error;
        }
        return back()->with('message', '配送批次已登记。');
    }

    public function removeBatch(Request $request, int $id, int $batch)
    {
        $data = $request->validate(['reason' => 'required|string|max:200']);
        DB::transaction(function () use ($request, $id, $batch, $data) {
            $this->editableOrder($request, $id);
            $record = DB::table('delivery_batches')->whereIn('order_line_id',
                DB::table('order_lines')->where('order_id', $id)->select('id'))->find($batch);
            abort_unless($record, 404);
            DB::table('delivery_batches')->whereId($batch)->delete();
            OperationLog::record($request->user()->id, '撤销配送批次', '批次 #'.$batch,
                ['原值' => $record, '原因' => $data['reason']]);
        }, 3);
        return back()->with('message', '批次已撤销，原记录保留在操作日志。');
    }

    private function editableOrder(Request $request, int $id): object
    {
        $order = OrderRecords::findFor($request->user(), $id, true);
        if ($order->statement_id || $order->status === 'cancelled') {
            throw ValidationException::withMessages(['lot' => '已确认对账或已撤销的订单无法修改批次。']);
        }
        return $order;
    }

    public function document(Request $request, int $id)
    {
        $path = DB::table('delivery_batches')->join('order_lines', 'order_lines.id', '=', 'delivery_batches.order_line_id')
            ->whereIn('order_lines.order_id', OrderRecords::visibleTo($request->user())->select('id'))
            ->where('delivery_batches.id', $id)->value('document_path');
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->download($path, '批次凭证-'.$id.'.pdf');
    }
}
