<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $t) {
            $t->unsignedBigInteger('write_off_cents')->default(0);
        });

        Schema::create('container_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('unit_id')->constrained('units')->cascadeOnDelete();
            $t->string('container_name', 60)->default('周转筐');
            $t->string('kind', 16); // lend | return
            $t->unsignedInteger('quantity');
            $t->date('occurred_on');
            $t->string('note', 200)->default('');
            $t->string('token', 36)->unique();
            $t->foreignId('user_id')->constrained('users');
            $t->timestamp('created_at')->nullable();
            $t->index(['unit_id', 'container_name']);
            $t->index('occurred_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('container_movements');
        Schema::table('receipts', function (Blueprint $t) {
            $t->dropColumn('write_off_cents');
        });
    }
};
