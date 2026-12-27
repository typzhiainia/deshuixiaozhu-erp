<?php

namespace App\Http\Controllers;

use App\Services\OperationLog;
use App\Services\ProductOrder;
use App\Services\Quantity;
use App\Services\Workbook;
use Illuminate\Http\Request;
use App\Services\OrderRecords;
use Illuminate\Support\Carbon;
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
            'expiry' => 'nullable|in:expiring,expired',
            'unit_id' => 'nullable|integer|exists:units,id',
        ]);
        $lot = $data['lot'] ?? null;
        $expiryFilter = $data['expiry'] ?? '';
        $selectedUnit = isset($data['unit_id']) ? (int) $data['unit_id'] : null;
        $activeTab = $data['tab']
            ?? ($lot !== null || $expiryFilter !== '' || $request->has('batch_page') ? 'batches'
            : ($request->has('price_page') || $selectedUnit !== null ? 'prices'
            : ($request->has('log_page') ? 'logs' : 'entities')));

        $todayStr = today()->toDateString();
        $soonStr = today()->addDays(30)->toDateString();
        $recentDeliveryCutoff = today()->subDays((int) \App\Services\SystemSettings::get('batch_lookback_days'))->toDateString();
        $expiringCount = DB::table('delivery_batches as b')
            ->join('order_lines as l', 'l.id', '=', 'b.order_line_id')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('o.status', '!=', 'cancelled')
            ->where('o.delivery_date', '>=', $recentDeliveryCutoff)
            ->whereNotNull('b.expires_on')
            ->where('b.expires_on', '>=', $todayStr)
            ->where('b.expires_on', '<=', $soonStr)
            ->count();
        $expiredCount = DB::table('delivery_batches as b')
            ->join('order_lines as l', 'l.id', '=', 'b.order_line_id')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('o.status', '!=', 'cancelled')
            ->where('o.delivery_date', '>=', $recentDeliveryCutoff)
            ->whereNotNull('b.expires_on')
            ->where('b.expires_on', '<', $todayStr)
            ->count();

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
                ->when($selectedUnit, fn ($q) => $q->where('c.unit_id', $selectedUnit))
                ->select('c.*', 'u.name as unit_name', 'p.name as product_name', 'p.spec', 'p.measure')
                ->latest('c.effective_on')->paginate(20, ['*'], 'price_page')->withQueryString()
            : null;
        $batches = $activeTab === 'batches'
            ? DB::table('delivery_batches as b')
                ->join('order_lines as l', 'l.id', '=', 'b.order_line_id')
                ->join('orders as o', 'o.id', '=', 'l.order_id')
                ->when($lot !== null && $lot !== '', fn ($query) => $query->where('b.lot', $lot))
                ->when($expiryFilter === 'expiring', fn ($query) => $query->where('o.status', '!=', 'cancelled')->where('o.delivery_date', '>=', $recentDeliveryCutoff)->whereNotNull('b.expires_on')->whereBetween('b.expires_on', [$todayStr, $soonStr]))
                ->when($expiryFilter === 'expired', fn ($query) => $query->where('o.status', '!=', 'cancelled')->where('o.delivery_date', '>=', $recentDeliveryCutoff)->whereNotNull('b.expires_on')->where('b.expires_on', '<', $todayStr))
                ->select('b.*', 'l.name', 'l.measure', 'o.number', 'o.id as order_id', 'o.unit_name', 'o.delivery_date')
                ->when($expiryFilter !== '', fn ($q) => $q->orderBy('b.expires_on'), fn ($q) => $q->latest('b.id'))
                ->paginate(20, ['*'], 'batch_page')->withQueryString()
            : null;
        $logs = $activeTab === 'logs'
            ? DB::table('operation_logs as l')->join('users as u', 'u.id', '=', 'l.user_id')
                ->when(filled($data['actor'] ?? null), fn($q) => $q->where(function ($sub) use ($data) {
                    \App\Services\Money::whereContains($sub, 'u.name', $data['actor']);
                    \App\Services\Money::whereContains($sub, 'u.username', $data['actor'], 'or');
                }))
                ->when(filled($data['target'] ?? null), fn($q) => \App\Services\Money::whereContains($q, 'l.target', $data['target']))
                ->select('u.username', 'l.*', 'u.name as actor')->latest('l.id')->paginate(20, ['*'], 'log_page')->withQueryString()
            : null;

        return view('portal', compact('activeTab', 'tabCounts', 'lot', 'expiryFilter', 'expiringCount', 'expiredCount', 'selectedUnit', 'units', 'products', 'entities', 'sites', 'prices', 'batches', 'logs') + ['page' => 'supplier']);
    }

    public function entity(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:120|unique:billing_entities,name']);
        try {
            DB::transaction(function () use ($data, $request) {
                $id = DB::table('billing_entities')->insertGetId($data);
                OperationLog::record($request->user()->id, '新增结算主体', '主体 #'.$id, ['新增' => $data]);
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => '该结算主体名称已存在。']);
        }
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
            abort_unless($unit, 404);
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
        try {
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
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => '该单位下已存在同名收货点。']);
        }
        return back()->with('message', '收货点已保存。');
    }

    public function price(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'required|exists:units,id', 'product_id' => 'required|exists:products,id',
            'effective_on' => 'required|date_format:Y-m-d', 'price' => 'required', 'reason' => 'required|string|max:200',
        ]);
        $keys = array_intersect_key($data, array_flip(['unit_id', 'product_id', 'effective_on']));
        $price = \App\Services\Money::parse($data['price'], 'price', '合同单价');
        DB::transaction(function () use ($keys, $price, $request, $data) {
            $unit = DB::table('units')->lockForUpdate()->find($keys['unit_id']);
            abort_unless($unit, 404);
            $old = DB::table('contract_prices')->where($keys)->lockForUpdate()->value('price_cents');
            DB::table('contract_prices')->updateOrInsert($keys, ['price_cents' => $price]);
            OperationLog::record($request->user()->id, '维护合同价', $unit->name, $keys + [
                '原单价（分）' => $old, '新单价（分）' => $price, '原因' => $data['reason'],
            ]);
        });
        return back()->with('message', '合同价已保存。');
    }

    public function quote(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'required|integer|exists:units,id',
            'day' => 'nullable|date_format:Y-m-d',
        ]);
        $day = $data['day'] ?? today()->toDateString();
        $unit = DB::table('units')->find($data['unit_id']);
        abort_unless($unit, 404);
        $discountBp = (int) ($unit->discount_bp ?? 10000);
        $contracts = \App\Services\Pricing::contractsForUnit((int) $unit->id, $day);
        $products = ProductOrder::apply(DB::table('products')->where('active', true))->get()->map(function ($p) use ($contracts, $discountBp) {
            $contractPrice = $contracts->has($p->id) ? (int) $contracts->get($p->id)->price_cents : null;
            $basePrice = $p->price_cents === null ? null : (int) $p->price_cents;
            $effective = \App\Services\Pricing::resolve($basePrice, $contractPrice, $discountBp);
            $source = $contractPrice !== null ? '合同价' : ($discountBp !== 10000 ? '等级折扣' : '基础价');
            return (object) [
                'id' => (int) $p->id,
                'sku' => $p->sku ?? '',
                'name' => $p->name,
                'category' => $p->category,
                'spec' => $p->spec,
                'measure' => $p->measure,
                'tax_rate_bp' => (int) ($p->tax_rate_bp ?? 0),
                'effective_price_cents' => $effective,
                'source' => $source,
            ];
        })->filter(fn ($p) => $p->effective_price_cents !== null)->values();

        return view('quote-print', [
            'unit' => $unit,
            'day' => $day,
            'discountBp' => $discountBp,
            'products' => $products,
        ]);
    }

    public function exportPrices(Request $request)
    {
        $data = $request->validate([
            'unit_id' => 'nullable|integer|exists:units,id',
            'template' => 'nullable|boolean',
        ]);
        $unitId = isset($data['unit_id']) ? (int) $data['unit_id'] : null;

        if ($request->boolean('template')) {
            $unitName = $unitId ? (string) DB::table('units')->where('id', $unitId)->value('name') : '';
            $today = now()->toDateString();
            $rows = [['单位名称', '商品ID', '商品编码(SKU)', '商品名称', '规格', '计量单位', '基础单价（元）', '生效日期', '合同单价（元）']];
            foreach (ProductOrder::apply(DB::table('products')->where('active', true))->get() as $p) {
                $rows[] = [
                    $unitName,
                    (int) $p->id,
                    $p->sku ?? '',
                    $p->name,
                    $p->spec,
                    $p->measure,
                    $p->price_cents === null ? '' : $p->price_cents / 100,
                    $today,
                    '',
                ];
            }
            $guide = [
                ['字段', '说明'],
                ['单位名称', '需与基础设置中的客户单位名称完全一致；若导入表单已选默认单位，此列可留空。'],
                ['商品ID / 商品编码(SKU) / 商品名称', '优先按商品ID或商品编码(SKU)匹配；均未填时按「商品名称 + 规格 + 计量单位」匹配。'],
                ['生效日期', '格式 YYYY-MM-DD（如 2026-12-14）；若导入表单已填默认生效日期，此列可留空。'],
                ['合同单价（元）', '仅导入填写了合同单价的行，留空的行将被自动跳过。'],
            ];
            return response()->download(Workbook::make(['合同价模板' => $rows, '填写说明' => $guide]), '合同价导入模板.xlsx',
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
        }

        $rows = [['单位名称', '商品ID', '商品编码(SKU)', '商品名称', '规格', '计量单位', '生效日期', '合同单价（元）']];
        $records = DB::table('contract_prices as c')
            ->join('units as u', 'u.id', '=', 'c.unit_id')
            ->join('products as p', 'p.id', '=', 'c.product_id')
            ->when($unitId, fn ($q) => $q->where('c.unit_id', $unitId))
            ->orderBy('u.name')->orderBy('p.name')->orderByDesc('c.effective_on')
            ->select('u.name as unit_name', 'p.id as product_id', 'p.sku', 'p.name as product_name', 'p.spec', 'p.measure', 'c.effective_on', 'c.price_cents')
            ->cursor();
        foreach ($records as $r) {
            $rows[] = [
                $r->unit_name, (int) $r->product_id, $r->sku ?? '', $r->product_name, $r->spec, $r->measure,
                $r->effective_on, $r->price_cents / 100,
            ];
        }
        return response()->download(Workbook::make(['单位合同价' => $rows]), '单位合同价-'.now()->toDateString().'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    public function importPrices(Request $request)
    {
        $data = $request->validate([
            'file' => 'required|file|max:5120',
            'reason' => 'required|string|max:200',
            'unit_id' => 'nullable|integer|exists:units,id',
            'effective_on' => 'nullable|date_format:Y-m-d',
        ]);
        $uploaded = $request->file('file');
        $ext = strtolower($uploaded->getClientOriginalExtension());
        if (!in_array($ext, ['xlsx', 'csv'], true)) {
            throw ValidationException::withMessages(['file' => '请上传 .xlsx 或 .csv 格式的表格文件。']);
        }

        $rawRows = Workbook::read($uploaded->getRealPath());
        $headerIndex = null;
        foreach ($rawRows as $index => $cells) {
            foreach ($cells as $cell) {
                if (trim((string) $cell) !== '') {
                    $headerIndex = $index;
                    break 2;
                }
            }
        }
        if ($headerIndex === null) {
            throw ValidationException::withMessages(['file' => '上传文件中没有找到表头和数据。']);
        }

        $aliases = [
            'unit' => ['单位名称', '采购单位', '客户单位', '单位'],
            'product_id' => ['商品ID', 'ID'],
            'sku' => ['商品编码(SKU)', '商品编码（SKU）', '商品编码', 'SKU', '货号'],
            'name' => ['商品名称', '商品', '名称'],
            'spec' => ['规格', '型号规格'],
            'measure' => ['计量单位', '计量'],
            'effective_on' => ['生效日期', '生效日'],
            'price' => ['合同单价（元）', '合同单价(元)', '合同价', '单价（元）', '单价(元)', '单价'],
        ];
        $columns = [];
        foreach ($rawRows[$headerIndex] as $colIdx => $label) {
            $clean = trim((string) $label);
            foreach ($aliases as $key => $names) {
                if (!isset($columns[$key]) && in_array($clean, $names, true)) {
                    $columns[$key] = $colIdx;
                }
            }
        }
        if (!isset($columns['price'])) {
            throw ValidationException::withMessages(['file' => '表头缺少「合同单价（元）」列，可先下载导入模板。']);
        }
        if (!isset($columns['product_id']) && !isset($columns['sku']) && !isset($columns['name'])) {
            throw ValidationException::withMessages(['file' => '表头需包含「商品ID」、「商品编码(SKU)」或「商品名称」列。']);
        }

        $unitsByName = DB::table('units')->get(['id', 'name'])->groupBy(fn ($u) => mb_strtolower($u->name));
        $defaultUnit = !empty($data['unit_id']) ? DB::table('units')->find($data['unit_id']) : null;
        $defaultDate = $data['effective_on'] ?? null;

        $products = DB::table('products')->get(['id', 'sku', 'name', 'spec', 'measure']);
        $productsById = $products->keyBy('id');
        $productsBySku = $products->filter(fn ($p) => !empty($p->sku))->groupBy(fn ($p) => mb_strtolower($p->sku));
        $productsByTuple = [];
        $productsByName = [];
        foreach ($products as $p) {
            $tuple = json_encode([mb_strtolower($p->name), mb_strtolower($p->spec), mb_strtolower($p->measure)], JSON_UNESCAPED_UNICODE);
            $productsByTuple[$tuple] = $p;
            $productsByName[mb_strtolower($p->name)][] = $p;
        }

        $parsed = [];
        $seen = [];
        for ($i = $headerIndex + 1; $i < count($rawRows); $i++) {
            $cells = $rawRows[$i];
            $read = fn (string $key): string => isset($columns[$key]) ? trim((string) ($cells[$columns[$key]] ?? '')) : '';
            $priceText = $read('price');
            if ($priceText === '') {
                continue;
            }
            $lineNo = $i + 1;

            try {
                $priceCents = \App\Services\Money::parse($priceText, 'file', '合同单价');
            } catch (ValidationException) {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：合同单价格式无效，请填 0 至 999999.99 的数字。"]);
            }

            $unitName = $read('unit');
            if ($unitName !== '') {
                $unitMatches = $unitsByName->get(mb_strtolower($unitName));
                if (!$unitMatches || $unitMatches->isEmpty()) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：未找到采购单位“{$unitName}”。"]);
                }
                if ($unitMatches->count() > 1) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：采购单位“{$unitName}”存在多个大小写重复记录，请先清理后再导入。"]);
                }
                $unitId = (int) $unitMatches->first()->id;
            } elseif ($defaultUnit) {
                $unitId = (int) $defaultUnit->id;
            } else {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：请填写单位名称或在页面选择默认单位。"]);
            }

            $dateText = $read('effective_on') ?: ($defaultDate ?? '');
            if ($dateText === '') {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：请填写生效日期或设置默认生效日期。"]);
            }
            try {
                $parsedDate = Carbon::createFromFormat('!Y-m-d', $dateText);
                if (!$parsedDate || $parsedDate->format('Y-m-d') !== $dateText) {
                    throw new \RuntimeException('bad date');
                }
            } catch (\Throwable) {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：生效日期格式须为 YYYY-MM-DD。"]);
            }

            $pidText = $read('product_id');
            $skuText = $read('sku');
            if ($pidText !== '') {
                if (!ctype_digit($pidText) || !$productsById->has((int) $pidText)) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：商品ID #{$pidText} 不存在。"]);
                }
                $productId = (int) $pidText;
            } elseif ($skuText !== '') {
                $skuMatches = $productsBySku->get(mb_strtolower($skuText));
                if (!$skuMatches || $skuMatches->isEmpty()) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：商品编码(SKU)“{$skuText}”不存在。"]);
                }
                if ($skuMatches->count() > 1) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：商品编码(SKU)“{$skuText}”存在多个大小写重复记录，请改用商品ID匹配。"]);
                }
                $productId = (int) $skuMatches->first()->id;
            } else {
                $pName = $read('name');
                $pSpec = $read('spec');
                $pMeasure = $read('measure');
                if ($pName === '') {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：请填写商品ID、商品编码(SKU)或商品名称。"]);
                }
                if ($pSpec !== '' && $pMeasure !== '') {
                    $tuple = json_encode([mb_strtolower($pName), mb_strtolower($pSpec), mb_strtolower($pMeasure)], JSON_UNESCAPED_UNICODE);
                    $match = $productsByTuple[$tuple] ?? null;
                    if (!$match) {
                        throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：未找到商品“{$pName}（{$pSpec} / {$pMeasure}）”。"]);
                    }
                    $productId = (int) $match->id;
                } else {
                    $candidates = $productsByName[mb_strtolower($pName)] ?? [];
                    if (count($candidates) !== 1) {
                        throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：商品“{$pName}”不存在或存在多个规格，请填写商品ID/SKU或完整规格与计量单位。"]);
                    }
                    $productId = (int) $candidates[0]->id;
                }
            }

            $dupKey = $unitId.'-'.$productId.'-'.$dateText;
            if (isset($seen[$dupKey])) {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行与第 {$seen[$dupKey]} 行存在重复的单位、商品和生效日期。"]);
            }
            $seen[$dupKey] = $lineNo;
            $parsed[] = [
                'unit_id' => $unitId,
                'product_id' => $productId,
                'effective_on' => $dateText,
                'price_cents' => $priceCents,
            ];
        }

        if (!$parsed) {
            throw ValidationException::withMessages(['file' => '没有可导入的合同价记录（合同单价为空的行已跳过）。']);
        }
        if (count($parsed) > 1500) {
            throw ValidationException::withMessages(['file' => '单次最多导入 1500 条合同价。']);
        }

        usort($parsed, fn ($a, $b) => ($a['unit_id'] <=> $b['unit_id']) ?: ($a['product_id'] <=> $b['product_id']) ?: strcmp($a['effective_on'], $b['effective_on']));

        try {
            [$created, $updated] = DB::transaction(function () use ($parsed, $data, $request) {
                $created = $updated = 0;
                $samples = [];
                foreach ($parsed as $row) {
                    $keys = ['unit_id' => $row['unit_id'], 'product_id' => $row['product_id'], 'effective_on' => $row['effective_on']];
                    $existing = DB::table('contract_prices')->where($keys)->lockForUpdate()->first();
                    DB::table('contract_prices')->updateOrInsert($keys, ['price_cents' => $row['price_cents']]);
                    if (count($samples) < 20) {
                        $samples[] = [
                            '单位' => $row['unit_id'],
                            '商品' => $row['product_id'],
                            '生效日' => $row['effective_on'],
                            '原价' => $existing ? (int) $existing->price_cents : null,
                            '新价' => $row['price_cents'],
                        ];
                    }
                    if ($existing) {
                        $updated++;
                    } else {
                        $created++;
                    }
                }
                OperationLog::record($request->user()->id, '批量导入合同价', '单位合同价', [
                    '新增' => $created, '更新' => $updated, '原因' => $data['reason'], '示例变更' => $samples,
                ]);
                return [$created, $updated];
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['file' => '导入过程中出现重复合同价冲突，请重试。']);
        }

        return redirect('/admin/supplier?tab=prices')
            ->with('message', sprintf('合同价导入完成：新增 %d 条，更新 %d 条。', $created, $updated));
    }

    public function batch(Request $request, int $id)
    {
        $data = $request->validate([
            'line_id' => 'required|integer', 'lot' => 'required|string|max:80',
            'quantity' => 'required', 'expires_on' => 'nullable|date_format:Y-m-d',
            'pdf' => 'nullable|file|mimes:pdf|max:10240',
        ]);
        $qty = Quantity::parse($data['quantity']);
        if (!$qty) throw ValidationException::withMessages(['quantity' => '批次数量须大于零。']);
        $expiresOn = !empty($data['expires_on']) ? $data['expires_on'] : null;
        $path = null;
        $disk = Storage::disk('local');
        try {
            DB::transaction(function () use ($request, $id, $data, $qty, $expiresOn, &$path) {
                $order = $this->editableOrder($request, $id);
                $line = DB::table('order_lines')->where('order_id', $id)->where('requested', '>', 0)->find($data['line_id']);
                abort_unless($line, 404);
                if ($order->source_order_id) {
                    $existingQty = (int) DB::table('delivery_batches')->where('order_line_id', $line->id)->sum('quantity');
                    if ($existingQty + $qty > (int) $line->requested) {
                        throw ValidationException::withMessages(['quantity' => '补送单批次合计数量不能超过待补数量。']);
                    }
                }
                if (!empty($line->expiry_required) && $expiresOn === null) {
                    throw ValidationException::withMessages(['expires_on' => $line->name.'启用了效期管理，请填写有效期至。']);
                }
                if ($expiresOn !== null && $expiresOn < $order->delivery_date) {
                    throw ValidationException::withMessages(['expires_on' => '有效期不得早于送货日期。']);
                }
                if ($request->hasFile('pdf')) {
                    $path = $request->file('pdf')->storeAs('batch-documents', Str::uuid().'.pdf', 'local');
                    if (!$path) throw ValidationException::withMessages(['pdf' => '凭证保存失败。']);
                }
                $record = ['order_line_id' => $line->id, 'lot' => $data['lot'], 'quantity' => $qty,
                    'expires_on' => $expiresOn, 'document_path' => $path];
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
        $removedPath = null;
        DB::transaction(function () use ($request, $id, $batch, $data, &$removedPath) {
            $this->editableOrder($request, $id);
            $record = DB::table('delivery_batches')->whereIn('order_line_id',
                DB::table('order_lines')->where('order_id', $id)->select('id'))->find($batch);
            abort_unless($record, 404);
            $removedPath = $record->document_path ?? null;
            DB::table('delivery_batches')->whereId($batch)->delete();
            OperationLog::record($request->user()->id, '撤销配送批次', '批次 #'.$batch,
                ['原值' => $record, '原因' => $data['reason']]);
        }, 3);
        if ($removedPath && str_starts_with($removedPath, 'batch-documents/')) {
            Storage::disk('local')->delete($removedPath);
        }
        return back()->with('message', '批次已撤销，原记录保留在操作日志。');
    }

    private function editableOrder(Request $request, int $id): object
    {
        $order = OrderRecords::findFor($request->user(), $id, true);
        if ($order->statement_id || in_array($order->status, ['cancelled', 'delivered'], true)) {
            throw ValidationException::withMessages(['lot' => '已交付、已确认对账或已撤销的订单无法直接修改批次。']);
        }
        return $order;
    }

    public function document(Request $request, int $id)
    {
        $path = DB::table('delivery_batches')->join('order_lines', 'order_lines.id', '=', 'delivery_batches.order_line_id')
            ->whereIn('order_lines.order_id', OrderRecords::visibleTo($request->user())->select('id'))
            ->where('delivery_batches.id', $id)->value('document_path');
        abort_unless($path && str_starts_with($path, 'batch-documents/') && !str_contains($path, '..') && Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->download($path, '批次凭证-'.$id.'.pdf');
    }
}
