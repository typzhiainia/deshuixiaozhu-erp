<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CreditCheck
{
    public static function forUnit(int $unitId, int $extraCents = 0): ?array
    {
        $unit = DB::table('units')->find($unitId);
        if (!$unit) {
            return null;
        }
        $limitCents = (int) ($unit->credit_limit_cents ?? 0);
        $creditDays = (int) ($unit->credit_days ?? 0);
        if ($limitCents <= 0 && $creditDays <= 0) {
            return null;
        }

        $today = today();
        $aging = PayablesLedger::aging($today->toDateString());
        $subjectKey = $unit->billing_entity_id ? 'entity-'.$unit->billing_entity_id : 'unit-'.$unit->id;
        $row = collect($aging['receivables']['rows'])->firstWhere('key', $subjectKey);

        $openCents = (int) ($row['open'] ?? 0);
        $oldestPeriod = $row['oldest_period'] ?? null;
        $overdueDays = 0;
        if ($oldestPeriod && $openCents > 0) {
            $periodEnd = Carbon::createFromFormat('!Y-m', $oldestPeriod)->endOfMonth()->startOfDay();
            $overdueDays = max(0, (int) $periodEnd->diffInDays($today, false));
        }

        $overLimit = $limitCents > 0 && ($openCents + $extraCents) > $limitCents;
        $overDays = $creditDays > 0 && $openCents > 0 && $overdueDays > $creditDays;

        return [
            'unit_name' => $unit->name,
            'limit_cents' => $limitCents,
            'credit_days' => $creditDays,
            'open_cents' => $openCents,
            'oldest_period' => $oldestPeriod,
            'overdue_days' => $overdueDays,
            'over_limit' => $overLimit,
            'over_days' => $overDays,
            'warning' => $overLimit || $overDays,
        ];
    }
}
