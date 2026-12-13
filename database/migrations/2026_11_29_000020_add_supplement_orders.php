<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('source_order_id')->nullable()->constrained('orders');
            $table->unique('source_order_id');
        });
        Schema::table('order_lines', fn (Blueprint $table) => $table->string('shortage_action', 12)->nullable());
    }

    public function down(): void
    {
        Schema::table('order_lines', fn (Blueprint $table) => $table->dropColumn('shortage_action'));
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['source_order_id']);
            $table->dropConstrainedForeignId('source_order_id');
        });
    }
};
