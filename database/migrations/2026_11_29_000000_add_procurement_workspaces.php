<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('product_favorites', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'product_id']);
        });

        Schema::create('purchase_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained();
            $table->string('name', 80);
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->json('items');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['unit_id', 'active']);
        });

        Schema::create('upstream_suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('category', 100);
            $table->string('contact', 60)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('note', 500)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dateTime('dispatched_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['dispatched_at', 'delivered_at']));
        Schema::dropIfExists('upstream_suppliers');
        Schema::dropIfExists('purchase_plans');
        Schema::dropIfExists('product_favorites');
    }
};
