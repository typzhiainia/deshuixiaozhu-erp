<?php
namespace App\Services;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class Schedule
{
    public static function isCutoffEnabled(): bool
    {
        return (bool) SystemSettings::get('cutoff_enabled');
    }

    public static function cutoff(string $day): Carbon
    {
        $configured = (string) (SystemSettings::get('order_cutoff') ?: config('procurement.cutoff'));
        $time = $configured !== '' ? $configured : '21:00';
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
            throw new \RuntimeException('ORDER_CUTOFF 应使用 24 小时制 HH:MM');
        }
        if (!self::isCutoffEnabled()) {
            return Carbon::parse($day.' 23:59:59', 'Asia/Shanghai');
        }
        return Carbon::parse($day.' '.$time, 'Asia/Shanghai')->subDay();
    }

    public static function firstDay(): string
    {
        if (!self::isCutoffEnabled()) {
            return now()->toDateString();
        }
        $day = now()->addDay()->startOfDay();
        if (now()->gte(self::cutoff($day->toDateString()))) $day->addDay();
        return $day->toDateString();
    }

    public static function nextDeliveryDate(?int $weekday): string
    {
        $first = Carbon::parse(self::firstDay());
        $offset = $weekday === null ? 0 : ($weekday - $first->dayOfWeekIso + 7) % 7;

        return $first->addDays($offset)->toDateString();
    }

    public static function requireOpen(string $cutoff): void
    {
        if (!self::isCutoffEnabled()) {
            return;
        }
        if (now()->gte(Carbon::parse($cutoff))) {
            throw ValidationException::withMessages(['order'=>'该送货日已截单，请选择新的送货日期或联系供货方。']);
        }
    }
}
