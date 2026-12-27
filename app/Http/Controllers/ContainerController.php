<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use Illuminate\Validation\ValidationException;

class ContainerController
{
    public const DEFAULT_CONTAINERS = ['周转筐', '塑料托盘', '保温箱', '水桶'];

    public function index(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'nullable|integer|exists:units,id',
            'container' => 'nullable|string|max:60',
        ]);
        $user = $request->user();
        $isDriver = $user->role === 'driver';
        $allowedUnitIds = $isDriver
            ? DB::table('orders')->where('assigned_driver_id', $user->id)->whereNotNull('unit_id')->distinct()->pluck('unit_id')->map(fn ($id) => (int) $id)->all()
            : null;

        $selectedUnit = isset($data['unit_id']) ? (int) $data['unit_id'] : null;
        if ($isDriver && $selectedUnit !== null && !in_array($selectedUnit, $allowedUnitIds, true)) {
            abort(403);
        }
        $selectedContainer = trim((string) ($data['container'] ?? ''));

        $units = DB::table('units')
            ->when($isDriver, fn ($q) => $q->whereIn('id', $allowedUnitIds ?: [0]))
            ->orderBy('name')
            ->get(['id', 'name']);

        $balances = DB::table('container_movements as m')
            ->join('units as u', 'u.id', '=', 'm.unit_id')
            ->when($isDriver, fn ($q) => $q->whereIn('m.unit_id', $allowedUnitIds ?: [0]))
            ->when($selectedUnit, fn ($q) => $q->where('m.unit_id', $selectedUnit))
            ->when($selectedContainer !== '', fn ($q) => $q->where('m.container_name', $selectedContainer))
            ->groupBy('m.unit_id', 'u.name', 'm.container_name')
            ->selectRaw("
                m.unit_id,
                u.name as unit_name,
                m.container_name,
                SUM(CASE WHEN m.kind = 'lend' THEN m.quantity ELSE 0 END) as lent,
                SUM(CASE WHEN m.kind = 'return' THEN m.quantity ELSE 0 END) as returned,
                SUM(CASE WHEN m.kind = 'lend' THEN m.quantity ELSE -m.quantity END) as outstanding
            ")
            ->orderByDesc('outstanding')
            ->orderBy('u.name')
            ->get();

        $movements = DB::table('container_movements as m')
            ->join('units as u', 'u.id', '=', 'm.unit_id')
            ->join('users as usr', 'usr.id', '=', 'm.user_id')
            ->when($isDriver, fn ($q) => $q->whereIn('m.unit_id', $allowedUnitIds ?: [0]))
            ->when($selectedUnit, fn ($q) => $q->where('m.unit_id', $selectedUnit))
            ->when($selectedContainer !== '', fn ($q) => $q->where('m.container_name', $selectedContainer))
            ->select('m.*', 'u.name as unit_name', 'usr.name as actor')
            ->latest('m.id')
            ->paginate(25)
            ->withQueryString();

        $totalOutstanding = (int) $balances->sum('outstanding');
        $totalLent = (int) $balances->sum('lent');
        $totalReturned = (int) $balances->sum('returned');

        $containerOptions = $balances->pluck('container_name')
            ->merge(self::DEFAULT_CONTAINERS)
            ->unique()
            ->values();

        return view('portal', [
            'page' => 'containers',
            'units' => $units,
            'balances' => $balances,
            'movements' => $movements,
            'selectedUnit' => $selectedUnit,
            'selectedContainer' => $selectedContainer,
            'containerOptions' => $containerOptions,
            'totalOutstanding' => $totalOutstanding,
            'totalLent' => $totalLent,
            'totalReturned' => $totalReturned,
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'required|integer|exists:units,id',
            'container_name' => 'required|string|max:60',
            'kind' => 'required|in:lend,return',
            'quantity' => 'required|integer|min:1|max:100000',
            'occurred_on' => 'required|date_format:Y-m-d',
            'note' => 'nullable|string|max:200',
            'token' => 'required|uuid',
        ]);

        $user = $request->user();
        if ($user->role === 'driver') {
            $hasAssigned = DB::table('orders')
                ->where('assigned_driver_id', $user->id)
                ->where('unit_id', (int) $data['unit_id'])
                ->exists();
            abort_unless($hasAssigned, 403);
        }

        $containerName = trim($data['container_name']);
        if ($containerName === '') {
            $containerName = '周转筐';
        }

        try {
            DB::transaction(function () use ($request, $data, $containerName) {
                $unit = DB::table('units')->lockForUpdate()->find($data['unit_id']);
                abort_unless($unit, 404);
                if (DB::table('container_movements')->where('token', $data['token'])->lockForUpdate()->exists()) {
                    return;
                }
                if ($data['kind'] === 'return') {
                    $outstanding = (int) DB::table('container_movements')
                        ->where('unit_id', $unit->id)
                        ->where('container_name', $containerName)
                        ->selectRaw("COALESCE(SUM(CASE WHEN kind = 'lend' THEN quantity ELSE -quantity END), 0) as balance")
                        ->value('balance');
                    if ((int) $data['quantity'] > $outstanding) {
                        throw ValidationException::withMessages([
                            'quantity' => "收回数量不能超过当前未归还余额（{$outstanding}）。",
                        ]);
                    }
                }
                $id = DB::table('container_movements')->insertGetId([
                    'unit_id' => $unit->id,
                    'container_name' => $containerName,
                    'kind' => $data['kind'],
                    'quantity' => (int) $data['quantity'],
                    'occurred_on' => $data['occurred_on'],
                    'note' => trim((string) ($data['note'] ?? '')),
                    'token' => $data['token'],
                    'user_id' => $request->user()->id,
                    'created_at' => now(),
                ]);
                OperationLog::record(
                    $request->user()->id,
                    $data['kind'] === 'lend' ? '登记周转物发出' : '登记周转物收回',
                    $unit->name.' · '.$containerName.' #'.$id,
                    [
                        '数量' => (int) $data['quantity'],
                        '日期' => $data['occurred_on'],
                        '备注' => trim((string) ($data['note'] ?? '')),
                    ]
                );
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if (!DB::table('container_movements')->where('token', $data['token'])->exists()) {
                throw $e;
            }
        }

        return back()->with('message', ($data['kind'] === 'lend' ? '发出' : '收回').'记录已登记。');
    }
}
