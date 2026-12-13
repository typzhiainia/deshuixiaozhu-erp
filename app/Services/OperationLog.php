<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class OperationLog
{
    public static function record(int $actor, string $action, string $target, array $changes): void
    {
        DB::table('operation_logs')->insert([
            'user_id' => $actor,
            'action' => $action,
            'target' => $target,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
    }
}
