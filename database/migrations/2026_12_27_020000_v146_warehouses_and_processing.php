<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60)->unique();
            $t->string('code', 30)->nullable()->unique();
            $t->string('address', 200)->default('');
            $t->boolean('is_default')->default(false);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        $defaultWarehouseId = DB::table('warehouses')->insertGetId([
            'name' => '主仓',
            'code' => 'MAIN',
            'address' => '',
            'is_default' => true,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::table('stock_movements', function (Blueprint $t) use ($defaultWarehouseId) {
            $t->unsignedBigInteger('warehouse_id')->default($defaultWarehouseId);
            $t->foreign('warehouse_id')->references('id')->on('warehouses');
            $t->index(['warehouse_id', 'product_id', 'id'], 'idx_stock_movements_wh_prod_id');
        });

        Schema::table('orders', function (Blueprint $t) {
            $t->unsignedBigInteger('warehouse_id')->nullable();
            $t->foreign('warehouse_id')->references('id')->on('warehouses');
        });

        Schema::create('stock_transfers', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->foreignId('from_warehouse_id')->constrained('warehouses');
            $t->foreignId('to_warehouse_id')->constrained('warehouses');
            $t->date('occurred_on');
            $t->string('note', 200)->default('');
            $t->uuid('token')->nullable()->unique();
            $t->foreignId('user_id')->constrained('users');
            $t->dateTime('voided_at')->nullable();
            $t->string('void_reason', 200)->nullable();
            $t->timestamps();
            $t->index('occurred_on', 'idx_stock_transfers_occurred');
        });

        Schema::create('stock_transfer_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('transfer_id')->constrained('stock_transfers');
            $t->foreignId('product_id')->constrained('products');
            $t->bigInteger('quantity');
            $t->bigInteger('cost_cents');
            $t->timestamp('created_at')->useCurrent();
            $t->index('transfer_id', 'idx_stock_transfer_lines_transfer');
        });

        Schema::create('process_recipes', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->string('note', 200)->default('');
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('process_recipe_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('recipe_id')->constrained('process_recipes');
            $t->string('direction', 10);
            $t->foreignId('product_id')->constrained('products');
            $t->bigInteger('quantity');
            $t->unsignedInteger('cost_weight')->default(100);
            $t->index('recipe_id', 'idx_process_recipe_lines_recipe');
        });

        Schema::create('process_orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->foreignId('recipe_id')->nullable()->constrained('process_recipes');
            $t->foreignId('input_warehouse_id')->constrained('warehouses');
            $t->foreignId('output_warehouse_id')->constrained('warehouses');
            $t->date('occurred_on');
            $t->bigInteger('extra_cost_cents')->default(0);
            $t->bigInteger('input_cost_cents')->default(0);
            $t->bigInteger('total_cost_cents')->default(0);
            $t->bigInteger('input_qty')->default(0);
            $t->bigInteger('output_qty')->default(0);
            $t->unsignedInteger('yield_rate_bp')->default(0);
            $t->string('note', 200)->default('');
            $t->uuid('token')->nullable()->unique();
            $t->foreignId('user_id')->constrained('users');
            $t->dateTime('voided_at')->nullable();
            $t->string('void_reason', 200)->nullable();
            $t->timestamps();
            $t->index('occurred_on', 'idx_process_orders_occurred');
        });

        Schema::create('process_order_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('process_order_id')->constrained('process_orders');
            $t->string('direction', 10);
            $t->foreignId('product_id')->constrained('products');
            $t->bigInteger('quantity');
            $t->bigInteger('cost_cents');
            $t->bigInteger('unit_cost_cents')->default(0);
            $t->unsignedInteger('cost_weight')->default(100);
            $t->timestamp('created_at')->useCurrent();
            $t->index('process_order_id', 'idx_process_order_lines_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('process_order_lines');
        Schema::dropIfExists('process_orders');
        Schema::dropIfExists('process_recipe_lines');
        Schema::dropIfExists('process_recipes');
        Schema::dropIfExists('stock_transfer_lines');
        Schema::dropIfExists('stock_transfers');

        Schema::table('orders', function (Blueprint $t) {
            $t->dropForeign(['warehouse_id']);
            $t->dropColumn('warehouse_id');
        });

        Schema::table('stock_movements', function (Blueprint $t) {
            $t->dropIndex('idx_stock_movements_wh_prod_id');
            $t->dropForeign(['warehouse_id']);
            $t->dropColumn('warehouse_id');
        });

        Schema::dropIfExists('warehouses');
    }
};
