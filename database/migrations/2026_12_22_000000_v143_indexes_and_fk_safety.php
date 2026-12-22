<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('operation_logs', function (Blueprint $t) {
            $t->index(['action', 'target'], 'operation_logs_action_target_index');
            $t->index('created_at', 'operation_logs_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('operation_logs', function (Blueprint $t) {
            $t->dropIndex('operation_logs_action_target_index');
            $t->dropIndex('operation_logs_created_at_index');
        });
    }
};
