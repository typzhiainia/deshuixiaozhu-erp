<?php
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
Artisan::command('procurement:admin {username}',function () {
    $username=$this->argument('username');
    if (!preg_match('/^[a-zA-Z0-9_-]{1,60}$/D',$username) || User::where('username',$username)->exists()) {
        $this->error('账号格式有误，或账号已经存在。');
        return 1;
    }
    $p=$this->secret('管理员密码（10–72 字节）');
    if (!is_string($p) || strlen($p)<10 || strlen($p)>72 || $p!==$this->secret('再次输入密码')) {
        $this->error('两次密码须一致，长度 10–72 字节。');
        return 1;
    }
    User::create(['username'=>$username,'name'=>'管理员','role'=>'admin','password'=>$p,'active'=>true]);
    $this->info('管理员账号已创建。');
    return 0;
});

Artisan::command('procurement:password {username}', function () {
    $username = $this->argument('username');
    $user = User::where('username', $username)->first();
    if (!$user) {
        $this->error('未找到账号：'.$username);
        return 1;
    }
    $p = $this->secret('新密码（10–72 字节）');
    if (!is_string($p) || strlen($p) < 10 || strlen($p) > 72 || $p !== $this->secret('再次输入密码')) {
        $this->error('两次密码须一致，长度 10–72 字节。');
        return 1;
    }
    $user->password = $p;
    $user->setRememberToken(null);
    $user->auth_version = ((int) ($user->auth_version ?: 1)) + 1;
    $user->save();
    \App\Services\OperationLog::record($user->id, '命令行重置密码', $user->username, []);
    $this->info('密码已重置。');
    return 0;
})->purpose('重置指定账号的登录密码');

Artisan::command('procurement:demo {--preset= : 行业预设（general/food/hardware/office/daily）}',function () {
    if (!app()->environment('local') || config('database.default')!=='sqlite' || User::exists()) {
        $this->error('演示数据仅可导入本地空 SQLite 数据库。');
        return 1;
    }
    $requestedPreset = $this->option('preset');
    $presetKey = $requestedPreset ?: 'food';
    if (!isset(\App\Services\SystemSettings::PRESETS[$presetKey])) {
        $this->error('未知行业预设：'.$presetKey.'（可选：'.implode(', ', array_keys(\App\Services\SystemSettings::PRESETS)).'）');
        return 1;
    }
    $password = bin2hex(random_bytes(12));
    Illuminate\Support\Facades\DB::transaction(function () use ($password, $requestedPreset, $presetKey) {
        $db = Illuminate\Support\Facades\DB::class;
        \App\Services\SystemSettings::applyPreset($presetKey);
        $taxBp = (int) \App\Services\SystemSettings::get('default_tax_rate_bp');
        User::create(['username'=>'demo-admin','name'=>'演示管理员','role'=>'admin','password'=>$password]);
        $demoUnits = match ($presetKey) {
            'hardware' => ['a' => '宏远建筑工程部', 'b' => '恒通机电维保站'],
            'office' => ['a' => '科创园行政采购部', 'b' => '汇智物业服务中心'],
            'daily' => ['a' => '悦邻生活便利店', 'b' => '星海连锁酒店客房部'],
            'general' => ['a' => '鑫旺优选零售店', 'b' => '捷达综合服务部'],
            default => ['a' => '鑫旺社区超市', 'b' => '老街川菜馆'],
        };
        foreach ($demoUnits as $key => $name) {
            $id = $db::table('units')->insertGetId([
                'name' => $name, 'contact' => '值班采购员', 'phone' => '000-00000000',
                'address' => $name.'收货区', 'discount_bp' => 10000, 'created_at' => now(), 'updated_at' => now(),
            ]);
            User::create(['username'=>'demo-'.$key,'name'=>$name,'role'=>'buyer','unit_id'=>$id,'password'=>$password]);
        }

        $catalogs = [
            'food' => [
                ['东北珍珠米','大米','25kg 真空包装','斤',450],['稻花香米','大米','10kg 编织袋','斤',680],
                ['泰国香米','大米','5kg 真空袋','斤',590],['特精小麦粉','面粉','25kg 袋装','斤',320],
                ['中筋雪花粉','面粉','25kg 袋装','斤',348],['玉米面','杂粮','20kg 袋装','斤',300],
                ['小米','杂粮','10kg 袋装','斤',650],['绿豆','杂粮','20kg 袋装','斤',780],
                ['干粉丝','干货','500g 袋装','袋',880],['一级大豆油','食用油','5L 桶装','升',890],
                ['菜籽油','食用油','5L 桶装','升',750],['压榨花生油','食用油','5L 桶装','升',1580],
                ['加碘精制盐','调味品','500g 袋装','袋',150],['特级酱油','调味品','500ml 瓶装','瓶',800],
                ['陈醋','调味品','500ml 瓶装','瓶',700],['十三香','调味品','45g 盒装','盒',560],
                ['土豆','蔬菜','散装','斤',280],['番茄','蔬菜','散装','斤',450],
                ['胡萝卜','蔬菜','散装','斤',320],['大白菜','蔬菜','散装','斤',180],
                ['洋葱','蔬菜','散装','斤',250],['青椒','蔬菜','散装','斤',480],
                ['茄子','蔬菜','散装','斤',380],['口蘑','蔬菜','散装','斤',980],
                ['鸡蛋','蛋类','30 枚/盘','斤',1280],
            ],
            'hardware' => [
                ['304不锈钢外六角螺栓','紧固件','M8×30 200套/盒','盒',4800],['高强度膨胀螺栓','紧固件','M10×100 50套/盒','盒',3600],
                ['PPR冷热水管','管材阀门','DN25×4m','根',1850],['黄铜球阀','管材阀门','DN20 6分内丝','个',2200],
                ['国标阻燃铜芯线','电工线缆','BV 2.5mm² 100m/卷','卷',21800],['防水工业插座箱','电工线缆','16A 三孔 IP65','套',6500],
                ['锂电无刷冲击钻','手动与电动工具','20V 双电套装','套',39800],['铬钒钢活动扳手','手动与电动工具','10寸 250mm','把',2800],
                ['中性硅酮结构胶','涂料辅材','300ml×24支/箱','箱',26400],['ABS安全帽','劳保安防','国标防砸透气型','顶',2500],
            ],
            'office' => [
                ['高白A4复印纸','办公用纸','70g 500张×8包/箱','箱',15800],['加厚牛皮档案盒','文具本册','A4 55mm背宽','个',450],
                ['按动中性签字笔','文具本册','0.5mm 黑色 12支/盒','盒',1680],['激光打印机硒鼓','打印耗材','标准容量 2600页','支',12800],
                ['丁腈一次性防护手套','劳保防护','L码 无粉 100只/盒','盒',2650],['大盘卷装擦手纸','清洁消杀','3层原生木浆 12卷/箱','箱',7800],
            ],
            'daily' => [
                ['原生木浆抽纸','纸品湿巾','3层120抽×24包/箱','箱',4680],['杀菌卫生湿巾','纸品湿巾','80片带盖×12包/箱','箱',5400],
                ['浓缩酵素洗衣液','衣物清洁','3kg×4桶/箱','箱',8800],['抑菌洗手液','个人护理','500ml×12瓶/箱','箱',7200],
                ['加厚平口垃圾袋','家居百货','50×60cm 100只/扎','扎',1350],['加厚一次性纸杯','一次性用品','250ml 1000只/箱','箱',6800],
            ],
            'general' => [
                ['标准周转物流箱','主营商品','600×400×320mm 加厚PP','个',4500],['工业级缠绕拉伸膜','包装辅料','50cm×15kg 机用透明','卷',12800],
                ['高粘封箱胶带','包装辅料','48mm×100y 72卷/箱','箱',16500],['热敏电子面单纸','办公耗材','100×150mm 500张/叠','叠',1850],
                ['静音平板手推车','工具设备','承重300kg 折叠扶手','台',19800],['防割耐磨劳保手套','标准配件','浸胶加厚 12双/打','打',2400],
            ],
        ];
        $items = $catalogs[$presetKey];
        foreach ($items as $idx => [$name, $category, $spec, $measure, $price]) {
            $sku = sprintf('%s-%04d', strtoupper(substr($presetKey, 0, 3)), $idx + 1);
            $barcode = sprintf('690%010d', ($idx + 1));
            $db::table('products')->insert([
                'sku' => $sku, 'barcode' => $barcode,
                'name' => $name, 'category' => $category, 'spec' => $spec, 'measure' => $measure,
                'price_cents' => $price, 'tax_rate_bp' => $requestedPreset ? $taxBp : 0,
                'expiry_required' => $presetKey === 'food' && $requestedPreset,
                'image' => null, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });
    $this->info("demo-admin、demo-a、demo-b 的本次演示密码：".$password);
    return 0;
});

Artisan::command('procurement:demo-orders {--fresh : 清空演示订单后重新生成} {--days=40 : 生成最近多少天的历史订单} {--force : 在非 SQLite 数据库强制执行}', function () {
    if (!app()->environment('local')) {
        $this->error('演示订单仅可在本机 local 环境生成。');
        return 1;
    }
    if (config('database.default') !== 'sqlite') {
        if (!$this->option('force') || !$this->confirm('当前不是 SQLite 数据库，确认要写入演示订单吗？')) {
            $this->error('演示订单默认仅允许在 SQLite 数据库生成；如确认在当前库执行，请加 --force 并确认。');
            return 1;
        }
    }
    mt_srand(20261129);
    $db = Illuminate\Support\Facades\DB::class;
    return $db::transaction(function () use ($db) {

    if ($this->option('fresh')) {
        $demoUsers = $db::table('users')->where('username', 'like', 'demo-%')->pluck('id');
        $stale = $db::table('orders')->whereIn('user_id', $demoUsers)->pluck('id');
        $staleLines = $db::table('order_lines')->whereIn('order_id', $stale)->select('id');
        $db::table('stock_movements')->whereIn('order_line_id', $staleLines)->orWhere('note', 'like', '演示%')->delete();
        if (\Illuminate\Support\Facades\Schema::hasTable('supplier_payments')) {
            $db::table('supplier_payments')->where('note', 'like', '演示%')->delete();
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('expenses')) {
            $db::table('expenses')->where('note', 'like', '演示%')->delete();
        }
        $db::table('order_lines')->whereIn('order_id', $stale)->delete();
        $db::table('orders')->whereIn('id', $stale)->delete();
        $db::table('receipts')->where('note', '演示线下收款')->delete();
        $db::table('operation_logs')->where('action', 'like', '演示%')->delete();
        $this->info(sprintf('已清理 %d 笔旧演示订单。', $stale->count()));

        // 清理旧演示单位及其关联数据（收货点、合同价、采购计划、收藏）
        $oldUnitIds = $db::table('users')->whereIn('id', $demoUsers)->whereNotNull('unit_id')
            ->distinct()->pluck('unit_id');
        if ($oldUnitIds->isNotEmpty()) {
            $db::table('delivery_sites')->whereIn('unit_id', $oldUnitIds)->delete();
            $db::table('contract_prices')->whereIn('unit_id', $oldUnitIds)->delete();
            $db::table('purchase_plans')->whereIn('unit_id', $oldUnitIds)->delete();
            $db::table('product_favorites')->whereIn('user_id', $demoUsers)->delete();
            $db::table('users')->whereIn('id', $demoUsers)->update(['unit_id' => null]);
            $db::table('units')->whereIn('id', $oldUnitIds)->delete();
        }
        $db::table('billing_entities')->where('name', '机关联合食堂')->delete();
    }

    if ($db::table('stock_movements')->exists()) {
        $this->error('已有库存流水，请加 --fresh 清理或使用独立演示库。');
        return 1;
    }

    $products = $db::table('products')->where('active', true)->get();
    if ($products->isEmpty()) {
        $this->error('还没有在售商品，请先在「基础设置」中添加商品。');
        return 1;
    }

    // 商品铺货：粮油店品类（大米、面粉、食用油、调料、蔬菜、蛋类）
    // [名称, 分类, 规格, 单位, 单价(分), 是否批次追溯, 订购量下限, 上限]
    $catalog = [
        ['东北珍珠米', '大米', '25kg 真空包装', '斤', 450, true, 10000, 30000],
        ['稻花香米', '大米', '10kg 编织袋', '斤', 680, true, 5000, 15000],
        ['泰国香米', '大米', '5kg 真空袋', '斤', 590, false, 3000, 8000],
        ['特精小麦粉', '面粉', '25kg 袋装', '斤', 320, true, 5000, 20000],
        ['中筋雪花粉', '面粉', '25kg 袋装', '斤', 348, false, 5000, 20000],
        ['玉米面', '杂粮', '20kg 袋装', '斤', 300, false, 2000, 10000],
        ['小米', '杂粮', '10kg 袋装', '斤', 650, false, 1000, 8000],
        ['绿豆', '杂粮', '20kg 袋装', '斤', 780, false, 2000, 10000],
        ['干粉丝', '干货', '500g 袋装', '袋', 880, false, 200, 1500],
        ['一级大豆油', '食用油', '5L 桶装', '升', 890, true, 2000, 10000],
        ['菜籽油', '食用油', '5L 桶装', '升', 750, true, 2000, 10000],
        ['压榨花生油', '食用油', '5L 桶装', '升', 1580, true, 1000, 5000],
        ['加碘精制盐', '调味品', '500g 袋装', '袋', 150, false, 100, 800],
        ['特级酱油', '调味品', '500ml 瓶装', '瓶', 800, false, 100, 1000],
        ['陈醋', '调味品', '500ml 瓶装', '瓶', 700, false, 100, 1000],
        ['十三香', '调味品', '45g 盒装', '盒', 560, false, 100, 600],
        ['土豆', '蔬菜', '散装', '斤', 280, false, 1000, 10000],
        ['番茄', '蔬菜', '散装', '斤', 450, true, 800, 8000],
        ['胡萝卜', '蔬菜', '散装', '斤', 320, false, 800, 8000],
        ['大白菜', '蔬菜', '散装', '斤', 180, false, 1000, 15000],
        ['洋葱', '蔬菜', '散装', '斤', 250, false, 800, 10000],
        ['青椒', '蔬菜', '散装', '斤', 480, false, 600, 6000],
        ['茄子', '蔬菜', '散装', '斤', 380, false, 600, 6000],
        ['口蘑', '蔬菜', '散装', '斤', 980, true, 400, 4000],
        ['鸡蛋', '蛋类', '30 枚/盘', '斤', 1280, false, 500, 5000],
    ];
    $ranges = [];
    foreach ($catalog as [$name, $category, $spec, $measure, $price, $trace, $low, $high]) {
        $payload = [
            'category' => $category, 'spec' => $spec, 'measure' => $measure,
            'price_cents' => $price, 'trace_required' => $trace, 'active' => true, 'updated_at' => now(),
        ];
        $existing = $db::table('products')->where('name', $name)->first();
        if ($existing) {
            $productId = $existing->id;
            $db::table('products')->where('id', $productId)->update($payload);
        } else {
            $productId = $db::table('products')->insertGetId($payload + [
                'name' => $name, 'image' => null, 'created_at' => now(),
            ]);
        }
        $ranges[$productId] = [$low, $high];
    }
    // 停用旧演示蔬菜（其余同名商品已在上方更新为粮油店规格）
    $db::table('products')->where('name', '花菜')->update(['active' => false, 'updated_at' => now()]);
    $products = $db::table('products')->where('active', true)->get();

    // 采购单位与订货账号（粮油店下游客户）
    $unitSeeds = [
        ['name'=>'鑫旺社区超市','contact'=>'值班采购员','phone'=>'138-0000-1001','address'=>'城东新区文华路 88 号','username'=>'demo-a'],
        ['name'=>'老街川菜馆','contact'=>'张采购','phone'=>'138-0000-1002','address'=>'城南农贸中心 B 库','username'=>'demo-b'],
        ['name'=>'机关职工食堂','contact'=>'李采购','phone'=>'138-0000-1003','address'=>'高新园区后勤服务中心 C 座','username'=>'demo-c'],
    ];
    $units = [];
    $createdAccounts = [];
    $password = bin2hex(random_bytes(12));
    foreach ($unitSeeds as $seed) {
        $unit = $db::table('units')->where('name', $seed['name'])->first();
        if (!$unit) {
            $id = $db::table('units')->insertGetId([
                'name'=>$seed['name'],'contact'=>$seed['contact'],'phone'=>$seed['phone'],
                'address'=>$seed['address'],'created_at'=>now(),'updated_at'=>now(),
            ]);
            $unit = $db::table('units')->find($id);
        }
        $buyer = $db::table('users')->where('username', $seed['username'])->first();
        if (!$buyer) {
            $id = $db::table('users')->insertGetId([
                'username'=>$seed['username'],'name'=>$seed['name'],'role'=>'buyer','unit_id'=>$unit->id,
                'password'=>password_hash($password, PASSWORD_BCRYPT),'active'=>true,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            $createdAccounts[] = $seed['username'];
            $buyer = $db::table('users')->find($id);
        } elseif ((int) $buyer->unit_id !== (int) $unit->id) {
            // 单位重建后重新挂接订货账号
            $db::table('users')->where('id', $buyer->id)->update(['unit_id' => $unit->id]);
            $buyer = $db::table('users')->find($buyer->id);
        }
        $units[] = ['unit'=>$unit,'buyer'=>$buyer];
    }

    // 结算主体：超市与餐馆合并结算，职工食堂独立结算
    $entityId = $db::table('billing_entities')->where('name', '鑫旺商贸连锁')->value('id');
    if (!$entityId) {
        $entityId = $db::table('billing_entities')->insertGetId(['name'=>'鑫旺商贸连锁']);
    }
    $db::table('units')->where('id', $units[0]['unit']->id)->update(['billing_entity_id'=>$entityId]);
    $db::table('units')->where('id', $units[1]['unit']->id)->update(['billing_entity_id'=>$entityId]);
    $db::table('units')->where('id', $units[2]['unit']->id)->update(['billing_entity_id'=>null]);

    // 收货点
    $siteSeeds = [
        [$units[0]['unit']->id, '超市仓库收货口', '王收货', '138-0000-2001', '城东新区文华路 88 号后门'],
        [$units[0]['unit']->id, '生鲜卖场暂存点', '赵收货', '138-0000-2002', '城东新区文华路 88 号 2 号门'],
        [$units[1]['unit']->id, '餐馆后厨收货口', '陈收货', '138-0000-2003', '城南农贸中心 B 库 1 号门'],
        [$units[2]['unit']->id, '职工食堂总仓', '刘收货', '138-0000-2004', '高新园区后勤服务中心 C 座'],
    ];
    foreach ($siteSeeds as [$unitId, $name, $contact, $phone, $address]) {
        if (!$db::table('delivery_sites')->where('unit_id', $unitId)->where('name', $name)->exists()) {
            $db::table('delivery_sites')->insert([
                'unit_id'=>$unitId,'name'=>$name,'contact'=>$contact,'phone'=>$phone,
                'address'=>$address,'active'=>true,
            ]);
        }
    }

    // 上游供应商（粮油货源）
    foreach ([
        ['东北稻米合作社', '大米', '孙经理', '139-1000-2001', '每日凌晨到货'],
        ['金穗面业', '面粉杂粮', '周经理', '139-1000-2002', '合同价月结'],
        ['本地油厂', '食用油', '吴经理', '139-1000-2003', '需批次凭证'],
        ['城郊蔬菜合作社', '蔬菜', '郑经理', '139-1000-2004', '每日现摘现送'],
    ] as [$name, $category, $contact, $phone, $note]) {
        if (!$db::table('upstream_suppliers')->where('name', $name)->exists()) {
            $db::table('upstream_suppliers')->insert([
                'name'=>$name,'category'=>$category,'contact'=>$contact,'phone'=>$phone,'note'=>$note,
                'active'=>true,'created_at'=>now(),'updated_at'=>now(),
            ]);
        }
    }

    // 清理旧的蔬菜类上游供应商
    $db::table('upstream_suppliers')->whereIn('name', ['南方果蔬直供基地', '本地冷链配送中心'])->delete();

    $products = $db::table('products')->where('active', true)->get();

    // 合同价
    $effectiveFrom = now()->subMonth()->startOfMonth()->toDateString();
    foreach ($units as $entry) {
        foreach ($products as $product) {
            $price = $product->price_cents ?? 320;
            $unitPrice = $product->id % 3 === 0 ? $price + 10 : $price;
            $exists = $db::table('contract_prices')
                ->where('unit_id', $entry['unit']->id)->where('product_id', $product->id)->where('effective_on', $effectiveFrom)->exists();
            if (!$exists) {
                $db::table('contract_prices')->insert([
                    'unit_id'=>$entry['unit']->id,'product_id'=>$product->id,
                    'effective_on'=>$effectiveFrom,'price_cents'=>$unitPrice,
                ]);
            }
        }
    }

    // 采购计划与收藏：粮油店常购（米、面、油、蔬菜各一）
    $firstBuyer = $units[0]['buyer'];
    $planItems = [];
    foreach (['大米', '面粉', '食用油', '蔬菜'] as $category) {
        $product = $products->firstWhere('category', $category);
        if ($product) {
            $planItems[$product->id] = $ranges[$product->id][1] ?? 5000;
        }
    }
    $db::table('purchase_plans')->where('unit_id', $units[0]['unit']->id)->delete();
    $db::table('purchase_plans')->insert([
        'unit_id'=>$units[0]['unit']->id,'name'=>'门店日常补货','weekday'=>null,
        'items'=>json_encode($planItems, JSON_UNESCAPED_UNICODE),'active'=>true,
        'created_at'=>now(),'updated_at'=>now(),
    ]);
    $db::table('product_favorites')->where('user_id', $firstBuyer->id)->delete();
    foreach (['大米', '食用油', '蔬菜'] as $category) {
        $product = $products->firstWhere('category', $category);
        if ($product) {
            $db::table('product_favorites')->insertOrIgnore(['user_id'=>$firstBuyer->id,'product_id'=>$product->id]);
        }
    }

    // 订单
    $days = max(7, (int) $this->option('days'));
    $today = now()->startOfDay();
    $orderCount = 0;
    $lineCount = 0;
    $batchCount = 0;
    $lotSerial = 1;
    foreach ($units as $entry) {
        $unit = $entry['unit'];
        $buyer = $entry['buyer'];
        $sites = $db::table('delivery_sites')->where('unit_id', $unit->id)->where('active', true)->get();
        $prices = $db::table('contract_prices')->where('unit_id', $unit->id)->get()->keyBy('product_id');
        for ($offset = -$days; $offset <= 3; $offset++) {
            $day = $today->copy()->addDays($offset);
            if ($day->dayOfWeekIso === 7 && mt_rand(1, 100) <= 70) {
                continue;
            }
            if (!in_array($offset, [-1, 0], true) && mt_rand(1, 100) > 72) {
                continue;
            }
            $count = $offset === 0 ? mt_rand(3, 5) : ($offset > 0 ? mt_rand(1, 2) : mt_rand(1, 4));
            for ($seq = 1; $seq <= $count; $seq++) {
                if ($offset < 0) {
                    $roll = mt_rand(1, 100);
                    $status = $roll <= 8 ? 'cancelled' : ($roll <= 12 ? 'submitted' : 'delivered');
                } elseif ($offset === 0) {
                    $status = [1 => 'submitted', 2 => 'dispatching', 3 => 'delivered'][$seq]
                        ?? (mt_rand(1, 100) <= 50 ? 'submitted' : 'delivered');
                } else {
                    $status = 'submitted';
                }
                $site = $sites->isNotEmpty() && mt_rand(1, 100) <= 70 ? $sites->random() : null;
                $cutoff = App\Services\Schedule::cutoff($day->toDateString());
                $createdAt = $cutoff->copy()->subHours(mt_rand(1, 40));
                $orderId = $db::table('orders')->insertGetId([
                    'unit_id'=>$unit->id,'user_id'=>$buyer->id,'submit_token'=>(string) Illuminate\Support\Str::uuid(),
                    'number'=>'CG'.$day->format('ymd').strtoupper(Illuminate\Support\Str::random(12)),
                    'delivery_date'=>$day->toDateString(),'cutoff_at'=>$cutoff->toDateTimeString(),
                    'status'=>$status === 'dispatching' ? 'submitted' : $status,
                    'unit_name'=>$unit->name,'contact'=>$site->contact ?? $unit->contact,'phone'=>$site->phone ?? $unit->phone,
                    'address'=>$site->address ?? $unit->address,'delivery_site_name'=>$site->name ?? null,
                    'billing_entity_id'=>$unit->billing_entity_id,
                    'note'=>mt_rand(1, 100) <= 12 ? '大米整袋送，油按桶装' : '',
                    'version'=>1,'created_at'=>$createdAt,'updated_at'=>$createdAt,
                ]);
                $orderCount++;
                if ($status === 'dispatching') {
                    $db::table('orders')->where('id', $orderId)->update([
                        'dispatched_at'=>$day->copy()->setTime(6, mt_rand(30, 59))->toDateTimeString(),
                    ]);
                }
                if ($status === 'delivered') {
                    $db::table('orders')->where('id', $orderId)->update([
                        'dispatched_at'=>$day->copy()->setTime(6, mt_rand(10, 50))->toDateTimeString(),
                        'delivered_at'=>$day->copy()->setTime(8, mt_rand(0, 59))->toDateTimeString(),
                    ]);
                }

                // 粮油店一单品类更多（米面油 + 蔬菜 + 调料）
                $picked = $products->random(mt_rand(6, min(12, $products->count())));
                foreach ($picked as $product) {
                    [$low, $high] = $ranges[$product->id] ?? [500, 8000];
                    $requested = mt_rand($low, $high);
                    $actual = null;
                    if ($status === 'delivered') {
                        $actual = mt_rand(1, 100) <= 88 ? $requested : max(100, $requested - mt_rand(1, 60));
                    } elseif ($status === 'dispatching') {
                        $actual = mt_rand(1, 100) <= 70 ? $requested : null;
                    }
                    $price = $prices->get($product->id)->price_cents ?? $product->price_cents;
                    if ($day->format('Y-m') !== now()->format('Y-m') && mt_rand(1, 100) <= 4) {
                        $price = null;
                    }
                    $lineId = $db::table('order_lines')->insertGetId([
                        'order_id'=>$orderId,'product_id'=>$product->id,'name'=>$product->name,'spec'=>$product->spec,
                        'measure'=>$product->measure,'requested'=>$requested,'actual'=>$actual,'price_cents'=>$price,
                        'trace_required'=>(bool) $product->trace_required,
                    ]);
                    $lineCount++;
                    if ($product->trace_required && in_array($status, ['delivered', 'dispatching'], true) && $actual !== null) {
                        $db::table('delivery_batches')->insert([
                            'order_line_id'=>$lineId,
                            'lot'=>'L'.$day->format('ymd').str_pad((string) $lotSerial++, 4, '0', STR_PAD_LEFT),
                            'expires_on'=>$day->copy()->addDays(mt_rand(3, 10))->toDateString(),
                            'quantity'=>$actual,
                        ]);
                        $batchCount++;
                    }
                }
            }
        }
    }

    // 收款记录（本月部分收款 + 历史账期）
    $adminId = $db::table('users')->where('role', 'admin')->value('id');
    $receiptCount = 0;
    for ($back = 0; $back <= 3; $back++) {
        $period = now()->subMonths($back)->format('Y-m');
        $ratio = $back === 0 ? [40, 70] : [70, 95];
        foreach ($units as $entry) {
            $sum = 0;
            $periodEnd = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->toDateString();
            foreach ($db::table('orders as o')->join('order_lines as l', 'l.order_id', '=', 'o.id')
                ->where('o.unit_id', $entry['unit']->id)->where('o.status', 'delivered')
                ->whereBetween('o.delivery_date', [$period.'-01', $periodEnd])
                ->get(['l.price_cents', 'l.actual']) as $line) {
                $sum += App\Services\Billing::line($line->price_cents, $line->actual) ?? 0;
            }
            if ($sum <= 0) {
                continue;
            }
            $db::table('receipts')->insert([
                'unit_id'=>$entry['unit']->id,'user_id'=>$adminId,'period'=>$period,
                'amount_cents'=>(int) ($sum * (mt_rand($ratio[0], $ratio[1]) / 100)),
                'token'=>(string) Illuminate\Support\Str::uuid(),'note'=>'演示线下收款',
                'created_at'=>$back === 0
                    ? now()->startOfMonth()->addDays(mt_rand(2, 9))->toDateTimeString()
                    : now()->subMonths($back)->startOfMonth()->addDays(12)->toDateTimeString(),
            ]);
            $receiptCount++;
        }
    }

    // 操作日志
    foreach ($db::table('orders')->where('status', 'delivered')->orderByDesc('id')->limit(6)->get() as $order) {
        $db::table('operation_logs')->insert([
            'user_id'=>$adminId,'action'=>'演示登记实送','target'=>$order->number,
            'changes'=>json_encode(['实送数量'=>'已按实收数量登记','送货日期'=>$order->delivery_date], JSON_UNESCAPED_UNICODE),
            'created_at'=>$order->delivered_at ?? now(),
        ]);
    }

    // 进销存演示账本（期初、采购入库、实送出库成本与日常损耗）
    $supplierByCategory = $db::table('upstream_suppliers')->pluck('id', 'category');
    $fallbackSupplier = $db::table('upstream_suppliers')->value('id');
    $deliveredLines = $db::table('orders as o')->join('order_lines as l', 'l.order_id', '=', 'o.id')
        ->where('o.status', 'delivered')->where('l.actual', '>', 0)
        ->orderBy('o.delivery_date')->orderBy('o.id')->orderBy('l.id')
        ->get(['l.id', 'l.product_id', 'l.actual', 'o.delivery_date', 'o.delivered_at'])
        ->groupBy('product_id');

    $movementCount = 0;
    foreach ($products as $index => $product) {
        $lines = $deliveredLines->get($product->id, collect());
        $totalOut = (int) $lines->sum('actual');
        $baseCost = max(50, (int) round(($product->price_cents ?? 400) * 0.72));
        $supplierId = $supplierByCategory->get($product->category)
            ?? (in_array($product->category, ['面粉', '杂粮', '干货'], true) ? $supplierByCategory->get('面粉杂粮') : null)
            ?? $fallbackSupplier;

        $openingQty = max(8000, (int) ceil($totalOut * 0.45));
        $openingVal = App\Services\Billing::line($baseCost, $openingQty);
        $bal = $openingQty;
        $balVal = $openingVal;
        $openAt = $today->copy()->subDays($days + 1)->setTime(8, 0);
        $db::table('stock_movements')->insert([
            'product_id' => $product->id, 'supplier_id' => null, 'order_line_id' => null, 'user_id' => $adminId,
            'token' => (string) Illuminate\Support\Str::uuid(), 'kind' => 'opening',
            'quantity' => $openingQty, 'value_cents' => $openingVal, 'unit_cost_cents' => $baseCost,
            'balance' => $bal, 'balance_cents' => $balVal, 'note' => '演示期初入库', 'created_at' => $openAt,
        ]);
        $movementCount++;

        $needPurchase = max(12000, $totalOut - $openingQty + mt_rand(5000, 15000));
        $batchOne = intdiv($needPurchase, 2);
        $batchTwo = $needPurchase - $batchOne;
        $batches = [
            [$today->copy()->subDays(max(2, intdiv($days, 2)))->setTime(5, 30), $batchOne, $baseCost],
            [$today->copy()->subDays(1)->setTime(5, 30), $batchTwo, max(40, (int) round($baseCost * (mt_rand(96, 104) / 100)))],
        ];
        $events = [];
        foreach ($batches as [$at, $qty, $costPrice]) {
            if ($qty > 0) {
                $events[] = ['type' => 'purchase', 'at' => $at, 'qty' => $qty, 'cost' => $costPrice];
            }
        }
        foreach ($lines as $line) {
            $at = $line->delivered_at ? App\Services\Schedule::cutoff($line->delivery_date)->copy()->addHours(11) : $today->copy()->setTime(8, 30);
            $events[] = ['type' => 'sale', 'at' => \Illuminate\Support\Carbon::parse($line->delivered_at ?? $at), 'line_id' => $line->id, 'qty' => (int) $line->actual];
        }
        usort($events, fn ($a, $b) => $a['at'] <=> $b['at']);

        foreach ($events as $ev) {
            if ($ev['type'] === 'purchase') {
                $val = App\Services\Billing::line($ev['cost'], $ev['qty']);
                $bal += $ev['qty'];
                $balVal += $val;
                $db::table('stock_movements')->insert([
                    'product_id' => $product->id, 'supplier_id' => $supplierId, 'order_line_id' => null, 'user_id' => $adminId,
                    'token' => (string) Illuminate\Support\Str::uuid(), 'kind' => 'purchase',
                    'quantity' => $ev['qty'], 'value_cents' => $val, 'unit_cost_cents' => $ev['cost'],
                    'balance' => $bal, 'balance_cents' => $balVal, 'note' => '演示采购入库', 'created_at' => $ev['at'],
                ]);
                $movementCount++;
                continue;
            }
            $qty = min($ev['qty'], $bal);
            if ($qty <= 0) continue;
            $outCost = intdiv($balVal, $bal) * $qty + intdiv(($balVal % $bal) * $qty + intdiv($bal, 2), $bal);
            $bal -= $qty;
            $balVal -= $outCost;
            $db::table('stock_movements')->insert([
                'product_id' => $product->id, 'supplier_id' => null, 'order_line_id' => $ev['line_id'], 'user_id' => $adminId,
                'token' => null, 'kind' => 'sale',
                'quantity' => -$qty, 'value_cents' => -$outCost, 'unit_cost_cents' => null,
                'balance' => $bal, 'balance_cents' => $balVal, 'note' => '演示实送出库', 'created_at' => $ev['at'],
            ]);
            $db::table('order_lines')->where('id', $ev['line_id'])->update(['cost_cents' => $outCost]);
            $movementCount++;
        }

        if ($index < 3 && $bal >= 300) {
            $lossQty = 200;
            $lossVal = intdiv($balVal, $bal) * $lossQty + intdiv(($balVal % $bal) * $lossQty + intdiv($bal, 2), $bal);
            $bal -= $lossQty;
            $balVal -= $lossVal;
            $db::table('stock_movements')->insert([
                'product_id' => $product->id, 'supplier_id' => null, 'order_line_id' => null, 'user_id' => $adminId,
                'token' => (string) Illuminate\Support\Str::uuid(), 'kind' => 'loss',
                'quantity' => -$lossQty, 'value_cents' => -$lossVal, 'unit_cost_cents' => null,
                'balance' => $bal, 'balance_cents' => $balVal, 'note' => '演示日常损耗', 'created_at' => $today->copy()->setTime(17, 0),
            ]);
            $movementCount++;
        }
    }

    // 演示供应商付款与日常经营费用（V1.2）
    $paymentCount = 0;
    $expenseCount = 0;
    if (\Illuminate\Support\Facades\Schema::hasTable('supplier_payments')) {
        $apMovements = $db::table('stock_movements')
            ->where('kind', 'purchase')
            ->whereNotNull('supplier_id')
            ->get(['supplier_id', 'value_cents', 'created_at']);
        $apByKey = [];
        foreach ($apMovements as $m) {
            $key = $m->supplier_id.'|'.substr((string) $m->created_at, 0, 7);
            $apByKey[$key] = ($apByKey[$key] ?? 0) + (int) $m->value_cents;
        }
        foreach ($apByKey as $key => $due) {
            if ($due <= 0) continue;
            [$sid, $pMonth] = explode('|', $key);
            $payRatio = $pMonth === now()->format('Y-m') ? mt_rand(35, 65) : mt_rand(70, 95);
            $payAmount = max(100, (int) round($due * ($payRatio / 100)));
            $paidOn = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $pMonth)->addDays(mt_rand(10, 24))->toDateString();
            if ($paidOn > now()->toDateString()) {
                $paidOn = now()->toDateString();
            }
            $db::table('supplier_payments')->insert([
                'supplier_id' => (int) $sid, 'user_id' => $adminId, 'period' => $pMonth,
                'paid_on' => $paidOn, 'amount_cents' => $payAmount, 'method' => '银行转账',
                'token' => (string) Illuminate\Support\Str::uuid(), 'note' => '演示供应商打款',
                'created_at' => now(),
            ]);
            $paymentCount++;
        }
    }
    if (\Illuminate\Support\Facades\Schema::hasTable('expenses')) {
        $expenseSeeds = [
            ['车辆油费与运输', '中石化加油站', 120000, 180000, '演示配送车油费'],
            ['冷库房租与水电', '园区物业', 280000, 350000, '演示冷库房租水电'],
            ['分拣配送人工', '班组工资', 420000, 560000, '演示分拣配送人工'],
            ['包装耗材', '包材批发部', 45000, 85000, '演示周转袋与胶带'],
        ];
        for ($back = 0; $back <= 1; $back++) {
            $mStart = now()->subMonths($back)->startOfMonth();
            foreach ($expenseSeeds as $idx => [$cat, $payee, $minC, $maxC, $note]) {
                $day = $mStart->copy()->addDays(min(25, 3 + $idx * 6));
                if ($day->gt(now())) $day = now();
                $db::table('expenses')->insert([
                    'user_id' => $adminId, 'category' => $cat, 'occurred_on' => $day->toDateString(),
                    'amount_cents' => mt_rand($minC, $maxC), 'payee' => $payee,
                    'token' => (string) Illuminate\Support\Str::uuid(), 'note' => $note,
                    'created_at' => now(),
                ]);
                $expenseCount++;
            }
        }
    }

    $this->info(sprintf(
        '演示数据已生成：订单 %d 笔，订单行 %d 行，批次 %d 个，收款 %d 笔，库存流水 %d 条，付款 %d 笔，费用 %d 笔。',
        $orderCount, $lineCount, $batchCount, $receiptCount, $movementCount, $paymentCount, $expenseCount
    ));
    $this->info('商品清单已按粮油店品类铺货：大米、面粉、食用油、调味品、蔬菜、蛋类共 ' . count($catalog) . ' 种。');
    if ($createdAccounts) $this->info(implode('、', $createdAccounts).' 的本次演示密码：'.$password);
    return 0;
    });
});


Artisan::command('procurement:install', function () {
    if (!config('app.key') || !is_writable(storage_path('framework')) ||
        !extension_loaded('zip') || !extension_loaded('fileinfo')) {
        $this->error('请检查 APP_KEY、storage/framework 写入权限及 ZIP、fileinfo 扩展。');
        return 1;
    }
    $schema = Illuminate\Support\Facades\Schema::class;
    if (($schema::hasTable('users') && User::exists()) ||
        (!$schema::hasTable('migrations') && $schema::getTableListing())) {
        $this->error('仅限首次安装，请使用独立的空数据库。');
        return 1;
    }
    if ($this->call('migrate', ['--force'=>true]) !== 0 || User::exists()) return 1;
    $code = bin2hex(random_bytes(16));
    $path = storage_path('framework/install.key');
    $tmp = $path.'.tmp.'.bin2hex(random_bytes(6));
    $payload = json_encode(['hash'=>hash('sha256',$code),'expires'=>time()+900]);
    if ($payload === false || file_put_contents($tmp, $payload, LOCK_EX) !== strlen($payload) || !chmod($tmp, 0600) || !rename($tmp, $path)) {
        @unlink($tmp);
        return 1;
    }
    $this->info("打开 /install 完成管理员设置。15 分钟内有效的安装码为 ".$code);
})->purpose('初始化数据库并临时开启网页安装向导');

Artisan::command('procurement:backup {--keep= : 保留最近多少天的备份（0 为不清理）}', function () {
    $keepOpt = $this->option('keep');
    if ($keepOpt !== null && !preg_match('/^\d+$/', (string) $keepOpt)) {
        $this->error('--keep 必须为非负整数。');
        return 1;
    }
    $this->info(\App\Services\Backup::create());
    $keep = $keepOpt !== null ? (int) $keepOpt : null;
    $removed = \App\Services\Backup::prune($keep);
    if ($removed > 0) {
        $this->info(sprintf('已清理 %d 份过期备份。', $removed));
    }
})->purpose('备份数据库和私有附件');

Artisan::command('procurement:restore {name}', function () {
    $this->info(\App\Services\Backup::restore($this->argument('name')));
})->purpose('校验备份并恢复至独立目录，不覆盖线上数据');

Illuminate\Support\Facades\Schedule::command('procurement:backup')
    ->dailyAt('02:00')->withoutOverlapping(180);

use App\Services\Updates\Release;
use App\Services\Updates\Updater;

Artisan::command('procurement:update-init', function () {
    Updater::init();
    $this->info('已记录当前代码基线。请将站点根目录指向 '.config('updates.root').'/current/public');
})->purpose('准备独立版本目录并确认可信代码基线');

Artisan::command('procurement:update-run', function () {
    Updater::run();
})->purpose('处理管理员确认的升级任务');

Illuminate\Support\Facades\Schedule::command('procurement:update-run')->everyMinute()->withoutOverlapping(30);

Artisan::command('procurement:verify-update {mode} {version}', function () {
    $mode = (string) $this->argument('mode');
    if (!in_array($mode, ['migrate', 'verify'], true)) return 1;
    $releasePath = base_path('bootstrap/release.json');
    if (!is_file($releasePath) || !is_readable($releasePath)) return 1;
    $rawMeta = @file_get_contents($releasePath);
    if (!is_string($rawMeta)) return 1;
    $meta = json_decode($rawMeta, true, flags: JSON_THROW_ON_ERROR);
    $expected = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($meta) || !is_array($expected)) return 1;
    if (($meta['database'] ?? null) !== Illuminate\Support\Facades\DB::connection()->getDatabaseName()
        || $this->argument('version') !== config('updates.version')) return 1;
    if ($mode === 'migrate' && $this->call('migrate',['--force'=>true])!==0) return 1;
    if (Updater::snapshot(array_keys($expected)) !== $expected || !view()->exists('updates') || !view()->exists('portal')) return 1;
    if ($mode === 'verify' && realpath(config('updates.root').'/current')!==base_path()) return 1;
    $response = app(Illuminate\Contracts\Http\Kernel::class)->handle(
        Illuminate\Http\Request::create(rtrim(config('app.url'),'/').'/login','GET')
    );
    if (!$response->isSuccessful() || !str_contains($response->getContent(),'name="password"')) return 1;
    $this->info('UPDATE_CHECK_OK');
})->purpose('在升级副本内核对数据库和版本');

Artisan::command('procurement:release-pack {directory}', function () {
    Release::pack($this->argument('directory'));
    $this->info('已生成 V'.config('updates.version').' 更新包 v'.config('updates.version').'.zip。');
})->purpose('从干净的发行副本生成更新包');

Artisan::command('procurement:report-install', function () {
    Release::reportInstall();
})->purpose('仅在主动开启统计后向指定更新中心报告实例标识和版本');

if (config('updates.telemetry') && config('updates.server')) {
    Illuminate\Support\Facades\Schedule::command('procurement:report-install')->dailyAt('03:30');
}
