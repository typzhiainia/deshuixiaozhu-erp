<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('supplier_id')->nullable()->constrained('upstream_suppliers');
            $t->foreignId('order_line_id')->nullable()->constrained();
            $t->foreignId('user_id')->constrained();
            $t->uuid('token')->nullable()->unique();
            $t->string('kind', 20);
            $t->bigInteger('quantity');
            $t->bigInteger('value_cents');
            $t->bigInteger('unit_cost_cents')->nullable();
            $t->bigInteger('balance');
            $t->bigInteger('balance_cents');
            $t->string('note', 200)->default('');
            $t->timestamp('created_at');
            $t->index(['product_id','id']);
            $t->index('created_at');
        });
        Schema::table('order_lines', function (Blueprint $t) {
            $t->bigInteger('cost_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', fn(Blueprint $t) => $t->dropColumn('cost_cents'));
        Schema::dropIfExists('stock_movements');
    }
};
