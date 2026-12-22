<?php

namespace App\Http\Controllers;

use App\Services\Money;
use App\Services\OperationLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UpstreamSupplierController
{
    public function index(Request $request)
    {
        $data = $request->validate(['q' => 'nullable|string|max:120']);
        $keyword = $data['q'] ?? '';
        $suppliers = DB::table('upstream_suppliers')->when($keyword !== '', fn ($query) =>
            $query->where(function ($match) use ($keyword) {
                Money::whereContains($match, 'name', $keyword);
                Money::whereContains($match, 'category', $keyword, 'or');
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

        try {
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
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => '供应商名称已存在，请更换后重试。']);
        }

        return back()->with('message', '供应商资料已保存。');
    }
}
