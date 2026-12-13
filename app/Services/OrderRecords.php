<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderRecords
{
    public static function visibleTo(User $user): Builder
    {
        $orders = DB::table('orders');
        return match ($user->role) {
            'admin', 'finance' => $orders,
            'driver' => $orders->where('assigned_driver_id', $user->id),
            'buyer' => $orders->where('unit_id', $user->unit_id),
            default => $orders->whereRaw('1 = 0'),
        };
    }

    public static function findFor(User $user, int $id, bool $lock = false): object
    {
        $orders = self::visibleTo($user);
        if ($lock) {
            $orders->lockForUpdate();
        }

        $order = $orders->find($id);
        abort_unless($order, 404);

        return $order;
    }

    public static function filterProgress(Builder $orders, ?string $status): Builder
    {
        return match ($status) {
            'submitted' => $orders->where('status', 'submitted')->whereNull('dispatched_at'),
            'dispatching' => $orders->where('status', 'submitted')->whereNotNull('dispatched_at'),
            'delivered', 'cancelled' => $orders->where('status', $status),
            default => $orders,
        };
    }

    public static function progress(object $order): string
    {
        return $order->status === 'submitted' && $order->dispatched_at ? 'dispatching' : $order->status;
    }

    public static function requireSubmittedVersion(object $order, mixed $version): void
    {
        if ($order->status !== 'submitted' || (int) $order->version !== (int) $version) {
            throw ValidationException::withMessages([
                'order' => '订单状态或内容已变更，请刷新页面后查看。',
            ]);
        }
    }
}
