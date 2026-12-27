<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class Money
{
    /**
     * Parse a non-negative decimal amount into integer cents with explicit field/label error reporting.
     */
    public static function parse(mixed $value, string $field = 'amount', string $label = '金额', int $maxIntDigits = 6): int
    {
        if ($maxIntDigits < 1 || $maxIntDigits > 15) {
            throw new \InvalidArgumentException('maxIntDigits 须在 1 至 15 之间。');
        }
        $maxDisplay = str_repeat('9', $maxIntDigits).'.99';
        if (is_bool($value) || !is_scalar($value) || !preg_match('/^(\d{1,'.$maxIntDigits.'})(?:\.(\d{1,2}))?$/D', trim((string) $value), $m)) {
            throw ValidationException::withMessages([
                $field => "{$label}须为 0 至 {$maxDisplay} 的数字，最多两位小数。",
            ]);
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    /**
     * Escape LIKE wildcards (%, _, \) so user keywords match literally.
     */
    public static function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    /**
     * Apply a portable substring LIKE condition with explicit ESCAPE '!' (SQLite + MySQL 8 safe).
     */
    public static function whereContains($query, string $column, string $value, string $boolean = 'and'): void
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
        $wrapped = $query->getGrammar()->wrap($column);
        $query->whereRaw("{$wrapped} LIKE ? ESCAPE '!'", ['%'.$escaped.'%'], $boolean);
    }
}
