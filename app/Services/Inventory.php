<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Inventory
{
    public const MANUAL = [
        'purchase'=>'采购入库', 'opening'=>'期初入库', 'loss'=>'损耗出库',
        'return'=>'采购退货', 'gain'=>'盘盈入库', 'short'=>'盘亏出库',
    ];
    public const LABELS = self::MANUAL + [
        'sale' => '销售出库',
        'reversal' => '实送冲回',
        'return_in' => '退货回库',
        'return_out' => '退货冲回',
        'return_loss' => '退货报损',
        'transfer_out' => '调拨出库',
        'transfer_in' => '调拨入库',
        'process_out' => '加工领料',
        'process_in' => '加工产出',
    ];
    public const INBOUND = ['purchase', 'opening', 'gain', 'return_in', 'transfer_in', 'process_in'];

    // Divide first to keep intermediate products within signed 64-bit integers.
    private static function share(int $value, int $total, int $part): int
    {
        return intdiv($value,$total)*$part + intdiv(($value%$total)*$part + intdiv($total,2),$total);
    }

    /**
     * Overflow-safe weighted average unit cost (cents per 1.00 unit).
     */
    public static function unitCostCents(int $balanceCents, int $balanceHundredths): int
    {
        if ($balanceHundredths <= 0) {
            return 0;
        }
        return self::share($balanceCents, $balanceHundredths, 100);
    }

    public static function defaultWarehouseId(): int
    {
        $id = DB::table('warehouses')->where('is_default', true)->value('id')
            ?? DB::table('warehouses')->orderBy('id')->value('id');
        return (int) ($id ?: 1);
    }

    public static function latest(int $product, ?int $warehouseId = null): ?object
    {
        $whId = $warehouseId ?? self::defaultWarehouseId();
        return DB::table('stock_movements')
            ->where('warehouse_id', $whId)
            ->where('product_id', $product)
            ->latest('id')
            ->lockForUpdate()
            ->first();
    }

    public static function move(object $product, int $warehouseId, string $kind, int $qty, ?int $value, int $actor, array $extra = []): int
    {
        $last = self::latest($product->id, $warehouseId);
        return self::post($product, $last, $kind, $qty, $value, $actor, $extra + ['warehouse_id' => $warehouseId]);
    }

    public static function record(array $data, int $actor): void
    {
        DB::transaction(function () use ($data,$actor) {
            $product = DB::table('products')->lockForUpdate()->find($data['product_id']);
            abort_unless($product,404);
            if (DB::table('stock_movements')->where('token',$data['token'])->lockForUpdate()->first()) return;
            $warehouseId = !empty($data['warehouse_id']) ? (int) $data['warehouse_id'] : self::defaultWarehouseId();
            $warehouse = DB::table('warehouses')->where('active', true)->lockForUpdate()->find($warehouseId);
            if (!$warehouse) {
                throw ValidationException::withMessages(['warehouse_id' => '请选择启用中的仓库。']);
            }
            $last = self::latest($product->id, $warehouseId);
            $kind = $data['kind'];
            if ($kind === 'return_loss') {
                throw ValidationException::withMessages(['kind' => '退货报损不再扣减可售库存（发货时已出库计入成本），请直接登记售后退货单。']);
            }
            if ($kind === 'purchase' && !$product->active) {
                throw ValidationException::withMessages(['product_id' => '已下架商品不能采购入库，请先在基础设置恢复可订。']);
            }
            $in = in_array($kind,self::INBOUND,true);
            $price = $in ? Money::parse($data['unit_cost'], 'unit_cost', '入库单价') : null;
            $qty = Quantity::parse($data['quantity']);
            if ($kind === 'opening' && $last) {
                throw ValidationException::withMessages(['kind'=>'该仓库已有此商品库存记录，不能重复登记期初。']);
            }
            $supplier = in_array($kind,['purchase','return'],true) ? $data['supplier_id'] : null;
            if ($supplier && !DB::table('upstream_suppliers')->where('active',true)->lockForUpdate()->find($supplier)) {
                throw ValidationException::withMessages(['supplier_id'=>'请选择启用中的供应商。']);
            }
            self::post($product,$last,$kind,$in ? $qty : -$qty,Billing::line($price,$qty),$actor,[
                'warehouse_id'=>$warehouseId,'supplier_id'=>$supplier,'token'=>$data['token'],'note'=>$data['note'] ?? '',
                'unit_cost_cents'=>$price,
            ]);
        },3);
    }

    /**
     * Reconcile physical stock counts against current ledger balances in a single atomic transaction.
     *
     * @param  array<int,int>  $countedByProduct  Map of product_id => counted quantity in hundredths
     * @return array{adjusted:int,gain:int,short:int}
     */
    public static function stocktake(array $countedByProduct, string $token, string $note, int $actor, ?int $warehouseId = null): array
    {
        return DB::transaction(function () use ($countedByProduct, $token, $note, $actor, $warehouseId) {
            $whId = $warehouseId ?? self::defaultWarehouseId();
            $warehouse = DB::table('warehouses')->where('active', true)->lockForUpdate()->find($whId);
            if (!$warehouse) {
                throw ValidationException::withMessages(['warehouse_id' => '请选择启用中的仓库。']);
            }
            ksort($countedByProduct);
            $productIds = array_keys($countedByProduct);
            if (!$productIds) {
                throw ValidationException::withMessages(['counts' => '请至少填写一种已建账商品的实盘数量。']);
            }
            $products = DB::table('products')->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($products->count() !== count($productIds)) {
                throw ValidationException::withMessages(['counts' => '部分盘点商品不存在，请刷新后重试。']);
            }
            // Idempotency check using deterministic per-batch audit target or first movement token
            if (DB::table('operation_logs')->where('action', '批量库存盘点')->where('target', '盘点单 '.$token)->lockForUpdate()->exists()) {
                return ['adjusted' => 0, 'gain' => 0, 'short' => 0];
            }

            $adjusted = $gain = $short = 0;
            $details = [];
            $cleanNote = trim($note) !== '' ? trim($note) : '库存盘点平账';

            foreach ($countedByProduct as $pid => $counted) {
                $product = $products->get($pid);
                $last = self::latest($pid, $whId);
                if (!$last) {
                    throw ValidationException::withMessages([
                        'counts' => $product->name.'在该仓库尚未建账，请先使用「期初入库」建立库存账。',
                    ]);
                }
                $book = (int) $last->balance;
                $diff = $counted - $book;
                if ($diff === 0) {
                    continue;
                }
                if ($diff > 0) {
                    $unitCost = $book > 0
                        ? self::unitCostCents((int) $last->balance_cents, $book)
                        : ((int) ($last->unit_cost_cents
                            ?? DB::table('stock_movements')
                                ->where('warehouse_id', $whId)
                                ->where('product_id', $pid)
                                ->whereNotNull('unit_cost_cents')
                                ->latest('id')
                                ->value('unit_cost_cents')
                            ?? $product->price_cents
                            ?? 0));
                    $val = Billing::line($unitCost, $diff);
                    $itemToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($token.':'.$pid), 4));
                    self::post($product, $last, 'gain', $diff, $val, $actor, [
                        'warehouse_id' => $whId,
                        'note' => $cleanNote,
                        'unit_cost_cents' => $unitCost,
                        'token' => $itemToken,
                    ]);
                    $gain++;
                } else {
                    $itemToken = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(md5($token.':'.$pid), 4));
                    self::post($product, $last, 'short', $diff, null, $actor, [
                        'warehouse_id' => $whId,
                        'note' => $cleanNote,
                        'token' => $itemToken,
                    ]);
                    $short++;
                }
                $adjusted++;
                $details[] = [
                    '商品ID' => $pid,
                    '商品' => $product->name,
                    '账面' => $book,
                    '实盘' => $counted,
                    '差异' => $diff,
                ];
            }

            if ($adjusted > 0) {
                OperationLog::record($actor, '批量库存盘点', '盘点单 '.$token, [
                    '仓库' => $warehouse->name,
                    '调整品种数' => $adjusted,
                    '盘盈品种' => $gain,
                    '盘亏品种' => $short,
                    '备注' => $cleanNote,
                    '明细（百分之一单位）' => $details,
                ]);
            }

            return ['adjusted' => $adjusted, 'gain' => $gain, 'short' => $short];
        }, 3);
    }

    // Called inside the delivery transaction while holding the parent order lock.
    // Returns false when the product has no stock ledger at all, so the caller can flag the missing cost.
    public static function deliver(object $line, int $actual, int $actor, bool $correcting): bool
    {
        if ($correcting && $line->cost_cents === null) return false;
        $orderWhId = DB::table('orders')->where('id', $line->order_id)->value('warehouse_id');
        $whId = $orderWhId ? (int) $orderWhId : self::defaultWarehouseId();
        $product = DB::table('products')->lockForUpdate()->find($line->product_id);
        $last = self::latest($product->id, $whId);
        if (!$last) {
            // 商品尚无库存流水：无法核算出库成本，默认允许交付但需按"未建账"留痕，
            // 该类行会被经营报表计入 missing_lines；开启严格模式后直接拦截。
            if (SystemSettings::get('require_stock_for_delivery')) {
                throw ValidationException::withMessages([
                    'items' => $product->name.'尚无库存记录，请先登记入库后再登记实送数量。',
                ]);
            }
            return false;
        }
        if ($line->measure !== $product->measure || $line->spec !== $product->spec) {
            throw ValidationException::withMessages(['items'=>$line->name.'规格或单位与库存不符，请先核对。']);
        }
        $before = (int)$line->actual;
        $delta = $before - $actual;
        $cost = (int)$line->cost_cents;
        if ($delta !== 0) {
            $refund = $delta > 0 ? self::share($cost,$before,$delta) : null;
            $cost -= self::post($product,$last,$delta > 0 ? 'reversal' : 'sale',$delta,$refund,$actor,[
                'warehouse_id'=>$whId,
                'order_line_id'=>$line->id,
            ]);
        }
        DB::table('order_lines')->whereId($line->id)->update(['cost_cents'=>$cost]);
        return true;
    }

    private static function post(object $product, ?object $last, string $kind, int $qty, ?int $value, int $actor, array $extra): int
    {
        $whId = (int) ($extra['warehouse_id'] ?? self::defaultWarehouseId());
        $stock = (int)($last->balance ?? 0);
        $amount = (int)($last->balance_cents ?? 0);
        $balance = $stock + $qty;
        if ($balance < 0) {
            throw ValidationException::withMessages(['quantity'=>$product->name.'库存不足，剩余 '.Quantity::show($stock).$product->measure.'，请由管理员先登记入库。']);
        }
        if ($balance > 999999999 || !$qty) {
            throw ValidationException::withMessages(['quantity'=>'变动数量不能为零，结存不能超过 9999999.99。']);
        }
        $value ??= -self::share($amount,$stock,-$qty);
        $id = DB::table('stock_movements')->insertGetId($extra + [
            'warehouse_id'=>$whId,'product_id'=>$product->id,'kind'=>$kind,'quantity'=>$qty,'value_cents'=>$value,
            'balance'=>$balance,'balance_cents'=>$amount+$value,'user_id'=>$actor,'created_at'=>now(),
        ]);
        OperationLog::record($actor,self::LABELS[$kind],'库存 #'.$id.' · '.$product->name,[
            '仓库ID'=>$whId,'商品ID'=>$product->id,'数量（百分之一单位）'=>$qty,'价值变动（分）'=>$value,
            '订单行'=>$extra['order_line_id'] ?? null,'备注'=>$extra['note'] ?? '',
        ]);
        return $value;
    }
}
