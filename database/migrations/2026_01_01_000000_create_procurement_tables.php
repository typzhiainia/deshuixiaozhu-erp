<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('units', function(Blueprint $t) {
            $t->id(); $t->string('name',100)->unique(); $t->string('contact',60);
            $t->string('phone',40); $t->string('address',220); $t->timestamps();
        });
        Schema::create('users', function(Blueprint $t) {
            $t->id(); $t->string('username',60)->unique(); $t->string('name',100);
            $t->string('role',15); $t->foreignId('unit_id')->nullable()->constrained('units');
            $t->string('password'); $t->boolean('active')->default(true);
            $t->rememberToken(); $t->timestamps();
        });
        Schema::create('products', function(Blueprint $t) {
            $t->id(); $t->string('name',80); $t->string('category',40);
            $t->string('spec',80); $t->string('measure',12); $t->string('image',80)->nullable();
            $t->boolean('active')->default(true); $t->timestamps();
            $t->unique(['name','spec','measure']);
        });
        Schema::create('orders', function(Blueprint $t) {
            $t->id(); $t->foreignId('unit_id')->constrained(); $t->foreignId('user_id')->constrained();
            $t->uuid('submit_token'); $t->string('number',32)->unique();
            $t->date('delivery_date'); $t->dateTime('cutoff_at'); $t->string('status',16)->default('submitted');
            $t->string('unit_name',100); $t->string('contact',60); $t->string('phone',40);
            $t->string('address',220); $t->string('note',500)->default('');
            $t->unsignedInteger('version')->default(1); $t->timestamps();
            $t->unique(['unit_id','submit_token']); $t->index(['delivery_date','status']); $t->index(['unit_id','delivery_date']);
        });
        Schema::create('order_lines', function(Blueprint $t) {
            $t->id(); $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained(); $t->string('name',80);
            $t->string('spec',80); $t->string('measure',12);
            $t->unsignedInteger('requested'); $t->unsignedInteger('actual')->nullable();
            $t->unique(['order_id','product_id']);
        });
        Schema::create('invoices', function(Blueprint $t) {
            $t->id(); $t->foreignId('unit_id')->constrained(); $t->foreignId('user_id')->constrained();
            $t->string('number',80); $t->char('period',7); $t->string('path')->unique();
            $t->timestamps(); $t->unique(['unit_id','number']); $t->index(['unit_id','period']);
        });
        Schema::create('invoice_orders', function(Blueprint $t) {
            $t->foreignId('invoice_id')->constrained()->cascadeOnDelete(); $t->foreignId('order_id')->constrained();
            $t->primary(['invoice_id','order_id']); $t->index('order_id');
        });
    }
    public function down(): void
    {
        foreach (['invoice_orders','invoices','order_lines','orders','products','users','units'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
