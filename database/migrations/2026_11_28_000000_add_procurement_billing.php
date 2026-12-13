<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->unsignedInteger('price_cents')->nullable());
        Schema::table('order_lines', fn (Blueprint $table) => $table->unsignedInteger('price_cents')->nullable());
        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->char('period', 7);
            $table->unsignedBigInteger('amount_cents');
            $table->uuid('token')->unique();
            $table->string('note', 200)->default('');
            $table->timestamp('created_at');
            $table->index(['period', 'unit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipts');
        Schema::table('order_lines', fn (Blueprint $table) => $table->dropColumn('price_cents'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('price_cents'));
    }
};
