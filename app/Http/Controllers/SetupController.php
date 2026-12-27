<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OperationLog;
use App\Services\ProductOrder;
use App\Services\Quantity;
use App\Services\SystemSettings;
use App\Services\Workbook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SetupController
{
    private function productFilters(Request $request): array
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:80',
            'category' => 'nullable|string|max:40',
            'stock' => 'nullable|in:available,unpriced,inactive',
            'per_page' => 'nullable|integer|in:15,30,50',
        ]);
        $query = $filters['q'] ?? '';
        $selectedCategory = $filters['category'] ?? '';
        $stock = $filters['stock'] ?? '';
        $perPage = (int) ($filters['per_page'] ?? 15);
        $builder = ProductOrder::apply(DB::table('products')
            ->when($query !== '', fn ($items) => $items->where(function ($sub) use ($query) {
                \App\Services\Money::whereContains($sub, 'name', $query);
                \App\Services\Money::whereContains($sub, 'sku', $query, 'or');
                \App\Services\Money::whereContains($sub, 'barcode', $query, 'or');
            }))
            ->when($selectedCategory !== '', fn ($items) => $items->where('category', $selectedCategory))
            ->when($stock === 'available', fn ($items) => $items->where('active', true)->whereNotNull('price_cents'))
            ->when($stock === 'unpriced', fn ($items) => $items->where('active', true)->whereNull('price_cents'))
            ->when($stock === 'inactive', fn ($items) => $items->where('active', false)));

        return [$builder, $query, $selectedCategory, $stock, $perPage];
    }

    public function manage(Request $request)
    {
        $units = DB::table('units')->orderBy('id')->get();
        [$builder, $query, $selectedCategory, $stock, $perPage] = $this->productFilters($request);
        $categories = collect(ProductOrder::categories())
            ->merge(DB::table('products')->distinct()->pluck('category'))
            ->unique()->values();
        $products = $builder
            ->paginate($perPage)
            ->withQueryString()
            ->fragment('products');
        $buyers = DB::table('users')->where('role', 'buyer')->get()->keyBy('unit_id');
        $staffAccounts = User::whereIn('role', array_keys(User::STAFF_ROLES))->orderBy('role')->orderBy('name')->get();
        $suppliers = DB::table('upstream_suppliers')->orderByDesc('active')->orderBy('name')->get(['id', 'name', 'active']);
        $settings = SystemSettings::all();
        $presets = SystemSettings::PRESETS;

        return view('portal', compact(
            'staffAccounts', 'units', 'products', 'buyers', 'suppliers',
            'query', 'categories', 'selectedCategory', 'stock', 'perPage',
            'settings', 'presets'
        ) + ['page' => 'manage']);
    }

    public function applyPreset(Request $request)
    {
        $data = $request->validate([
            'preset' => ['required', Rule::in(array_keys(SystemSettings::PRESETS))],
        ]);
        $applied = DB::transaction(function () use ($data, $request) {
            $applied = SystemSettings::applyPreset($data['preset']);
            OperationLog::record($request->user()->id, '应用行业模板', SystemSettings::PRESETS[$data['preset']]['label'], [
                '预设编码' => $data['preset'],
            ]);
            return $applied;
        }, 3);

        return redirect('/admin/manage#settings')
            ->with('message', '已切换至「'.SystemSettings::PRESETS[$applied['industry_preset']]['label'].'」行业预设配置。');
    }

    public function saveSettings(Request $request)
    {
        $data = $request->validate([
            'catalog_title' => 'required|string|max:80',
            'catalog_subtitle' => 'required|string|max:140',
            'catalog_tags' => 'required|string|max:200',
            'categories' => 'required|string|max:1000',
            'expense_categories' => 'required|string|max:1000',
            'cutoff_enabled' => 'required|boolean',
            'order_cutoff' => ['nullable', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/D'],
            'batch_lookback_days' => 'nullable|integer|min:30|max:1095',
            'show_buyer_prices' => 'required|boolean',
            'default_fulfillment' => ['required', Rule::in(array_keys(SystemSettings::FULFILLMENT_METHODS))],
            'default_tax_rate' => 'required|numeric|min:0|max:100|decimal:0,2',
            'require_stock_for_delivery' => 'sometimes|boolean',
            'webhook_enabled' => 'sometimes|boolean',
            'webhook_url' => 'nullable|required_if:webhook_enabled,1|url:http,https|max:300',
        ]);

        $categories = SystemSettings::parseLineOrCommaList($data['categories'], 30, 40);
        $expenseCategories = SystemSettings::parseLineOrCommaList($data['expense_categories'], 20, 32);
        $tags = SystemSettings::parseLineOrCommaList($data['catalog_tags'], 6, 20);
        if (!$categories || !$expenseCategories) {
            throw ValidationException::withMessages(['categories' => '商品分类和经营费用分类至少各保留 1 项。']);
        }
        $webhookUrl = trim((string) ($data['webhook_url'] ?? ''));
        if ($webhookUrl !== '' && ($webhookErr = \App\Services\WebhookNotifier::validateUrl($webhookUrl))) {
            throw ValidationException::withMessages(['webhook_url' => $webhookErr]);
        }

        $taxBp = Quantity::parse($data['default_tax_rate']);
        $payload = [
            'catalog_title' => trim($data['catalog_title']),
            'catalog_subtitle' => trim($data['catalog_subtitle']),
            'catalog_tags' => $tags ?: ['标准品控', '专属折扣', '多仓配送', '月度对账'],
            'categories' => $categories,
            'expense_categories' => $expenseCategories,
            'cutoff_enabled' => (bool) $data['cutoff_enabled'],
            'order_cutoff' => !empty($data['order_cutoff']) ? trim($data['order_cutoff']) : (string) SystemSettings::get('order_cutoff'),
            'batch_lookback_days' => isset($data['batch_lookback_days']) && $data['batch_lookback_days'] !== '' ? (int) $data['batch_lookback_days'] : (int) SystemSettings::get('batch_lookback_days'),
            'show_buyer_prices' => (bool) $data['show_buyer_prices'],
            'default_fulfillment' => $data['default_fulfillment'],
            'default_tax_rate_bp' => $taxBp,
            'require_stock_for_delivery' => $request->boolean('require_stock_for_delivery'),
            'webhook_enabled' => $request->boolean('webhook_enabled'),
            'webhook_url' => $webhookUrl,
        ];

        DB::transaction(function () use ($payload, $request) {
            SystemSettings::save($payload);
            OperationLog::record($request->user()->id, '更新系统与行业设置', '系统配置', $payload);
        }, 3);

        return redirect('/admin/manage#settings')->with('message', '系统与行业配置已保存。');
    }

    public function testWebhook(Request $request)
    {
        $brand = (string) (SystemSettings::get('company_name') ?: config('app.name'));
        $res = \App\Services\WebhookNotifier::send("【{$brand}】Webhook 连通性测试成功（".now()->format('Y-m-d H:i').'）');
        if (!$res['ok']) {
            return redirect('/admin/manage#settings')->withErrors(['webhook' => $res['error'] ?? '测试消息发送失败。']);
        }
        return redirect('/admin/manage#settings')->with('message', '测试消息已发送至群机器人，请查收。');
    }

    public function pushAlerts(Request $request)
    {
        if (!SystemSettings::get('webhook_enabled')) {
            return redirect('/admin/manage#settings')->withErrors(['webhook' => '请先开启「Webhook 消息推送」并保存后再推送预警播报。']);
        }
        $brand = (string) (SystemSettings::get('company_name') ?: config('app.name'));
        $today = today()->toDateString();
        $pendingOrders = DB::table('orders')->where('status', 'submitted')->count();
        $latestIds = DB::table('stock_movements')->selectRaw('MAX(id)')->groupBy('product_id');
        $balances = DB::table('stock_movements')->whereIn('id', $latestIds)->pluck('balance', 'product_id');
        $lowStock = 0;
        foreach (DB::table('products')->where('active', true)->where('safety_stock', '>', 0)->get(['id', 'safety_stock']) as $sp) {
            if ((int) ($balances[$sp->id] ?? 0) < (int) $sp->safety_stock) {
                $lowStock++;
            }
        }
        $expiring = DB::table('delivery_batches as b')
            ->join('order_lines as l', 'l.id', '=', 'b.order_line_id')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('o.status', '!=', 'cancelled')
            ->where('o.delivery_date', '>=', today()->subDays((int) SystemSettings::get('batch_lookback_days'))->toDateString())
            ->whereNotNull('b.expires_on')
            ->where('b.expires_on', '<=', today()->addDays(30)->toDateString())
            ->count();
        $text = implode("\n", [
            "【{$brand} · 经营预警播报 {$today}】",
            "待交付订单：{$pendingOrders} 单",
            "低于安全库存商品：{$lowStock} 种",
            "30天内临期/已过期批次：{$expiring} 条",
        ]);
        $res = \App\Services\WebhookNotifier::send($text);
        if (!$res['ok']) {
            return redirect('/admin/manage#settings')->withErrors(['webhook' => $res['error'] ?? '预警推送失败。']);
        }
        OperationLog::record($request->user()->id, '推送预警消息', 'Webhook 群机器人', ['待交付' => $pendingOrders, '低库存' => $lowStock, '临期批次' => $expiring]);
        return redirect('/admin/manage#settings')->with('message', '经营预警摘要已推送至群机器人。');
    }

    public function saveBranding(Request $request)
    {
        $data = $request->validate([
            'company_name' => 'required|string|max:40',
            'theme_color' => ['nullable', Rule::in(array_keys(SystemSettings::THEMES))],
            'welcome_title' => 'required|string|max:60',
            'welcome_subtitle' => 'nullable|string|max:180',
            'login_tip' => 'required|string|max:120',
            'login_points' => 'nullable|string|max:400',
            'remove_logo' => 'nullable|boolean',
            'logo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048|dimensions:max_width=2048,max_height=2048',
        ]);

        $removeLogo = $request->boolean('remove_logo');
        $loginPoints = SystemSettings::parseLineOrCommaList((string) ($data['login_points'] ?? ''), 4, 40);
        if (!$loginPoints) {
            $loginPoints = SystemSettings::defaultLoginPoints();
        }

        $themeColor = $data['theme_color'] ?? (string) (SystemSettings::get('theme_color') ?: 'emerald');
        $payload = [
            'company_name' => trim($data['company_name']),
            'theme_color' => $themeColor,
            'welcome_title' => trim($data['welcome_title']),
            'welcome_subtitle' => trim((string) ($data['welcome_subtitle'] ?? '')),
            'login_tip' => trim($data['login_tip']),
            'login_points' => $loginPoints,
        ];

        $disk = Storage::disk('local');
        $previous = (string) SystemSettings::get('company_logo');
        $newPath = null;

        if ($file = $request->file('logo')) {
            $newPath = $file->storeAs('brand-assets', Str::uuid().'.'.$file->extension(), 'local');
            if (!$newPath) {
                throw ValidationException::withMessages(['logo' => 'Logo 保存失败，请重试。']);
            }
            $payload['company_logo'] = $newPath;
        } elseif ($removeLogo) {
            $payload['company_logo'] = '';
        }

        try {
            DB::transaction(function () use ($payload, $request, $newPath, $removeLogo) {
                SystemSettings::save($payload);
                OperationLog::record($request->user()->id, '更新企业信息与品牌', $payload['company_name'], [
                    '企业名称' => $payload['company_name'],
                    '主题配色' => SystemSettings::THEMES[$payload['theme_color']]['label'] ?? $payload['theme_color'],
                    '欢迎标题' => $payload['welcome_title'],
                    '更新Logo' => $newPath !== null,
                    '恢复默认Logo' => $removeLogo && $newPath === null,
                ]);
            }, 3);
        } catch (\Throwable $error) {
            if ($newPath) {
                $disk->delete($newPath);
            }
            throw $error;
        }

        if (($newPath || $removeLogo) && $previous !== '' && str_starts_with($previous, 'brand-assets/')) {
            $disk->delete($previous);
        }

        return redirect('/admin/manage#branding')->with('message', '企业信息与品牌展示已保存。');
    }

    public function brandAsset(string $file)
    {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        abort_unless(isset($types[$extension]), 404);
        $disk = Storage::disk('local');
        $path = 'brand-assets/'.$file;
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => $types[$extension],
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function exportProducts(Request $request)
    {
        $headers = ['商品ID', '商品编码(SKU)', '条形码', '商品名称', '分类', '规格', '计量单位', '单价（元）', '税率(%)', '安全库存', '默认供应商', '可订状态', '批次追溯', '效期管理'];
        if ($request->boolean('template')) {
            $defaultTax = SystemSettings::get('default_tax_rate_bp') / 100;
            $cats = ProductOrder::categories();
            $sample = [
                $headers,
                ['', 'SKU-1001', '6901234567890', 'A4 高白复印纸', $cats[0] ?? '主营商品', '70g 500张×8包/箱', '箱', 168.00, $defaultTax, 10, '', '可订', '按需登记', '不限效期'],
                ['', 'SKU-1002', '', '丁腈防护手套', $cats[1] ?? '标准配件', 'L码 100只/盒', '盒', 26.50, $defaultTax, 20, '', '可订', '实送时必填', '必填效期'],
            ];
            $guide = [
                ['字段', '说明'],
                ['商品ID / 商品编码(SKU)', '新增商品请留空商品ID；填写已有商品ID或已有SKU时按其匹配更新。SKU如填写须全局唯一。'],
                ['条形码', '选填（如 69 国际商品条码），支持扫码枪检索订货与盘点。'],
                ['商品名称 / 分类 / 规格 / 计量单位', '均为必填项。未填ID和SKU时，按「商品名称 + 规格 + 计量单位」匹配已有商品更新，未命中则自动新增。'],
                ['单价（元）', '填 0 至 999999.99 的含税单价（最多两位小数），留空表示待定价。'],
                ['税率(%)', '填 0 至 100 的数字（如 13、9、3、0），留空默认使用系统默认税率。'],
                ['安全库存', '选填（0 至 999999.99），低于此数值将在进销存与采购汇总触发补货缺口预警。'],
                ['默认供应商', '选填，需与「供应商管理」中的名称一致，用于生成采购缺口补货单。'],
                ['可订状态', '填「可订」或「下架」，留空默认为可订。'],
                ['批次追溯', '填「实送时必填」或「按需登记」，留空默认为按需登记。'],
                ['效期管理', '填「必填效期」或「不限效期」，留空默认为不限效期（适合无保质期的工业品/百货）。'],
            ];
            return response()->download(Workbook::make(['商品清单' => $sample, '填写说明' => $guide]), '商品导入模板.xlsx',
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
        }

        [$builder] = $this->productFilters($request);
        $supplierNames = DB::table('upstream_suppliers')->pluck('name', 'id');
        $rows = [$headers];
        foreach ($builder->get() as $p) {
            $rows[] = [
                (int) $p->id,
                $p->sku ?? '',
                $p->barcode ?? '',
                $p->name,
                $p->category,
                $p->spec,
                $p->measure,
                $p->price_cents === null ? '' : $p->price_cents / 100,
                ($p->tax_rate_bp ?? 0) / 100,
                (($p->safety_stock ?? 0) > 0) ? $p->safety_stock / 100 : 0,
                $p->default_supplier_id ? ($supplierNames[$p->default_supplier_id] ?? '') : '',
                $p->active ? '可订' : '下架',
                $p->trace_required ? '实送时必填' : '按需登记',
                ($p->expiry_required ?? false) ? '必填效期' : '不限效期',
            ];
        }
        return response()->download(Workbook::make(['商品清单' => $rows]), '商品清单-'.now()->toDateString().'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    public function importProducts(Request $request)
    {
        $request->validate(['file' => 'required|file|max:5120']);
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
            'id' => ['商品ID', 'ID'],
            'sku' => ['商品编码(SKU)', '商品编码（SKU）', '商品编码', 'SKU', '货号'],
            'barcode' => ['条形码', '商品条码', '条码'],
            'name' => ['商品名称', '名称', '商品'],
            'category' => ['分类', '商品分类'],
            'spec' => ['规格', '型号规格'],
            'measure' => ['计量单位', '单位'],
            'price' => ['单价（元）', '单价(元)', '单价', '每计量单位单价（元）', '含税单价（元）'],
            'tax_rate' => ['税率(%)', '税率（%）', '税率'],
            'safety_stock' => ['安全库存', '最低库存', '预警库存'],
            'supplier' => ['默认供应商', '主供应商', '供应商'],
            'active' => ['可订状态', '状态'],
            'trace' => ['批次追溯', '追溯'],
            'expiry' => ['效期管理', '保质期管理', '有效期管理'],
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
        foreach (['name', 'category', 'spec', 'measure'] as $requiredCol) {
            if (!isset($columns[$requiredCol])) {
                throw ValidationException::withMessages(['file' => '表头需包含：商品名称、分类、规格、计量单位。可先下载导入模板。']);
            }
        }

        $defaultTaxBp = (int) SystemSettings::get('default_tax_rate_bp');
        $suppliersByName = DB::table('upstream_suppliers')->get(['id', 'name'])->keyBy(fn ($s) => mb_strtolower($s->name));
        $parsed = [];
        $seenIds = [];
        $seenSkus = [];
        $seenKeys = [];
        for ($i = $headerIndex + 1; $i < count($rawRows); $i++) {
            $cells = $rawRows[$i];
            $empty = true;
            foreach ($cells as $cell) {
                if (trim((string) $cell) !== '') {
                    $empty = false;
                    break;
                }
            }
            if ($empty) continue;

            $lineNo = $i + 1;
            $read = fn (string $key): string => isset($columns[$key]) ? trim((string) ($cells[$columns[$key]] ?? '')) : '';

            $idText = $read('id');
            $id = null;
            if ($idText !== '') {
                if (!ctype_digit($idText) || (int) $idText <= 0) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：商品ID须为正整数。"]);
                }
                $id = (int) $idText;
                if (isset($seenIds[$id])) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行与第 {$seenIds[$id]} 行商品ID重复（#{$id}）。"]);
                }
                $seenIds[$id] = $lineNo;
            }

            $sku = $read('sku');
            if ($sku !== '') {
                if (mb_strlen($sku) > 40) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：商品编码(SKU)最多 40 个字符。"]);
                }
                $skuKey = mb_strtolower($sku);
                if (isset($seenSkus[$skuKey])) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行与第 {$seenSkus[$skuKey]} 行商品编码(SKU)重复（{$sku}）。"]);
                }
                $seenSkus[$skuKey] = $lineNo;
            } else {
                $sku = null;
            }

            $barcode = $read('barcode');
            if ($barcode !== '' && mb_strlen($barcode) > 40) {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：条形码最多 40 个字符。"]);
            }
            $barcode = $barcode !== '' ? $barcode : null;

            $name = $read('name');
            $category = $read('category');
            $spec = $read('spec');
            $measure = $read('measure');
            if ($name === '' || $category === '' || $spec === '' || $measure === '') {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：商品名称、分类、规格、计量单位均不能为空。"]);
            }
            if (mb_strlen($name) > 80 || mb_strlen($category) > 40 || mb_strlen($spec) > 80 || mb_strlen($measure) > 12) {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：名称或规格超过字数限制（名称/规格最多 80 字，分类 40 字，单位 12 字）。"]);
            }

            $key = json_encode([mb_strtolower($name), mb_strtolower($spec), mb_strtolower($measure)], JSON_UNESCAPED_UNICODE);
            if (isset($seenKeys[$key])) {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行与第 {$seenKeys[$key]} 行商品（{$name} / {$spec} / {$measure}）重复。"]);
            }
            $seenKeys[$key] = $lineNo;

            $priceText = $read('price');
            $priceCents = null;
            if ($priceText !== '') {
                try {
                    $priceCents = \App\Services\Money::parse($priceText, 'file', '单价');
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：单价格式无效，请填 0 至 999999.99 的数字。"]);
                }
            }

            $taxText = trim(rtrim($read('tax_rate'), '%'));
            $taxRateBp = $defaultTaxBp;
            if ($taxText !== '') {
                try {
                    $taxRateBp = \App\Services\Money::parse($taxText, 'file', '税率', 3);
                    if ($taxRateBp > 10000) {
                        throw new \RuntimeException('tax > 100');
                    }
                } catch (\Throwable) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：税率须为 0 至 100 的数字（最多两位小数）。"]);
                }
            }

            $safetyText = $read('safety_stock');
            $safetyStock = 0;
            if ($safetyText !== '') {
                try {
                    $safetyStock = Quantity::parse($safetyText);
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：安全库存格式无效，请填 0 至 999999.99 的数字。"]);
                }
            }

            $supplierText = $read('supplier');
            $supplierId = null;
            if ($supplierText !== '') {
                $supplierKey = mb_strtolower($supplierText);
                if (!$suppliersByName->has($supplierKey)) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：未找到供应商“{$supplierText}”，请先在供应商管理中添加。"]);
                }
                $supplierId = (int) $suppliersByName->get($supplierKey)->id;
            }

            $activeText = $read('active');
            if ($activeText === '' || in_array($activeText, ['可订', '在售', '启用', '已启用', '是', '1'], true)) {
                $active = true;
            } elseif (in_array($activeText, ['下架', '已下架', '停用', '已停用', '否', '0'], true)) {
                $active = false;
            } else {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：可订状态请填“可订”或“下架”。"]);
            }

            $traceText = $read('trace');
            if ($traceText === '' || in_array($traceText, ['按需登记', '按需', '否', '0'], true)) {
                $trace = false;
            } elseif (in_array($traceText, ['实送时必填', '必填', '是', '1'], true)) {
                $trace = true;
            } else {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：批次追溯请填“实送时必填”或“按需登记”。"]);
            }

            $expiryText = $read('expiry');
            if ($expiryText === '' || in_array($expiryText, ['不限效期', '选填效期', '选填', '否', '0'], true)) {
                $expiry = false;
            } elseif (in_array($expiryText, ['必填效期', '必填', '是', '1'], true)) {
                $expiry = true;
            } else {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：效期管理请填“必填效期”或“不限效期”。"]);
            }

            $parsed[] = [
                'line' => $lineNo, 'id' => $id, 'sku' => $sku, 'barcode' => $barcode,
                'name' => $name, 'category' => $category, 'spec' => $spec, 'measure' => $measure,
                'price_cents' => $priceCents, 'tax_rate_bp' => $taxRateBp,
                'safety_stock' => $safetyStock, 'default_supplier_id' => $supplierId,
                'active' => $active, 'trace_required' => $trace, 'expiry_required' => $expiry,
            ];
        }

        if (!$parsed) {
            throw ValidationException::withMessages(['file' => '没有可导入的商品数据。']);
        }
        if (count($parsed) > 1000) {
            throw ValidationException::withMessages(['file' => '单次最多导入 1000 条商品。']);
        }

        $hasSkuCol = isset($columns['sku']);
        $hasBarcodeCol = isset($columns['barcode']);
        $hasPriceCol = isset($columns['price']);
        $hasActiveCol = isset($columns['active']);
        $hasTraceCol = isset($columns['trace']);
        $hasTaxCol = isset($columns['tax_rate']);
        $hasSafetyCol = isset($columns['safety_stock']);
        $hasSupplierCol = isset($columns['supplier']);
        $hasExpiryCol = isset($columns['expiry']);

        try {
            $summary = DB::transaction(function () use (
                $parsed, $request, $hasSkuCol, $hasBarcodeCol, $hasPriceCol,
                $hasActiveCol, $hasTraceCol, $hasTaxCol, $hasSafetyCol, $hasSupplierCol, $hasExpiryCol
            ) {
                $created = $updated = $repriced = 0;
                $now = now();
                $matchedProductLines = [];
                $existingRows = DB::table('products')->orderBy('id')->lockForUpdate()->get();
                $byId = $existingRows->keyBy('id');
                $bySku = $existingRows->filter(fn ($p) => !empty($p->sku))->keyBy(fn ($p) => mb_strtolower($p->sku));
                $byTuple = [];
                foreach ($existingRows as $p) {
                    $byTuple[json_encode([mb_strtolower($p->name), mb_strtolower($p->spec), mb_strtolower($p->measure)], JSON_UNESCAPED_UNICODE)] = $p;
                }

                // Resolve and check cross-key duplicates before writing anything.
                $resolved = [];
                foreach ($parsed as $row) {
                    $lineNo = $row['line'];
                    $existing = null;
                    if ($row['id'] !== null) {
                        $existing = $byId->get($row['id']);
                        if (!$existing) {
                            throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：商品ID #{$row['id']} 不存在。"]);
                        }
                    } elseif ($row['sku'] !== null) {
                        $existing = $bySku->get(mb_strtolower($row['sku']));
                    }
                    if (!$existing && $row['id'] === null) {
                        $tuple = json_encode([mb_strtolower($row['name']), mb_strtolower($row['spec']), mb_strtolower($row['measure'])], JSON_UNESCAPED_UNICODE);
                        $existing = $byTuple[$tuple] ?? null;
                    }
                    if ($existing) {
                        if (isset($matchedProductLines[$existing->id])) {
                            throw ValidationException::withMessages(['file' => "第 {$lineNo} 行与第 {$matchedProductLines[$existing->id]} 行匹配到同一已有商品（#{$existing->id} {$existing->name}），请合并后再导入。"]);
                        }
                        $matchedProductLines[$existing->id] = $lineNo;
                    }
                    $resolved[] = [$row, $existing];
                }

                usort($resolved, fn ($a, $b) => ($a[1]->id ?? PHP_INT_MAX) <=> ($b[1]->id ?? PHP_INT_MAX));

                foreach ($resolved as [$row, $existing]) {
                    $lineNo = $row['line'];
                    $rowTuple = json_encode([mb_strtolower($row['name']), mb_strtolower($row['spec']), mb_strtolower($row['measure'])], JSON_UNESCAPED_UNICODE);
                    if ($existing) {
                        $tupleOwner = $byTuple[$rowTuple] ?? null;
                        if ($tupleOwner && (int) $tupleOwner->id !== (int) $existing->id) {
                            throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：已存在相同名称、规格与计量单位的其它商品。"]);
                        }
                    }

                    $nextSku = $hasSkuCol ? $row['sku'] : ($existing->sku ?? null);
                    if ($nextSku !== null) {
                        $skuOwner = $bySku->get(mb_strtolower($nextSku));
                        if ($skuOwner && (!$existing || (int) $skuOwner->id !== (int) $existing->id)) {
                            throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：商品编码(SKU) {$nextSku} 已被其他商品占用。"]);
                        }
                    }

                    $nextPrice = $hasPriceCol || !$existing
                        ? $row['price_cents']
                        : ($existing->price_cents === null ? null : (int) $existing->price_cents);
                    $payload = [
                        'sku' => $nextSku,
                        'barcode' => $hasBarcodeCol ? $row['barcode'] : ($existing->barcode ?? null),
                        'name' => $row['name'],
                        'category' => $row['category'],
                        'spec' => $row['spec'],
                        'measure' => $row['measure'],
                        'price_cents' => $nextPrice,
                        'tax_rate_bp' => $hasTaxCol || !$existing ? $row['tax_rate_bp'] : (int) ($existing->tax_rate_bp ?? 0),
                        'safety_stock' => $hasSafetyCol || !$existing ? $row['safety_stock'] : (int) ($existing->safety_stock ?? 0),
                        'default_supplier_id' => $hasSupplierCol || !$existing ? $row['default_supplier_id'] : ($existing->default_supplier_id ?? null),
                        'active' => $hasActiveCol || !$existing ? $row['active'] : (bool) $existing->active,
                        'trace_required' => $hasTraceCol || !$existing ? $row['trace_required'] : (bool) $existing->trace_required,
                        'expiry_required' => $hasExpiryCol || !$existing ? $row['expiry_required'] : (bool) ($existing->expiry_required ?? false),
                        'updated_at' => $now,
                    ];

                    if (!$existing) {
                        $newId = DB::table('products')->insertGetId($payload + ['image' => null, 'created_at' => $now]);
                        if ($nextSku !== null) {
                            $bySku->put(mb_strtolower($nextSku), (object) ['id' => $newId, 'sku' => $nextSku]);
                        }
                        $byTuple[$rowTuple] = (object) ['id' => $newId];
                        $created++;
                        continue;
                    }

                    if (($row['measure'] !== $existing->measure || $row['spec'] !== $existing->spec)
                        && (DB::table('stock_movements')->where('product_id', $existing->id)->lockForUpdate()->first()
                            || DB::table('order_lines as l')->join('orders as o', 'o.id', '=', 'l.order_id')
                                ->where('l.product_id', $existing->id)->where('o.status', 'submitted')->exists())) {
                        throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：{$existing->name} 已有库存流水或未完成订单，请新增商品以更换规格或单位。"]);
                    }

                    $oldPrice = $existing->price_cents === null ? null : (int) $existing->price_cents;
                    if ($oldPrice !== $nextPrice) {
                        $repriced++;
                    }
                    DB::table('products')->whereId($existing->id)->update($payload);
                    if ($nextSku !== null) {
                        $bySku->put(mb_strtolower($nextSku), (object) ['id' => $existing->id, 'sku' => $nextSku]);
                    }
                    $oldTuple = json_encode([mb_strtolower($existing->name), mb_strtolower($existing->spec), mb_strtolower($existing->measure)], JSON_UNESCAPED_UNICODE);
                    if ($oldTuple !== $rowTuple && isset($byTuple[$oldTuple]) && (int) $byTuple[$oldTuple]->id === (int) $existing->id) {
                        unset($byTuple[$oldTuple]);
                    }
                    $byTuple[$rowTuple] = (object) ['id' => $existing->id];
                    $updated++;
                }

                OperationLog::record($request->user()->id, '批量导入商品', '商品目录', [
                    '新增' => $created, '更新' => $updated, '改价' => $repriced,
                ]);
                return [$created, $updated, $repriced];
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['file' => '导入过程中检测到重复商品名称/规格/单位或 SKU 冲突，请核对大小写重复后重试。']);
        }

        [$created, $updated, $repriced] = $summary;
        return redirect('/admin/manage#products')
            ->with('message', sprintf('导入完成：新增 %d 种，更新 %d 种（其中改价 %d 种）。', $created, $updated, $repriced));
    }

    public function unit(Request $request)
    {
        $id = $request->integer('id');
        $buyer = DB::table('users')->where(['unit_id' => $id, 'role' => 'buyer'])->first();
        $data = $request->validate([
            'id' => 'nullable|exists:units,id',
            'name' => ['required', 'string', 'max:100', Rule::unique('units')->ignore($id)],
            'contact' => 'required|string|max:60',
            'phone' => 'required|string|max:40',
            'address' => 'required|string|max:220',
            'discount' => 'nullable|numeric|min:1|max:200|decimal:0,2',
            'credit_limit' => 'nullable|numeric|min:0|max:9999999.99|decimal:0,2',
            'credit_days' => 'nullable|integer|min:0|max:365',
            'route_name' => 'nullable|string|max:60',
            'username' => ['required', 'alpha_dash:ascii', 'max:60', Rule::unique('users')->ignore($buyer?->id)],
            'account_password' => [$buyer ? 'nullable' : 'required', 'string', 'min:10', function ($attribute, $value, $fail) {
                if (strlen($value) > 72) $fail('密码最多 72 字节。');
            }],
            'active' => 'required|boolean',
        ]);
        $discountBp = isset($data['discount']) && $data['discount'] !== ''
            ? \App\Services\Money::parse($data['discount'], 'discount', '客户折扣率(%)', 3)
            : 10000;
        $creditLimitCents = isset($data['credit_limit']) && $data['credit_limit'] !== ''
            ? \App\Services\Money::parse($data['credit_limit'], 'credit_limit', '信用额度', 7)
            : 0;
        $creditDays = (int) ($data['credit_days'] ?? 0);

        try {
            DB::transaction(function () use ($request, $data, $discountBp, $creditLimitCents, $creditDays, $id) {
                $existingUnit = $id ? DB::table('units')->lockForUpdate()->find($id) : null;
                $buyerRow = $id ? User::where('unit_id', $id)->where('role', 'buyer')->lockForUpdate()->first() : null;
                $values = collect($data)->only(['name', 'contact', 'phone', 'address'])->all()
                    + ['discount_bp' => $discountBp, 'credit_limit_cents' => $creditLimitCents, 'credit_days' => $creditDays, 'route_name' => trim((string) ($data['route_name'] ?? '')), 'updated_at' => now()];
                if ($id) DB::table('units')->whereId($id)->update($values);
                $unit = $id ?: DB::table('units')->insertGetId($values + ['created_at' => now()]);
                $account = ['username' => $data['username'], 'name' => $data['name'], 'role' => 'buyer', 'active' => $data['active'], 'unit_id' => $unit];
                if (!empty($data['account_password'])) $account['password'] = $data['account_password'];
                if ($buyerRow) {
                    $buyerRow->fill($account);
                    if (!empty($data['account_password'])) {
                        $buyerRow->setRememberToken(null);
                        $buyerRow->auth_version = ((int) ($buyerRow->auth_version ?: 1)) + 1;
                    }
                    $buyerRow->save();
                } else {
                    User::create($account);
                }
                OperationLog::record($request->user()->id, $id ? '更新客户单位' : '新增客户单位', $data['name'], [
                    '单位ID' => $unit,
                    '原折扣率(bp)' => $existingUnit?->discount_bp,
                    '新折扣率(bp)' => $discountBp,
                    '原信用额度(分)' => $existingUnit?->credit_limit_cents,
                    '新信用额度(分)' => $creditLimitCents,
                    '授信账期(天)' => $creditDays,
                    '配送路线' => $values['route_name'],
                    '联系人' => $values['contact'],
                    '电话' => $values['phone'],
                    '地址' => $values['address'],
                    '采购账号' => $data['username'],
                    '启用' => (bool) $data['active'],
                    '重置密码' => !empty($data['account_password']),
                ]);
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => '客户单位名称或采购账号已被占用，请更换后重试。']);
        }
        return back()->with('message', '客户单位和账号已保存。');
    }

    public function product(Request $request)
    {
        $id = $request->integer('id');
        $skuInput = trim((string) $request->input('sku', ''));
        $request->merge(['sku' => $skuInput !== '' ? $skuInput : null]);

        $data = $request->validate([
            'id' => 'nullable|exists:products,id',
            'sku' => ['nullable', 'string', 'max:40', Rule::unique('products', 'sku')->ignore($id)],
            'barcode' => 'nullable|string|max:40',
            'name' => ['required', 'string', 'max:80', Rule::unique('products')->where('spec', $request->input('spec'))->where('measure', $request->input('measure'))->ignore($id)],
            'category' => 'required|string|max:40',
            'spec' => 'required|string|max:80',
            'measure' => 'required|string|max:12',
            'active' => 'required|boolean',
            'price' => 'nullable',
            'tax_rate' => 'nullable|numeric|min:0|max:100|decimal:0,2',
            'safety_stock' => 'nullable|numeric|min:0|max:999999.99|decimal:0,2',
            'default_supplier_id' => 'nullable|integer|exists:upstream_suppliers,id',
            'trace_required' => 'sometimes|boolean',
            'expiry_required' => 'sometimes|boolean',
            'remove_image' => 'nullable|boolean',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120|dimensions:max_width=4096,max_height=4096',
        ]);
        $removeImage = $request->boolean('remove_image');
        $priceInput = isset($data['price']) ? trim((string) $data['price']) : '';
        $data['price_cents'] = $priceInput === '' ? null : \App\Services\Money::parse($priceInput, 'price', '基础单价');
        $data['tax_rate_bp'] = isset($data['tax_rate']) && $data['tax_rate'] !== ''
            ? \App\Services\Money::parse($data['tax_rate'], 'tax_rate', '税率(%)', 3)
            : (int) SystemSettings::get('default_tax_rate_bp');
        $safetyInput = isset($data['safety_stock']) ? trim((string) $data['safety_stock']) : '';
        $data['safety_stock'] = $safetyInput === '' ? 0 : Quantity::parse($safetyInput);
        $data['default_supplier_id'] = !empty($data['default_supplier_id']) ? (int) $data['default_supplier_id'] : null;
        $data['barcode'] = isset($data['barcode']) && trim((string) $data['barcode']) !== ''
            ? trim((string) $data['barcode'])
            : null;
        $data['expiry_required'] = $request->boolean('expiry_required');

        unset($data['id'], $data['price'], $data['tax_rate'], $data['image'], $data['remove_image']);
        $data['updated_at'] = now();
        $disk = Storage::disk('local');
        $path = null;
        if ($file = $request->file('image')) {
            $path = $file->storeAs('product-images', Str::uuid().'.'.$file->extension(), 'local');
            if (!$path) {
                throw ValidationException::withMessages(['image' => '图片保存失败，请重试。']);
            }
            $data['image'] = $path;
        } elseif ($removeImage) {
            $data['image'] = null;
        }

        try {
            $previous = DB::transaction(function () use ($id, $data, $request) {
                if (!$id) {
                    $newId = DB::table('products')->insertGetId($data + ['created_at' => now()]);
                    OperationLog::record($request->user()->id, '新增商品', $data['name'], [
                        '商品ID' => $newId, 'SKU' => $data['sku'], '单价（分）' => $data['price_cents'],
                        '税率(bp)' => $data['tax_rate_bp'], '可订' => (bool) $data['active'],
                    ]);
                    return null;
                }

                $product = DB::table('products')->lockForUpdate()->find($id);
                abort_unless($product, 404);
                if (($data['measure'] !== $product->measure || $data['spec'] !== $product->spec)
                    && (DB::table('stock_movements')->where('product_id', $id)->lockForUpdate()->first()
                        || DB::table('order_lines as l')->join('orders as o', 'o.id', '=', 'l.order_id')
                            ->where('l.product_id', $id)->where('o.status', 'submitted')->exists())) {
                    throw ValidationException::withMessages(['measure' => '已有库存流水或未完成订单，请新增商品以更换规格或单位。']);
                }
                DB::table('products')->whereId($id)->update($data);
                $oldPrice = $product->price_cents === null ? null : (int) $product->price_cents;
                if ($oldPrice !== $data['price_cents']) {
                    OperationLog::record($request->user()->id, '修改商品基础价', $product->name,
                        ['原单价（分）' => $oldPrice, '新单价（分）' => $data['price_cents']]);
                }
                $oldTax = (int) ($product->tax_rate_bp ?? 0);
                if ($oldTax !== (int) $data['tax_rate_bp'] || (bool) $product->active !== (bool) $data['active']) {
                    OperationLog::record($request->user()->id, '更新商品状态与税率', $product->name, [
                        '原税率(bp)' => $oldTax, '新税率(bp)' => $data['tax_rate_bp'],
                        '原可订' => (bool) $product->active, '新可订' => (bool) $data['active'],
                    ]);
                }
                return $product->image;
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            if ($path) $disk->delete($path);
            throw ValidationException::withMessages(['name' => '商品编码(SKU)或名称+规格+计量单位组合已存在，请核对后重试。']);
        } catch (\Throwable $error) {
            if ($path) $disk->delete($path);
            throw $error;
        }

        if (($path || $removeImage) && $previous && str_starts_with($previous, 'product-images/')) {
            $disk->delete($previous);
        }

        return back()->with('message', '商品已保存。');
    }
}
