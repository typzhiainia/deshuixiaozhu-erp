<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('assigned_driver_id')->nullable()->constrained('users');
            $table->index(['assigned_driver_id', 'delivery_date']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['assigned_driver_id', 'delivery_date']);
            $table->dropConstrainedForeignId('assigned_driver_id');
        });
    }
};
