<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SupplementOrders
{
    /** Keep the follow-up dispatch in step with its locked source order, inside the delivery transaction. */
    public static function sync(object $source, Collection $lines, array $remaining, int $actor): void
    {
        $child = DB::table('orders')->where('source_order_id', $source->id)->lockForUpdate()->first();
        $existing = $child ? DB::table('order_lines')->where('order_id', $child->id)
            ->where('requested', '>', 0)->pluck('requested', 'product_id')->all() : [];
        if ($existing == $remaining) {
            return;
        }

        if ($child && ($child->dispatched_at || $child->status === 'delivered' || $child->statement_id
            || DB::table('delivery_batches')->whereIn('order_line_id', DB::table('order_lines')
                ->where('order_id', $child->id)->select('id'))->exists())) {
            throw ValidationException::withMessages(['shortages' => '补送单已开始处理，原单更正不能改变已安排的补送数量。']);
        }

        $reuseDate = $child && $child->status !== 'cancelled';
        $day = $reuseDate ? $child->delivery_date : Carbon::parse(max($source->delivery_date, today()->toDateString()))->addDay()->toDateString();
        $subject = $source->billing_entity_id ? 'entity-'.$source->billing_entity_id : 'unit-'.$source->unit_id;
        DB::table($source->billing_entity_id ? 'billing_entities' : 'units')->lockForUpdate()
            ->find($source->billing_entity_id ?: $source->unit_id);
        if (DB::table('statements')->where(['subject' => $subject, 'period' => substr($day, 0, 7)])->lockForUpdate()->first()) {
            throw ValidationException::withMessages(['shortages' => '补送日期所在账期已经确认，请先联系财务核对。']);
        }

        if (!$child) {
            $number = 'BS'.now()->format('ymd').strtoupper(Str::random(12));
            $childId = DB::table('orders')->insertGetId([
                'source_order_id' => $source->id, 'assigned_driver_id' => $source->assigned_driver_id,
                'fulfillment_method' => $source->fulfillment_method ?? 'delivery',
                'unit_id' => $source->unit_id, 'user_id' => $source->user_id, 'number' => $number,
                'submit_token' => (string) Str::uuid(), 'billing_entity_id' => $source->billing_entity_id,
                'delivery_date' => $day, 'cutoff_at' => Schedule::cutoff($day),
                'unit_name' => $source->unit_name, 'delivery_site_name' => $source->delivery_site_name,
                'contact' => $source->contact, 'phone' => $source->phone, 'address' => $source->address,
                'note' => $source->note, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } else {
            $childId = $child->id;
            $number = $child->number;
            DB::table('orders')->whereId($childId)->update([
                'status' => $remaining ? 'submitted' : 'cancelled', 'version' => $child->version + 1, 'updated_at' => now(),
                'delivery_date' => $day, 'cutoff_at' => Schedule::cutoff($day),
            ]);
            DB::table('order_lines')->where('order_id', $childId)->whereNotIn('product_id', array_keys($remaining))->update(['requested' => 0]);
        }

        foreach ($lines as $line) {
            if (isset($remaining[$line->product_id])) {
                DB::table('order_lines')->updateOrInsert(['order_id' => $childId, 'product_id' => $line->product_id], [
                    'requested' => $remaining[$line->product_id], 'price_cents' => $line->price_cents,
                    'sku' => $line->sku ?? null, 'tax_rate_bp' => (int) ($line->tax_rate_bp ?? 0),
                    'name' => $line->name, 'spec' => $line->spec, 'measure' => $line->measure,
                    'trace_required' => $line->trace_required, 'expiry_required' => (bool) ($line->expiry_required ?? false),
                ]);
            }
        }
        OperationLog::record($actor, $remaining ? '安排补送' : '撤销补送', $number, [
            '来源订单' => $source->number, '送货日期' => $day, '补送数量（百分之一计量单位）' => $remaining,
        ]);
    }
}
