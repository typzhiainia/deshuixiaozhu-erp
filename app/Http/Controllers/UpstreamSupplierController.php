<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UpstreamSupplierController
{
    public function index(Request $request)
    {
        $data = $request->validate(['q' => 'nullable|string|max:120']);
        $keyword = $data['q'] ?? '';
        $suppliers = DB::table('upstream_suppliers')->when($keyword !== '', fn ($query) =>
            $query->where(function ($match) use ($keyword) {
                $match->whereLike('name', '%'.$keyword.'%')->orWhereLike('category', '%'.$keyword.'%');
            })
        )->orderByDesc('active')->orderBy('name')->paginate(20)->withQueryString();

        return view('portal', compact('suppliers', 'keyword') + ['page' => 'upstream']);
    }

    public function save(Request $request, ?int $id = null)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('upstream_suppliers')->ignore($id)],
            'category' => 'required|string|max:100', 'contact' => 'nullable|string|max:60',
            'phone' => 'nullable|string|max:40', 'note' => 'nullable|string|max:500', 'active' => 'required|boolean',
        ]);

        DB::transaction(function () use ($request, $data, $id) {
            $values = $data + ['updated_at' => now()];
            if ($id === null) {
                $id = DB::table('upstream_suppliers')->insertGetId($values + ['created_at' => now()]);
                $before = null;
            } else {
                $before = DB::table('upstream_suppliers')->lockForUpdate()->find($id);
                abort_unless($before, 404);
                DB::table('upstream_suppliers')->whereId($id)->update($values);
            }

            OperationLog::record($request->user()->id, '保存上游供应商', '上游供应商 #'.$id, [
                '原值' => $before, '新值' => $data,
            ]);
        }, 3);

        return back()->with('message', '供应商资料已保存。');
    }
}
