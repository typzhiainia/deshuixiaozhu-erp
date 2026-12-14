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
    public const LABELS = self::MANUAL + ['sale'=>'销售出库','reversal'=>'实送冲回'];
    public const INBOUND = ['purchase','opening','gain'];

    // Divide first to keep intermediate products within signed 64-bit integers.
    private static function share(int $value, int $total, int $part): int
    {
        return intdiv($value,$total)*$part + intdiv(($value%$total)*$part + intdiv($total,2),$total);
    }

    private static function latest(int $product): ?object
    {
        return DB::table('stock_movements')->where('product_id',$product)->latest('id')->lockForUpdate()->first();
    }

    public static function record(array $data, int $actor): void
    {
        DB::transaction(function () use ($data,$actor) {
            $product = DB::table('products')->lockForUpdate()->find($data['product_id']);
            abort_unless($product,404);
            if (DB::table('stock_movements')->where('token',$data['token'])->lockForUpdate()->first()) return;
            $last = self::latest($product->id);
            $kind = $data['kind'];
            if ($kind === 'purchase' && !$product->active) {
                throw ValidationException::withMessages(['product_id' => '已下架商品不能采购入库，请先在基础设置恢复可订。']);
            }
            $in = in_array($kind,self::INBOUND,true);
            $price = $in ? Quantity::parse($data['unit_cost']) : null;
            $qty = Quantity::parse($data['quantity']);
            if ($kind === 'opening' && $last) {
                throw ValidationException::withMessages(['kind'=>'已有库存记录，不能重复登记期初。']);
            }
            $supplier = in_array($kind,['purchase','return'],true) ? $data['supplier_id'] : null;
            if ($supplier && !DB::table('upstream_suppliers')->where('active',true)->lockForUpdate()->find($supplier)) {
                throw ValidationException::withMessages(['supplier_id'=>'请选择启用中的供应商。']);
            }
            self::post($product,$last,$kind,$in ? $qty : -$qty,Billing::line($price,$qty),$actor,[
                'supplier_id'=>$supplier,'token'=>$data['token'],'note'=>$data['note'] ?? '',
                'unit_cost_cents'=>$price,
            ]);
        },3);
    }

    // Called inside the delivery transaction while holding the parent order lock.
    // Returns false when the product has no stock ledger at all, so the caller can flag the missing cost.
    public static function deliver(object $line, int $actual, int $actor, bool $correcting): bool
    {
        if ($correcting && $line->cost_cents === null) return false;
        $product = DB::table('products')->lockForUpdate()->find($line->product_id);
        $last = self::latest($product->id);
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
                'order_line_id'=>$line->id,
            ]);
        }
        DB::table('order_lines')->whereId($line->id)->update(['cost_cents'=>$cost]);
        return true;
    }

    private static function post(object $product, ?object $last, string $kind, int $qty, ?int $value, int $actor, array $extra): int
    {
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
            'product_id'=>$product->id,'kind'=>$kind,'quantity'=>$qty,'value_cents'=>$value,
            'balance'=>$balance,'balance_cents'=>$amount+$value,'user_id'=>$actor,'created_at'=>now(),
        ]);
        OperationLog::record($actor,self::LABELS[$kind],'库存 #'.$id.' · '.$product->name,[
            '商品ID'=>$product->id,'数量（百分之一单位）'=>$qty,'价值变动（分）'=>$value,
            '订单行'=>$extra['order_line_id'] ?? null,'备注'=>$extra['note'] ?? '',
        ]);
        return $value;
    }
}
