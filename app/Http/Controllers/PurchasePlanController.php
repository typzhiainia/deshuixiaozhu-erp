<?php

namespace App\Http\Controllers;

use App\Services\Quantity;
use App\Services\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchasePlanController
{
    public function index(Request $request)
    {
        $plans = DB::table('purchase_plans')->where('unit_id', $request->user()->unit_id)
            ->orderByDesc('active')->latest('updated_at')->paginate(20);
        foreach ($plans as $plan) {
            $plan->item_count = count(json_decode($plan->items, true, flags: JSON_THROW_ON_ERROR));
            $plan->next_date = Schedule::nextDeliveryDate($plan->weekday);
        }

        return view('portal', compact('plans') + ['page' => 'plans']);
    }

    public function save(Request $request)
    {
        $unitId = (int) $request->user()->unit_id;
        $unit = DB::table('units')->find($unitId);
        abort_unless($unit, 403);
        $data = $request->validate([
            'plan_id' => 'nullable|integer|min:1',
            'plan_name' => 'required|string|max:80',
            'weekday' => 'nullable|integer|between:1,7',
        ]);
        $items = array_filter(Quantity::fromRequest($request));
        $discountBp = (int) ($unit->discount_bp ?? 10000);
        $priceDate = Schedule::nextDeliveryDate($data['weekday'] ?? null);
        $contracts = \App\Services\Pricing::contractsForUnit($unitId, $priceDate, array_keys($items));
        $products = DB::table('products')->where('active', true)->whereIn('id', array_keys($items))->get(['id', 'price_cents']);
        $available = $products->filter(function ($p) use ($contracts, $discountBp) {
            $contractPrice = $contracts->has($p->id) ? (int) $contracts->get($p->id)->price_cents : null;
            return \App\Services\Pricing::resolve($p->price_cents === null ? null : (int) $p->price_cents, $contractPrice, $discountBp) !== null;
        })->count();
        if (!$items || $available !== count($items)) {
            throw ValidationException::withMessages(['items' => '请为计划选择至少一种当前可订的商品。']);
        }
        $values = [
            'name' => $data['plan_name'], 'weekday' => $data['weekday'] ?? null,
            'items' => json_encode($items, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ];
        if (isset($data['plan_id'])) {
            $plan = DB::table('purchase_plans')->where('unit_id', $unitId)->find($data['plan_id']);
            abort_unless($plan, 404);
            DB::table('purchase_plans')->where('unit_id', $unitId)->whereId($plan->id)->update($values);
        } else {
            DB::table('purchase_plans')->insert($values + ['unit_id' => $unitId, 'created_at' => now()]);
        }

        return redirect('/plans')->with('message', '采购计划已保存。');
    }

    public function setActive(Request $request, int $id)
    {
        $data = $request->validate(['active' => 'required|boolean']);
        $plans = DB::table('purchase_plans')->where('unit_id', $request->user()->unit_id);
        abort_unless((clone $plans)->find($id), 404);
        $plans->whereId($id)->update(['active' => $data['active'], 'updated_at' => now()]);

        return redirect('/plans')->with('message', '采购计划状态已更新。');
    }
}
