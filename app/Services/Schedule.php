<?php
namespace App\Services;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class Schedule
{
    public static function cutoff(string $day): Carbon
    {
        $time = (string)config('procurement.cutoff');
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
            throw new \RuntimeException('ORDER_CUTOFF 应使用 24 小时制 HH:MM');
        }
        return Carbon::parse($day.' '.$time, 'Asia/Shanghai')->subDay();
    }
    public static function firstDay(): string
    {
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
        if (now()->gte(Carbon::parse($cutoff))) {
            throw ValidationException::withMessages(['order'=>'该送货日已截单，请选择新的送货日期或联系配送方。']);
        }
    }
}
