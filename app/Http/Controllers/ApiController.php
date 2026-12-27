<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApiController
{
    public function tokens(Request $request)
    {
        $tokens = DB::table('api_tokens as t')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->select('t.*', 'u.name as actor')
            ->latest('t.id')
            ->get();

        return view('portal', [
            'page' => 'api-tokens',
            'tokens' => $tokens,
            'newPlainToken' => session('new_api_token'),
        ]);
    }

    public function createToken(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:80']);
        $plain = 'dsk_'.Str::random(40);
        $hash = hash('sha256', $plain);
        $prefix = substr($plain, 0, 12);

        $id = DB::table('api_tokens')->insertGetId([
            'name' => trim($data['name']),
            'token_hash' => $hash,
            'prefix' => $prefix,
            'user_id' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        OperationLog::record($request->user()->id, '创建开放 API Token', 'Token #'.$id, ['名称' => trim($data['name']), '前缀' => $prefix]);

        return redirect('/admin/api-tokens')
            ->with('new_api_token', $plain)
            ->with('message', 'API Token 已创建，请立即复制保存（仅展示一次）。');
    }

    public function revokeToken(Request $request, int $id)
    {
        DB::table('api_tokens')->whereId($id)->whereNull('revoked_at')->update([
            'revoked_at' => now(),
            'updated_at' => now(),
        ]);
        OperationLog::record($request->user()->id, '吊销开放 API Token', 'Token #'.$id, []);
        return back()->with('message', 'API Token 已吊销。');
    }

    private function authorizeBearer(Request $request): ?object
    {
        $auth = (string) $request->header('Authorization', '');
        if (!str_starts_with($auth, 'Bearer ')) {
            return null;
        }
        $plain = trim(substr($auth, 7));
        if ($plain === '') {
            return null;
        }
        $row = DB::table('api_tokens as t')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->where('t.token_hash', hash('sha256', $plain))
            ->whereNull('t.revoked_at')
            ->where('u.active', true)
            ->where('u.role', 'admin')
            ->select('t.*')
            ->first();
        if (!$row) {
            return null;
        }
        if (empty($row->last_used_at) || \Illuminate\Support\Carbon::parse($row->last_used_at)->lt(now()->subMinute())) {
            DB::table('api_tokens')->whereId($row->id)->update(['last_used_at' => now()]);
        }
        return $row;
    }

    private function paginateParams(Request $request, int $default = 100, int $max = 500): array
    {
        $page = min(10000, max(1, (int) $request->query('page', 1)));
        $perPage = (int) $request->query('per_page', $default);
        if ($perPage <= 0) {
            $perPage = $default;
        }
        $perPage = min($perPage, $max);
        return [$page, $perPage];
    }

    private function paginateResponse($items, int $total, int $page, int $perPage)
    {
        return response()->json([
            'data' => $items,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / max(1, $perPage))),
            ],
        ]);
    }

    public function products(Request $request)
    {
        if (!$this->authorizeBearer($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        [$page, $perPage] = $this->paginateParams($request, 200, 500);
        $q = trim((string) $request->query('q', ''));
        $query = DB::table('products')
            ->where('active', true)
            ->when($q !== '', fn ($query) => $query->where(function ($sub) use ($q) {
                \App\Services\Money::whereContains($sub, 'name', $q);
                \App\Services\Money::whereContains($sub, 'sku', $q, 'or');
                \App\Services\Money::whereContains($sub, 'barcode', $q, 'or');
            }));
        $total = (clone $query)->count();
        $items = $query->orderBy('id')
            ->forPage($page, $perPage)
            ->get(['id', 'sku', 'barcode', 'name', 'category', 'spec', 'measure', 'price_cents', 'tax_rate_bp', 'safety_stock', 'default_supplier_id']);

        return $this->paginateResponse($items, $total, $page, $perPage);
    }

    public function units(Request $request)
    {
        if (!$this->authorizeBearer($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        [$page, $perPage] = $this->paginateParams($request, 200, 500);
        $query = DB::table('units');
        $total = (clone $query)->count();
        $items = $query->orderBy('id')
            ->forPage($page, $perPage)
            ->get(['id', 'name', 'contact', 'phone', 'address', 'route_name', 'discount_bp', 'credit_limit_cents', 'credit_days', 'billing_entity_id']);

        return $this->paginateResponse($items, $total, $page, $perPage);
    }

    public function suppliers(Request $request)
    {
        if (!$this->authorizeBearer($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        [$page, $perPage] = $this->paginateParams($request, 200, 500);
        $query = DB::table('upstream_suppliers');
        $total = (clone $query)->count();
        $items = $query->orderBy('id')
            ->forPage($page, $perPage)
            ->get(['id', 'name', 'category', 'contact', 'phone', 'active']);

        return $this->paginateResponse($items, $total, $page, $perPage);
    }

    public function orders(Request $request)
    {
        if (!$this->authorizeBearer($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        [$page, $perPage] = $this->paginateParams($request, 100, 200);
        $day = $request->query('day');
        $status = $request->query('status');
        $unitId = $request->query('unit_id');
        $query = DB::table('orders')
            ->when(is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day), fn ($q) => $q->where('delivery_date', $day))
            ->when(is_string($status) && in_array($status, ['submitted', 'delivered', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->when(ctype_digit((string) $unitId), fn ($q) => $q->where('unit_id', (int) $unitId));
        $total = (clone $query)->count();
        $items = $query->latest('id')
            ->forPage($page, $perPage)
            ->get(['id', 'number', 'unit_id', 'unit_name', 'delivery_date', 'status', 'dispatched_at', 'delivered_at', 'fulfillment_method', 'carrier', 'tracking_number']);

        return $this->paginateResponse($items, $total, $page, $perPage);
    }

    public function orderDetail(Request $request, int $id)
    {
        if (!$this->authorizeBearer($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        $order = DB::table('orders')->find($id);
        if (!$order) {
            return response()->json(['error' => 'Not Found'], 404);
        }
        $lines = DB::table('order_lines')
            ->where('order_id', $id)
            ->orderBy('id')
            ->get(['id', 'product_id', 'sku', 'name', 'spec', 'measure', 'requested', 'actual', 'price_cents', 'tax_rate_bp', 'shortage_action']);

        return response()->json(['data' => ['order' => $order, 'lines' => $lines]]);
    }

    public function createOrder(Request $request)
    {
        $tokenRow = $this->authorizeBearer($request);
        if (!$tokenRow) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        $data = $request->validate([
            'unit_id' => 'required|integer|exists:units,id',
            'delivery_date' => 'required|date_format:Y-m-d',
            'token' => 'required|uuid',
            'note' => 'nullable|string|max:500',
            'items' => 'required|array|min:1|max:200',
            'items.*.product_id' => 'required|distinct|integer|exists:products,id',
            'items.*.quantity' => ['required', 'numeric', 'min:0.01', 'max:999999.99', 'decimal:0,2'],
        ]);

        try {
            $result = DB::transaction(function () use ($tokenRow, $data) {
                $unit = DB::table('units')->lockForUpdate()->find($data['unit_id']);
                if (!$unit) {
                    return ['status' => 404, 'body' => ['error' => 'Not Found']];
                }
                $prior = DB::table('orders')->where(['unit_id' => $unit->id, 'submit_token' => $data['token']])->lockForUpdate()->first();
                if ($prior) {
                    return ['status' => 200, 'body' => ['data' => $prior, 'duplicate' => true]];
                }
                if ($unit->billing_entity_id) {
                    DB::table('billing_entities')->lockForUpdate()->find($unit->billing_entity_id);
                }
                $subject = $unit->billing_entity_id ? 'entity-'.$unit->billing_entity_id : 'unit-'.$unit->id;
                if (DB::table('statements')->where(['subject' => $subject, 'period' => substr($data['delivery_date'], 0, 7)])->lockForUpdate()->exists()) {
                    return ['status' => 422, 'body' => [
                        'error' => 'Unprocessable Entity',
                        'message' => '该送货月份已确认对账，整单未提交。',
                    ]];
                }

                $discountBp = (int) ($unit->discount_bp ?? 10000);
                $contracts = \App\Services\Pricing::contractsForUnit((int) $unit->id, $data['delivery_date']);
                $productIds = array_map(fn ($i) => (int) $i['product_id'], $data['items']);
                $products = DB::table('products')->whereIn('id', $productIds)->where('active', true)->lockForUpdate()->get()->keyBy('id');
                $invalid = array_values(array_unique(array_filter($productIds, fn ($pid) => !$products->has($pid))));
                if ($invalid) {
                    return ['status' => 422, 'body' => [
                        'error' => 'Unprocessable Entity',
                        'message' => '包含已下架或不存在的商品，整单未提交。',
                        'invalid_product_ids' => $invalid,
                    ]];
                }

                $unpriced = [];
                $resolvedPrices = [];
                foreach ($data['items'] as $item) {
                    $pid = (int) $item['product_id'];
                    $p = $products->get($pid);
                    $contractPrice = $contracts->has($pid) ? (int) $contracts->get($pid)->price_cents : null;
                    $priceCents = \App\Services\Pricing::resolve($p->price_cents === null ? null : (int) $p->price_cents, $contractPrice, $discountBp);
                    if ($priceCents === null) {
                        $unpriced[] = $pid;
                    } else {
                        $resolvedPrices[$pid] = $priceCents;
                    }
                }
                if ($unpriced) {
                    return ['status' => 422, 'body' => [
                        'error' => 'Unprocessable Entity',
                        'message' => '包含待定价商品，整单未提交。',
                        'unpriced_product_ids' => array_values(array_unique($unpriced)),
                    ]];
                }

                $number = 'API-'.str_replace('-', '', $data['delivery_date']).'-'.strtoupper(Str::random(8));
                $id = DB::table('orders')->insertGetId([
                    'number' => $number,
                    'unit_id' => $unit->id,
                    'unit_name' => $unit->name,
                    'billing_entity_id' => $unit->billing_entity_id,
                    'user_id' => $tokenRow->user_id,
                    'delivery_date' => $data['delivery_date'],
                    'cutoff_at' => \Illuminate\Support\Carbon::parse($data['delivery_date'])->endOfDay(),
                    'contact' => $unit->contact ?? '',
                    'phone' => $unit->phone ?? '',
                    'address' => $unit->address ?? '',
                    'status' => 'submitted',
                    'submit_token' => $data['token'],
                    'note' => trim((string) ($data['note'] ?? '')),
                    'version' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                foreach ($data['items'] as $item) {
                    $p = $products->get((int) $item['product_id']);
                    DB::table('order_lines')->insert([
                        'order_id' => $id,
                        'product_id' => $p->id,
                        'sku' => $p->sku ?? null,
                        'name' => $p->name,
                        'spec' => $p->spec,
                        'measure' => $p->measure,
                        'requested' => \App\Services\Quantity::parse((string) $item['quantity']),
                        'actual' => null,
                        'price_cents' => $resolvedPrices[$p->id],
                        'tax_rate_bp' => (int) ($p->tax_rate_bp ?? 0),
                        'trace_required' => (bool) ($p->trace_required ?? false),
                        'expiry_required' => (bool) ($p->expiry_required ?? false),
                    ]);
                }
                OperationLog::record($tokenRow->user_id, 'API创建订单', $number, ['Token' => $tokenRow->name, '客户' => $unit->name]);

                return ['status' => 201, 'body' => ['data' => DB::table('orders')->find($id)]];
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            $prior = DB::table('orders')->where(['unit_id' => $data['unit_id'], 'submit_token' => $data['token']])->first();
            if ($prior) {
                return response()->json(['data' => $prior, 'duplicate' => true]);
            }
            throw $e;
        }

        return response()->json($result['body'], $result['status']);
    }

    public function stock(Request $request)
    {
        if (!$this->authorizeBearer($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        [$page, $perPage] = $this->paginateParams($request, 200, 500);
        $latest = DB::table('stock_movements')->selectRaw('MAX(id)')->groupBy('product_id');
        $query = DB::table('stock_movements as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->whereIn('m.id', $latest);
        $total = (clone $query)->count();
        $items = $query->orderBy('p.id')
            ->forPage($page, $perPage)
            ->get(['m.product_id', 'p.sku', 'p.name', 'p.measure', 'm.balance', 'm.balance_cents', 'm.created_at as updated_at']);

        return $this->paginateResponse($items, $total, $page, $perPage);
    }

    public function statements(Request $request)
    {
        if (!$this->authorizeBearer($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        [$page, $perPage] = $this->paginateParams($request, 100, 200);
        $period = $request->query('period');
        $query = DB::table('statements')
            ->when(is_string($period) && preg_match('/^\d{4}-\d{2}$/', $period), fn ($q) => $q->where('period', $period));
        $total = (clone $query)->count();
        $items = $query->latest('id')
            ->forPage($page, $perPage)
            ->get(['id', 'subject', 'period', 'name', 'amount_cents', 'invoice_number', 'invoice_amount_cents', 'created_at']);

        return $this->paginateResponse($items, $total, $page, $perPage);
    }

    public function returns(Request $request)
    {
        if (!$this->authorizeBearer($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        [$page, $perPage] = $this->paginateParams($request, 100, 200);
        $month = $request->query('month');
        $query = DB::table('return_orders')
            ->when(is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month), function ($q) use ($month) {
                $start = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $month);
                $q->where('occurred_on', '>=', $start->toDateString())->where('occurred_on', '<', $start->copy()->addMonth()->toDateString());
            });
        $total = (clone $query)->count();
        $items = $query->latest('id')
            ->forPage($page, $perPage)
            ->get(['id', 'number', 'unit_id', 'order_id', 'product_id', 'product_name', 'quantity', 'amount_cents', 'disposition', 'occurred_on', 'reason', 'voided_at']);

        return $this->paginateResponse($items, $total, $page, $perPage);
    }

    public function containers(Request $request)
    {
        if (!$this->authorizeBearer($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        [$page, $perPage] = $this->paginateParams($request, 200, 500);
        $query = DB::table('container_movements as m')
            ->join('units as u', 'u.id', '=', 'm.unit_id')
            ->groupBy('m.unit_id', 'u.name', 'm.container_name')
            ->selectRaw("
                m.unit_id,
                u.name as unit_name,
                m.container_name,
                SUM(CASE WHEN m.kind = 'lend' THEN m.quantity ELSE 0 END) as lent,
                SUM(CASE WHEN m.kind = 'return' THEN m.quantity ELSE 0 END) as returned,
                SUM(CASE WHEN m.kind = 'lend' THEN m.quantity ELSE -m.quantity END) as outstanding
            ");
        $total = DB::query()->fromSub(clone $query, 'c')->count();
        $items = $query->orderByDesc('outstanding')
            ->orderBy('m.unit_id')
            ->orderBy('m.container_name')
            ->forPage($page, $perPage)
            ->get();

        return $this->paginateResponse($items, $total, $page, $perPage);
    }
}
