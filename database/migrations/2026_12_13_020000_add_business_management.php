<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('supplier_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_id')->constrained('upstream_suppliers');
            $t->foreignId('user_id')->constrained('users');
            $t->char('period', 7);
            $t->date('paid_on');
            $t->unsignedBigInteger('amount_cents');
            $t->string('method', 24)->default('银行转账');
            $t->uuid('token')->unique();
            $t->string('note', 200)->default('');
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason', 200)->nullable();
            $t->timestamp('created_at');
            $t->index(['period', 'supplier_id']);
            $t->index(['supplier_id', 'voided_at']);
        });

        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users');
            $t->string('category', 32);
            $t->date('occurred_on');
            $t->unsignedBigInteger('amount_cents');
            $t->string('payee', 80)->default('');
            $t->uuid('token')->unique();
            $t->string('note', 200)->default('');
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason', 200)->nullable();
            $t->timestamp('created_at');
            $t->index(['occurred_on', 'voided_at']);
            $t->index('category');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('supplier_payments');
    }
};
