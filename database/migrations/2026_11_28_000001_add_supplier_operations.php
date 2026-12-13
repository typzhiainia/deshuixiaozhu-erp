<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_entities', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
        });
        Schema::table('units', fn (Blueprint $t) => $t->foreignId('billing_entity_id')->nullable()->constrained());
        Schema::create('delivery_sites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('unit_id')->constrained();
            $t->string('name', 100);
            $t->string('contact', 60);
            $t->string('phone', 40);
            $t->string('address', 220);
            $t->boolean('active')->default(true);
            $t->unique(['unit_id', 'name']);
        });
        Schema::create('contract_prices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('unit_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->date('effective_on');
            $t->unsignedInteger('price_cents');
            $t->unique(['unit_id', 'product_id', 'effective_on']);
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->foreignId('billing_entity_id')->nullable()->constrained();
            $t->string('delivery_site_name', 100)->nullable();
        });
        Schema::table('products', fn (Blueprint $t) => $t->boolean('trace_required')->default(false));
        Schema::table('order_lines', fn (Blueprint $t) => $t->boolean('trace_required')->default(false));
        Schema::create('delivery_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_line_id')->constrained()->cascadeOnDelete();
            $t->string('lot', 80)->index();
            $t->date('expires_on')->nullable();
            $t->unsignedInteger('quantity');
            $t->string('document_path')->nullable();
        });
        Schema::create('statements', function (Blueprint $t) {
            $t->id();
            $t->string('subject', 40);
            $t->char('period', 7);
            $t->string('name', 120);
            $t->json('snapshot');
            $t->unsignedBigInteger('amount_cents');
            $t->string('invoice_number', 80)->nullable();
            $t->string('invoice_path')->nullable();
            $t->timestamps();
            $t->unique(['subject', 'period']);
        });
        Schema::table('orders', fn (Blueprint $t) => $t->foreignId('statement_id')->nullable()->constrained());
        Schema::table('receipts', fn (Blueprint $t) => $t->timestamp('voided_at')->nullable());
        Schema::create('operation_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->string('action', 80);
            $t->string('target', 100);
            $t->json('changes');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_logs');
        Schema::table('receipts', fn (Blueprint $t) => $t->dropColumn('voided_at'));
        Schema::table('orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('statement_id');
            $t->dropConstrainedForeignId('billing_entity_id');
            $t->dropColumn('delivery_site_name');
        });
        Schema::dropIfExists('statements');
        Schema::dropIfExists('delivery_batches');
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn('trace_required'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('trace_required'));
        Schema::dropIfExists('contract_prices');
        Schema::dropIfExists('delivery_sites');
        Schema::table('units', fn (Blueprint $t) => $t->dropConstrainedForeignId('billing_entity_id'));
        Schema::dropIfExists('billing_entities');
    }
};
