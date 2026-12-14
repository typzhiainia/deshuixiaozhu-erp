<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->text('value');
        });

        Schema::table('products', function (Blueprint $t) {
            $t->string('sku', 40)->nullable()->unique();
            $t->string('barcode', 40)->nullable()->index();
            $t->unsignedSmallInteger('tax_rate_bp')->default(0);
            $t->boolean('expiry_required')->default(false);
        });

        Schema::table('units', function (Blueprint $t) {
            $t->unsignedSmallInteger('discount_bp')->default(10000);
        });

        Schema::table('orders', function (Blueprint $t) {
            $t->string('fulfillment_method', 16)->default('delivery');
            $t->string('carrier', 60)->nullable();
            $t->string('tracking_number', 80)->nullable();
        });

        Schema::table('order_lines', function (Blueprint $t) {
            $t->string('sku', 40)->nullable();
            $t->unsignedSmallInteger('tax_rate_bp')->default(0);
            $t->boolean('expiry_required')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn(['sku', 'tax_rate_bp', 'expiry_required']));
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['fulfillment_method', 'carrier', 'tracking_number']));
        Schema::table('units', fn (Blueprint $t) => $t->dropColumn('discount_bp'));
        Schema::table('products', function (Blueprint $t) {
            $t->dropUnique(['sku']);
            $t->dropIndex(['barcode']);
            $t->dropColumn(['sku', 'barcode', 'tax_rate_bp', 'expiry_required']);
        });
        Schema::dropIfExists('settings');
    }
};
