<?php

namespace App\Http\Controllers;

use App\Services\OrderRecords;
use App\Services\ProductOrder;
use App\Services\Quantity;
use App\Services\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CatalogController
{
    public function catalog(Request $request)
    {
        $data = $request->validate([
            'view' => 'nullable|in:all,frequent,favorites',
            'plan' => 'nullable|integer|min:1',
            'edit_plan' => 'nullable|integer|min:1',
        ]);
        $user = $request->user();
        $unit = DB::table('units')->find($user->unit_id);
        abort_unless($unit, 403);
        $collection = $data['view'] ?? 'all';
        $pricedProductIds = DB::table('contract_prices')
            ->where('unit_id', $unit->id)
            ->where('effective_on', '<=', Schedule::firstDay())
            ->select('product_id');
        $products = ProductOrder::apply(
            DB::table('products')->where('active', true)->where(function ($q) use ($pricedProductIds) {
                $q->whereNotNull('price_cents')->orWhereIn('id', $pricedProductIds);
            })
        )->get(['id','name','category','spec','measure','image']);
        $favorites = DB::table('product_favorites')->where('user_id', $user->id)->pluck('product_id')->flip();
        $frequencies = DB::table('order_lines as l')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('o.unit_id', $unit->id)->where('o.status', '!=', 'cancelled')->where('l.requested', '>', 0)
            ->groupBy('l.product_id')->selectRaw('l.product_id, COUNT(*) AS frequency')->pluck('frequency', 'l.product_id');

        $repeat = $request->filled('repeat') ? OrderRecords::findFor($user, (int) $request->query('repeat')) : null;
        $quantities = $repeat
            ? DB::table('order_lines')->where('order_id', $repeat->id)->pluck('requested', 'product_id')->map(fn ($value) => Quantity::show($value))
            : collect();
        $planId = $data['edit_plan'] ?? $data['plan'] ?? null;
        $editingPlan = isset($data['edit_plan']);
        $plan = null;
        $suggestedDate = Schedule::firstDay();
        if ($planId !== null) {
            $plan = DB::table('purchase_plans')->where('unit_id', $unit->id)->find($planId);
            abort_unless($plan && ($editingPlan || $plan->active), 404);
            $quantities = collect(json_decode($plan->items, true, flags: JSON_THROW_ON_ERROR))->map(fn ($value) => Quantity::show($value));
            $suggestedDate = Schedule::nextDeliveryDate($plan->weekday);
        }

        $sites = DB::table('delivery_sites')->where('unit_id', $unit->id)->where('active', true)->orderBy('name')->get();
        $latestOrder = DB::table('orders')->where('unit_id', $unit->id)
            ->whereIn('status', ['submitted', 'delivered'])
            ->orderByDesc('id')->first();
        return view('portal', compact('unit', 'products', 'quantities', 'repeat', 'sites', 'favorites',
            'frequencies', 'collection', 'plan', 'editingPlan', 'suggestedDate', 'latestOrder') + ['page' => 'catalog']);
    }

    public function favorite(Request $request, int $id)
    {
        $data = $request->validate(['favorite' => 'required|boolean']);
        $product = DB::table('products')->where('active', true)->find($id);
        abort_unless($product, 404);

        $key = ['user_id' => $request->user()->id, 'product_id' => $id];
        if ($data['favorite']) {
            DB::table('product_favorites')->insertOrIgnore($key);
        } else {
            DB::table('product_favorites')->where($key)->delete();
        }

        return response()->json(['favorite' => (bool) $data['favorite']]);
    }

    public function productImage(string $file)
    {
        $extension = pathinfo($file, PATHINFO_EXTENSION);
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $disk = Storage::disk('local');
        $path = 'product-images/'.$file;
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => $types[$extension],
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
