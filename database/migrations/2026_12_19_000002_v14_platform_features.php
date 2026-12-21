<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('units', function (Blueprint $t) {
            $t->string('route_name', 60)->default('');
            $t->index('route_name');
        });

        Schema::create('return_orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->foreignId('unit_id')->constrained('units');
            $t->foreignId('billing_entity_id')->nullable()->constrained('billing_entities')->nullOnDelete();
            $t->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $t->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $t->string('product_name', 80);
            $t->string('measure', 12)->default('件');
            $t->unsignedBigInteger('quantity')->default(0); // hundredths
            $t->unsignedBigInteger('amount_cents');
            $t->string('disposition', 16)->default('credit'); // restock | loss | credit
            $t->date('occurred_on');
            $t->string('reason', 200)->default('');
            $t->string('token', 36)->unique();
            $t->foreignId('user_id')->constrained('users');
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason', 200)->nullable();
            $t->timestamps();
            $t->index(['occurred_on', 'unit_id']);
        });

        Schema::create('supplier_certificates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_id')->constrained('upstream_suppliers')->cascadeOnDelete();
            $t->string('doc_type', 40); // 营业执照 | 食品经营许可证 | 农残检测报告 | 其他资质
            $t->string('doc_no', 80)->default('');
            $t->date('expires_on')->nullable();
            $t->string('file_path', 120)->nullable();
            $t->string('note', 200)->default('');
            $t->foreignId('user_id')->constrained('users');
            $t->timestamps();
            $t->index(['supplier_id', 'expires_on']);
        });

        Schema::create('payment_proofs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('statement_id')->constrained('statements')->cascadeOnDelete();
            $t->foreignId('unit_id')->constrained('units');
            $t->unsignedBigInteger('amount_cents');
            $t->string('file_path', 120);
            $t->string('note', 200)->default('');
            $t->string('status', 16)->default('pending'); // pending | approved | rejected
            $t->foreignId('submitted_by')->constrained('users');
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 200)->nullable();
            $t->foreignId('receipt_id')->nullable()->constrained('receipts')->nullOnDelete();
            $t->timestamps();
            $t->index(['status', 'statement_id']);
        });

        Schema::create('api_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('token_hash', 64)->unique();
            $t->string('prefix', 16);
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_tokens');
        Schema::dropIfExists('payment_proofs');
        Schema::dropIfExists('supplier_certificates');
        Schema::dropIfExists('return_orders');
        Schema::table('units', function (Blueprint $t) {
            $t->dropIndex(['route_name']);
            $t->dropColumn('route_name');
        });
    }
};
