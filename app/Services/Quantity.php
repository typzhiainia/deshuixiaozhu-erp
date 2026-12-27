<?php
namespace App\Services;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class Quantity
{
    public static function parse(mixed $value): int
    {
        if (is_bool($value) || !is_scalar($value) || !preg_match('/^(\d{1,6})(?:\.(\d{1,2}))?$/D', trim((string)$value), $m)) {
            throw ValidationException::withMessages(['items'=>'数量须为 0 至 999999.99 的数字，最多两位小数。']);
        }
        return (int)$m[1]*100 + (int)str_pad($m[2] ?? '',2,'0');
    }
    public static function fromRequest(Request $request): array
    {
        $data = $request->validate(['items' => 'required|array|max:500']);
        $items = [];
        foreach ($data['items'] as $id => $value) {
            if (!ctype_digit((string) $id) || $value === null || $value === '') {
                continue;
            }
            $items[(int) $id] = self::parse($value);
        }

        return $items;
    }

    public static function show(int|string $hundredths): string
    {
        $n = (int) $hundredths;
        $abs = abs($n);
        $formatted = rtrim(rtrim(sprintf('%d.%02d', intdiv($abs, 100), $abs % 100), '0'), '.');
        return $n < 0 ? '−'.$formatted : $formatted;
    }
}
