<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->string('pod_photo', 120)->nullable();
            $t->timestamp('pod_uploaded_at')->nullable();
        });

        Schema::table('units', function (Blueprint $t) {
            $t->unsignedBigInteger('credit_limit_cents')->default(0);
            $t->unsignedSmallInteger('credit_days')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('units', function (Blueprint $t) {
            $t->dropColumn(['credit_limit_cents', 'credit_days']);
        });

        Schema::table('orders', function (Blueprint $t) {
            $t->dropColumn(['pod_photo', 'pod_uploaded_at']);
        });
    }
};
