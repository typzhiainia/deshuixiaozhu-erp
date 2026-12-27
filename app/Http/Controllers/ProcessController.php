<?php

namespace App\Http\Controllers;

use App\Services\Inventory;
use App\Services\Money;
use App\Services\OperationLog;
use App\Services\Quantity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProcessController
{
    public function index(Request $request)
    {
        $warehouses = DB::table('warehouses')->where('active', true)->orderByDesc('is_default')->orderBy('id')->get();
        $products = DB::table('products')->orderByDesc('active')->orderBy('name')->get();

        $recipes = DB::table('process_recipes')->orderByDesc('active')->orderByDesc('id')->get();
        $recipeLines = DB::table('process_recipe_lines as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->whereIn('l.recipe_id', $recipes->pluck('id')->all())
            ->select('l.*', 'p.name', 'p.spec', 'p.measure')
            ->orderBy('l.id')
            ->get()
            ->groupBy('recipe_id');

        $orders = DB::table('process_orders as po')
            ->join('warehouses as iw', 'iw.id', '=', 'po.input_warehouse_id')
            ->join('warehouses as ow', 'ow.id', '=', 'po.output_warehouse_id')
            ->join('users as u', 'u.id', '=', 'po.user_id')
            ->leftJoin('process_recipes as r', 'r.id', '=', 'po.recipe_id')
            ->select('po.*', 'iw.name as input_wh_name', 'ow.name as output_wh_name', 'u.name as actor', 'r.name as recipe_name')
            ->orderByDesc('po.id')
            ->paginate(20)
            ->withQueryString();

        $orderLines = DB::table('process_order_lines as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->whereIn('l.process_order_id', $orders->pluck('id')->all())
            ->select('l.*', 'p.name', 'p.spec', 'p.measure')
            ->orderBy('l.id')
            ->get()
            ->groupBy('process_order_id');

        $activeCount = DB::table('process_orders')->whereNull('voided_at')->count();
        $totalExtraCost = (int) DB::table('process_orders')->whereNull('voided_at')->sum('extra_cost_cents');
        $avgYieldBp = (int) round((float) (DB::table('process_orders')->whereNull('voided_at')->where('yield_rate_bp', '>', 0)->avg('yield_rate_bp') ?? 0));

        return view('portal', [
            'page' => 'processing',
            'warehouses' => $warehouses,
            'products' => $products,
            'recipes' => $recipes,
            'recipeLines' => $recipeLines,
            'orders' => $orders,
            'orderLines' => $orderLines,
            'activeCount' => $activeCount,
            'totalExtraCost' => $totalExtraCost,
            'avgYieldBp' => $avgYieldBp,
        ]);
    }

    public function storeRecipe(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'note' => 'nullable|string|max:200',
            'inputs' => 'required|array|min:1|max:20',
            'inputs.*.product_id' => 'required|integer|distinct|exists:products,id',
            'inputs.*.quantity' => ['required', 'numeric', 'min:0.01', 'regex:/^\d{1,6}(\.\d{1,2})?$/D'],
            'outputs' => 'required|array|min:1|max:20',
            'outputs.*.product_id' => 'required|integer|distinct|exists:products,id',
            'outputs.*.quantity' => ['required', 'numeric', 'min:0.01', 'regex:/^\d{1,6}(\.\d{1,2})?$/D'],
            'outputs.*.cost_weight' => 'nullable|integer|min:1|max:10000',
        ]);

        DB::transaction(function () use ($request, $data) {
            $recipeId = DB::table('process_recipes')->insertGetId([
                'name' => trim($data['name']),
                'note' => trim((string) ($data['note'] ?? '')),
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($data['inputs'] as $row) {
                DB::table('process_recipe_lines')->insert([
                    'recipe_id' => $recipeId,
                    'direction' => 'input',
                    'product_id' => (int) $row['product_id'],
                    'quantity' => Quantity::parse($row['quantity']),
                    'cost_weight' => 100,
                ]);
            }
            foreach ($data['outputs'] as $row) {
                DB::table('process_recipe_lines')->insert([
                    'recipe_id' => $recipeId,
                    'direction' => 'output',
                    'product_id' => (int) $row['product_id'],
                    'quantity' => Quantity::parse($row['quantity']),
                    'cost_weight' => (int) ($row['cost_weight'] ?? 100),
                ]);
            }

            OperationLog::record($request->user()->id, '新增加工配方', trim($data['name']), [
                '配方ID' => $recipeId,
                '投入数' => count($data['inputs']),
                '产出数' => count($data['outputs']),
            ]);
        }, 3);

        return redirect('/admin/processing#recipes')->with('message', '加工/拆零配方已保存。');
    }

    public function toggleRecipe(Request $request, int $id)
    {
        $recipe = DB::table('process_recipes')->find($id);
        abort_unless($recipe, 404);
        $next = !$recipe->active;
        DB::table('process_recipes')->where('id', $id)->update(['active' => $next, 'updated_at' => now()]);
        OperationLog::record($request->user()->id, $next ? '启用加工配方' : '停用加工配方', $recipe->name, ['配方ID' => $id]);

        return redirect('/admin/processing#recipes')->with('message', $next ? '配方已启用。' : '配方已停用。');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|uuid',
            'recipe_id' => 'nullable|integer|exists:process_recipes,id',
            'input_warehouse_id' => 'required|integer|exists:warehouses,id',
            'output_warehouse_id' => 'required|integer|exists:warehouses,id',
            'occurred_on' => 'required|date_format:Y-m-d',
            'extra_cost' => ['nullable', 'numeric', 'min:0', 'regex:/^\d{1,6}(\.\d{1,2})?$/D'],
            'note' => 'nullable|string|max:200',
            'inputs' => 'required|array|min:1|max:20',
            'inputs.*.product_id' => 'required|integer|distinct|exists:products,id',
            'inputs.*.quantity' => ['required', 'numeric', 'min:0.01', 'regex:/^\d{1,6}(\.\d{1,2})?$/D'],
            'outputs' => 'required|array|min:1|max:20',
            'outputs.*.product_id' => 'required|integer|distinct|exists:products,id',
            'outputs.*.quantity' => ['required', 'numeric', 'min:0.01', 'regex:/^\d{1,6}(\.\d{1,2})?$/D'],
            'outputs.*.cost_weight' => 'nullable|integer|min:1|max:10000',
        ], [
            'inputs.*.product_id.distinct' => '投入原料存在重复商品，请合并数量后提交。',
            'outputs.*.product_id.distinct' => '产出成品存在重复商品，请合并数量后提交。',
        ]);

        $actor = $request->user()->id;
        $inWhId = (int) $data['input_warehouse_id'];
        $outWhId = (int) $data['output_warehouse_id'];
        $extraCostCents = isset($data['extra_cost']) && trim((string) $data['extra_cost']) !== ''
            ? Money::parse($data['extra_cost'], 'extra_cost', '附加加工费')
            : 0;
        $note = trim((string) ($data['note'] ?? ''));

        $order = DB::transaction(function () use ($data, $actor, $inWhId, $outWhId, $extraCostCents, $note) {
            $existing = DB::table('process_orders')->where('token', $data['token'])->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            $whIds = array_values(array_unique([$inWhId, $outWhId]));
            sort($whIds);
            $warehouses = DB::table('warehouses')->whereIn('id', $whIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $inWh = $warehouses->get($inWhId);
            $outWh = $warehouses->get($outWhId);
            if (!$inWh?->active || !$outWh?->active) {
                throw ValidationException::withMessages(['input_warehouse_id' => '领料仓与入库仓均须为启用状态。']);
            }

            $allProductIds = array_unique(array_merge(
                array_map(fn ($r) => (int) $r['product_id'], $data['inputs']),
                array_map(fn ($r) => (int) $r['product_id'], $data['outputs'])
            ));
            sort($allProductIds);
            $products = DB::table('products')->whereIn('id', $allProductIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $number = 'JG'.str_replace('-', '', $data['occurred_on']).'-'.strtoupper(Str::random(6));
            $orderId = DB::table('process_orders')->insertGetId([
                'number' => $number,
                'recipe_id' => !empty($data['recipe_id']) ? (int) $data['recipe_id'] : null,
                'input_warehouse_id' => $inWhId,
                'output_warehouse_id' => $outWhId,
                'occurred_on' => $data['occurred_on'],
                'extra_cost_cents' => $extraCostCents,
                'note' => $note,
                'token' => $data['token'],
                'user_id' => $actor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $lineNote = trim('加工单 '.$number.' '.$note);
            $inputCostCents = 0;
            $inputQty = 0;
            foreach ($data['inputs'] as $idx => $row) {
                $pid = (int) $row['product_id'];
                $qty = Quantity::parse($row['quantity']);
                $product = $products->get($pid);

                $tok = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($data['token'].':in:'.$idx.':'.$pid), 4));
                $val = Inventory::move($product, $inWhId, 'process_out', -$qty, null, $actor, [
                    'token' => $tok,
                    'note' => $lineNote,
                ]);
                $costCents = -$val;
                $unitCost = Inventory::unitCostCents($costCents, $qty);
                $inputCostCents += $costCents;
                $inputQty += $qty;

                DB::table('process_order_lines')->insert([
                    'process_order_id' => $orderId,
                    'direction' => 'input',
                    'product_id' => $pid,
                    'quantity' => $qty,
                    'cost_cents' => $costCents,
                    'unit_cost_cents' => $unitCost,
                    'cost_weight' => 100,
                    'created_at' => now(),
                ]);
            }

            $totalCostCents = $inputCostCents + $extraCostCents;
            $outputQty = 0;
            $weights = [];
            foreach ($data['outputs'] as $idx => $row) {
                $qty = Quantity::parse($row['quantity']);
                $w = max(1, (int) ($row['cost_weight'] ?? 100));
                $outputQty += $qty;
                $weights[$idx] = ['qty' => $qty, 'score' => $qty * $w, 'weight' => $w];
            }
            $totalScore = array_sum(array_column($weights, 'score'));
            $allocated = 0;
            $lastIdx = array_key_last($data['outputs']);

            foreach ($data['outputs'] as $idx => $row) {
                $pid = (int) $row['product_id'];
                $qty = $weights[$idx]['qty'];
                $w = $weights[$idx]['weight'];
                $product = $products->get($pid);

                // Distribute exact cents across outputs so sum(output_cost) === total_cost_cents.
                if ($idx === $lastIdx) {
                    $costCents = $totalCostCents - $allocated;
                } else {
                    $costCents = intdiv($totalCostCents * $weights[$idx]['score'] + intdiv($totalScore, 2), $totalScore);
                    $allocated += $costCents;
                }
                $unitCost = Inventory::unitCostCents($costCents, $qty);

                $tok = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($data['token'].':out:'.$idx.':'.$pid), 4));
                Inventory::move($product, $outWhId, 'process_in', $qty, $costCents, $actor, [
                    'token' => $tok,
                    'unit_cost_cents' => $unitCost,
                    'note' => $lineNote,
                ]);

                DB::table('process_order_lines')->insert([
                    'process_order_id' => $orderId,
                    'direction' => 'output',
                    'product_id' => $pid,
                    'quantity' => $qty,
                    'cost_cents' => $costCents,
                    'unit_cost_cents' => $unitCost,
                    'cost_weight' => $w,
                    'created_at' => now(),
                ]);
            }

            $yieldRateBp = $inputQty > 0 ? min(99999, (int) round($outputQty * 10000 / $inputQty)) : 0;

            DB::table('process_orders')->where('id', $orderId)->update([
                'input_cost_cents' => $inputCostCents,
                'total_cost_cents' => $totalCostCents,
                'input_qty' => $inputQty,
                'output_qty' => $outputQty,
                'yield_rate_bp' => $yieldRateBp,
                'updated_at' => now(),
            ]);

            OperationLog::record($actor, '创建加工拆零单', $number, [
                '领料仓' => $inWh->name,
                '入库仓' => $outWh->name,
                '领料成本(分)' => $inputCostCents,
                '附加费用(分)' => $extraCostCents,
                '总成本(分)' => $totalCostCents,
                '出成率(bp)' => $yieldRateBp,
            ]);

            return DB::table('process_orders')->find($orderId);
        }, 3);

        $yieldText = number_format(((int) $order->yield_rate_bp) / 100, 2);
        return redirect('/admin/processing')->with('message', sprintf('加工单 %s 已完成，出成率 %s%%，成品成本已自动分摊入库。', $order->number, $yieldText));
    }

    public function void(Request $request, int $id)
    {
        $data = $request->validate([
            'reason' => 'required|string|max:200',
        ]);
        $actor = $request->user()->id;
        $reason = trim($data['reason']);

        DB::transaction(function () use ($id, $actor, $reason) {
            $order = DB::table('process_orders')->lockForUpdate()->find($id);
            abort_unless($order, 404);
            if ($order->voided_at !== null) {
                throw ValidationException::withMessages(['reason' => '该加工单已作废，请勿重复操作。']);
            }

            $lines = DB::table('process_order_lines')->where('process_order_id', $id)->orderBy('id')->get();
            $productIds = $lines->pluck('product_id')->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
            $products = DB::table('products')->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $note = '作废加工单 '.$order->number.'：'.$reason;

            // Reverse outputs from output warehouse first.
            foreach ($lines->where('direction', 'output')->values() as $idx => $line) {
                $pid = (int) $line->product_id;
                $qty = (int) $line->quantity;
                $costCents = (int) $line->cost_cents;
                $product = $products->get($pid);

                $last = Inventory::latest($pid, (int) $order->output_warehouse_id);
                $bal = (int) ($last->balance ?? 0);
                $balCents = (int) ($last->balance_cents ?? 0);
                if ($bal < $qty) {
                    throw ValidationException::withMessages([
                        'reason' => '成品 '.$product->name.'当前库存不足（仅余 '.Quantity::show($bal).$product->measure.'），无法作废该加工单。',
                    ]);
                }
                $revCost = $bal === $qty ? $balCents : min($costCents, $balCents);

                $tok = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5('void:'.$order->token.':out:'.$idx.':'.$pid), 4));
                Inventory::move($product, (int) $order->output_warehouse_id, 'process_out', -$qty, -$revCost, $actor, [
                    'token' => $tok,
                    'note' => $note,
                ]);
            }

            // Restore inputs back to input warehouse at original cost.
            foreach ($lines->where('direction', 'input')->values() as $idx => $line) {
                $pid = (int) $line->product_id;
                $qty = (int) $line->quantity;
                $costCents = (int) $line->cost_cents;
                $unitCost = (int) $line->unit_cost_cents;
                $product = $products->get($pid);

                $tok = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5('void:'.$order->token.':in:'.$idx.':'.$pid), 4));
                Inventory::move($product, (int) $order->input_warehouse_id, 'process_in', $qty, $costCents, $actor, [
                    'token' => $tok,
                    'unit_cost_cents' => $unitCost,
                    'note' => $note,
                ]);
            }

            DB::table('process_orders')->where('id', $id)->update([
                'voided_at' => now(),
                'void_reason' => $reason,
                'updated_at' => now(),
            ]);

            OperationLog::record($actor, '作废加工拆零单', $order->number, ['原因' => $reason]);
        }, 3);

        return redirect('/admin/processing')->with('message', '加工单已作废，原料已退回且成品库存已冲回。');
    }
}
