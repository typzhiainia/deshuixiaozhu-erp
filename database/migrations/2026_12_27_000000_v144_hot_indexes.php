<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('return_orders', function (Blueprint $t) {
            $t->index(['order_id', 'voided_at'], 'idx_return_orders_order_voided');
        });
        Schema::table('payment_proofs', function (Blueprint $t) {
            $t->index(['receipt_id', 'status'], 'idx_payment_proofs_receipt_status');
        });
        Schema::table('receipts', function (Blueprint $t) {
            $t->index(['statement_id', 'voided_at'], 'idx_receipts_statement_voided');
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->index(['statement_id'], 'idx_orders_statement_id');
            $t->index(['billing_entity_id'], 'idx_orders_billing_entity_id');
        });
        Schema::table('statements', function (Blueprint $t) {
            $t->index(['period'], 'idx_statements_period');
        });
        Schema::table('operation_logs', function (Blueprint $t) {
            $t->index(['user_id', 'created_at'], 'idx_operation_logs_user_created');
        });
        Schema::table('stock_movements', function (Blueprint $t) {
            $t->index(['order_line_id'], 'idx_stock_movements_order_line_id');
            $t->index(['supplier_id'], 'idx_stock_movements_supplier_id');
        });
        Schema::table('delivery_batches', function (Blueprint $t) {
            $t->index(['order_line_id', 'expires_on'], 'idx_delivery_batches_line_expires');
        });
        Schema::table('products', function (Blueprint $t) {
            $t->index(['active', 'category'], 'idx_products_active_category');
        });
        Schema::table('users', function (Blueprint $t) {
            $t->index(['role', 'active'], 'idx_users_role_active');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropIndex('idx_users_role_active');
        });
        Schema::table('products', function (Blueprint $t) {
            $t->dropIndex('idx_products_active_category');
        });
        Schema::table('delivery_batches', function (Blueprint $t) {
            $t->dropIndex('idx_delivery_batches_line_expires');
        });
        Schema::table('stock_movements', function (Blueprint $t) {
            $t->dropIndex('idx_stock_movements_supplier_id');
            $t->dropIndex('idx_stock_movements_order_line_id');
        });
        Schema::table('operation_logs', function (Blueprint $t) {
            $t->dropIndex('idx_operation_logs_user_created');
        });
        Schema::table('statements', function (Blueprint $t) {
            $t->dropIndex('idx_statements_period');
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->dropIndex('idx_orders_billing_entity_id');
            $t->dropIndex('idx_orders_statement_id');
        });
        Schema::table('receipts', function (Blueprint $t) {
            $t->dropIndex('idx_receipts_statement_voided');
        });
        Schema::table('payment_proofs', function (Blueprint $t) {
            $t->dropIndex('idx_payment_proofs_receipt_status');
        });
        Schema::table('return_orders', function (Blueprint $t) {
            $t->dropIndex('idx_return_orders_order_voided');
        });
    }
};
