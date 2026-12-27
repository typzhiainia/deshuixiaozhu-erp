<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('statements', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_amount_cents')->nullable();
        });
        Schema::table('receipts', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_id')->nullable()->change();
            $table->foreignId('statement_id')->nullable()->constrained();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('receipts')->whereNotNull('statement_id')->orWhereNull('unit_id')->exists()
            || \Illuminate\Support\Facades\DB::table('statements')->whereNotNull('invoice_amount_cents')->exists()) {
            throw new RuntimeException('已有账单核销数据，请先备份并迁移记录再回退。');
        }
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('statement_id');
            $table->unsignedBigInteger('unit_id')->nullable(false)->change();
        });
        Schema::table('statements', fn (Blueprint $table) => $table->dropColumn('invoice_amount_cents'));
    }
};
