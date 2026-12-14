<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OperationLog;
use App\Services\ProductOrder;
use App\Services\Quantity;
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
            ->when($query !== '', fn ($items) => $items->whereLike('name', '%'.$query.'%'))
            ->when($selectedCategory !== '', fn ($items) => $items->where('category', $selectedCategory))
            ->when($stock === 'available', fn ($items) => $items->where('active', true)->whereNotNull('price_cents'))
            ->when($stock === 'unpriced', fn ($items) => $items->where('active', true)->whereNull('price_cents'))
            ->when($stock === 'inactive', fn ($items) => $items->where('active', false)));

        return [$builder, $query, $selectedCategory, $stock, $perPage];
    }

    public function manage(Request $request)
    {
        $units=DB::table('units')->orderBy('id')->get();
        [$builder, $query, $selectedCategory, $stock, $perPage] = $this->productFilters($request);
        $categories = collect(ProductOrder::CATEGORIES)
            ->merge(DB::table('products')->distinct()->pluck('category'))
            ->unique()->values();
        $products = $builder
            ->paginate($perPage)
            ->withQueryString()
            ->fragment('products');
        $buyers=DB::table('users')->where('role','buyer')->get()->keyBy('unit_id');
        $staffAccounts=User::whereIn('role',array_keys(User::STAFF_ROLES))->orderBy('role')->orderBy('name')->get();
        return view('portal',compact('staffAccounts','units','products','buyers','query','categories','selectedCategory','stock','perPage')+['page'=>'manage']);
    }

    public function exportProducts(Request $request)
    {
        $headers = ['商品ID', '商品名称', '分类', '规格', '计量单位', '单价（元）', '可订状态', '批次追溯'];
        if ($request->boolean('template')) {
            $sample = [
                $headers,
                ['', '东北珍珠米', '大米', '25kg 真空包装', '斤', 4.5, '可订', '实送时必填'],
                ['', '土豆', '蔬菜', '散装', '斤', 2.8, '可订', '按需登记'],
            ];
            $guide = [
                ['字段', '说明'],
                ['商品ID', '新增商品请留空；填写已有商品ID时按ID更新（可同步改名或改价）。'],
                ['商品名称 / 分类 / 规格 / 计量单位', '均为必填项。未填商品ID时，按「商品名称 + 规格 + 计量单位」匹配已有商品更新，未命中则自动新增。'],
                ['单价（元）', '填 0 至 999999.99 的数字（最多两位小数），留空表示待定价。'],
                ['可订状态', '填「可订」或「下架」，留空默认为可订。'],
                ['批次追溯', '填「实送时必填」或「按需登记」，留空默认为按需登记。'],
            ];
            return response()->download(Workbook::make(['商品清单' => $sample, '填写说明' => $guide]), '商品导入模板.xlsx',
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
        }

        [$builder] = $this->productFilters($request);
        $rows = [$headers];
        foreach ($builder->get() as $p) {
            $rows[] = [
                (int) $p->id,
                $p->name,
                $p->category,
                $p->spec,
                $p->measure,
                $p->price_cents === null ? '' : $p->price_cents / 100,
                $p->active ? '可订' : '下架',
                $p->trace_required ? '实送时必填' : '按需登记',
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
            'name' => ['商品名称', '名称', '商品'],
            'category' => ['分类', '商品分类'],
            'spec' => ['规格'],
            'measure' => ['计量单位', '单位'],
            'price' => ['单价（元）', '单价(元)', '单价', '每计量单位单价（元）'],
            'active' => ['可订状态', '状态'],
            'trace' => ['批次追溯', '追溯'],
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

        $parsed = [];
        $seenIds = [];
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

            $key = json_encode([$name, $spec, $measure], JSON_UNESCAPED_UNICODE);
            if (isset($seenKeys[$key])) {
                throw ValidationException::withMessages(['file' => "第 {$lineNo} 行与第 {$seenKeys[$key]} 行商品（{$name} / {$spec} / {$measure}）重复。"]);
            }
            $seenKeys[$key] = $lineNo;

            $priceText = $read('price');
            $priceCents = null;
            if ($priceText !== '') {
                try {
                    $priceCents = Quantity::parse($priceText);
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：单价格式无效，请填 0 至 999999.99 的数字。"]);
                }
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

            $parsed[] = [
                'line' => $lineNo, 'id' => $id, 'name' => $name, 'category' => $category,
                'spec' => $spec, 'measure' => $measure, 'price_cents' => $priceCents,
                'active' => $active, 'trace_required' => $trace,
            ];
        }

        if (!$parsed) {
            throw ValidationException::withMessages(['file' => '没有可导入的商品数据。']);
        }
        if (count($parsed) > 1000) {
            throw ValidationException::withMessages(['file' => '单次最多导入 1000 条商品。']);
        }

        $summary = DB::transaction(function () use ($parsed, $request) {
            $created = $updated = $repriced = 0;
            $now = now();
            foreach ($parsed as $row) {
                $lineNo = $row['line'];
                $existing = null;
                if ($row['id'] !== null) {
                    $existing = DB::table('products')->lockForUpdate()->find($row['id']);
                    if (!$existing) {
                        throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：商品ID #{$row['id']} 不存在。"]);
                    }
                    $conflict = DB::table('products')
                        ->where(['name' => $row['name'], 'spec' => $row['spec'], 'measure' => $row['measure']])
                        ->where('id', '!=', $existing->id)->exists();
                    if ($conflict) {
                        throw ValidationException::withMessages(['file' => "第 {$lineNo} 行：已存在相同名称、规格与计量单位的其它商品。"]);
                    }
                } else {
                    $existing = DB::table('products')
                        ->where(['name' => $row['name'], 'spec' => $row['spec'], 'measure' => $row['measure']])
                        ->lockForUpdate()->first();
                }

                $payload = [
                    'name' => $row['name'], 'category' => $row['category'], 'spec' => $row['spec'],
                    'measure' => $row['measure'], 'price_cents' => $row['price_cents'],
                    'active' => $row['active'], 'trace_required' => $row['trace_required'],
                    'updated_at' => $now,
                ];

                if (!$existing) {
                    DB::table('products')->insert($payload + ['image' => null, 'created_at' => $now]);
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
                if ($oldPrice !== $row['price_cents']) {
                    $repriced++;
                }
                DB::table('products')->whereId($existing->id)->update($payload);
                $updated++;
            }

            OperationLog::record($request->user()->id, '批量导入商品', '商品目录', [
                '新增' => $created, '更新' => $updated, '改价' => $repriced,
            ]);
            return [$created, $updated, $repriced];
        }, 3);

        [$created, $updated, $repriced] = $summary;
        return redirect('/admin/manage#products')
            ->with('message', sprintf('导入完成：新增 %d 种，更新 %d 种（其中改价 %d 种）。', $created, $updated, $repriced));
    }

    public function unit(Request $request)
    {
        $id=$request->integer('id');
        $buyer=DB::table('users')->where(['unit_id'=>$id,'role'=>'buyer'])->first();
        $data=$request->validate(['id'=>'nullable|exists:units,id','name'=>['required','string','max:100',Rule::unique('units')->ignore($id)],
            'contact'=>'required|string|max:60','phone'=>'required|string|max:40','address'=>'required|string|max:220',
            'username'=>['required','alpha_dash:ascii','max:60',Rule::unique('users')->ignore($buyer?->id)],
            'account_password'=>[$buyer?'nullable':'required','string','min:10',function ($attribute,$value,$fail) {
                if (strlen($value)>72) $fail('密码最多 72 字节。');
            }],'active'=>'required|boolean']);
        DB::transaction(function () use ($data,$buyer,$id) {
            $values=collect($data)->only(['name','contact','phone','address'])->all()+['updated_at'=>now()];
            if ($id) DB::table('units')->whereId($id)->update($values);
            $unit=$id?:DB::table('units')->insertGetId($values+['created_at'=>now()]);
            $account=['username'=>$data['username'],'name'=>$data['name'],'role'=>'buyer','active'=>$data['active'],'unit_id'=>$unit];
            if (!empty($data['account_password'])) $account['password']=$data['account_password'];
            if ($buyer) User::findOrFail($buyer->id)->update($account);
            else User::create($account);
        },3);
        return back()->with('message','单位和账号已保存。');
    }

    public function product(Request $request)
    {
        $id=$request->integer('id');
        $data=$request->validate(['id'=>'nullable|exists:products,id',
            'name'=>['required','string','max:80',Rule::unique('products')->where('spec',$request->input('spec'))->where('measure',$request->input('measure'))->ignore($id)],
            'category'=>'required|string|max:40','spec'=>'required|string|max:80','measure'=>'required|string|max:12','active'=>'required|boolean','price'=>'nullable','trace_required'=>'sometimes|boolean',
            'remove_image'=>'nullable|boolean',
            'image'=>'nullable|image|mimes:jpg,jpeg,png,webp|max:5120|dimensions:max_width=4096,max_height=4096']);
        $removeImage = $request->boolean('remove_image');
        $priceInput = isset($data['price']) ? trim((string) $data['price']) : '';
        $data['price_cents'] = $priceInput === '' ? null : Quantity::parse($priceInput);
        unset($data['id'],$data['price'],$data['image'],$data['remove_image']);
        $data['updated_at']=now();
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
                    DB::table('products')->insert($data + ['created_at' => now()]);
                    return null;
                }

                $product = DB::table('products')->lockForUpdate()->find($id);
                abort_unless($product, 404);
                if (($data['measure'] !== $product->measure || $data['spec'] !== $product->spec)
                    && (DB::table('stock_movements')->where('product_id',$id)->lockForUpdate()->first()
                        || DB::table('order_lines as l')->join('orders as o','o.id','=','l.order_id')
                            ->where('l.product_id',$id)->where('o.status','submitted')->exists())) {
                    throw ValidationException::withMessages(['measure'=>'已有库存流水或未完成订单，请新增商品以更换规格或单位。']);
                }
                DB::table('products')->whereId($id)->update($data);
                $oldPrice = $product->price_cents === null ? null : (int) $product->price_cents;
                if ($oldPrice !== $data['price_cents']) {
                    OperationLog::record($request->user()->id,'修改商品基础价',$product->name,
                        ['原单价（分）'=>$oldPrice,'新单价（分）'=>$data['price_cents']]);
                }
                return $product->image;
            }, 3);
        } catch (\Throwable $error) {
            if ($path) $disk->delete($path);
            throw $error;
        }

        if (($path || $removeImage) && $previous && str_starts_with($previous, 'product-images/')) {
            $disk->delete($previous);
        }

        return back()->with('message','商品已保存。');
    }
}
