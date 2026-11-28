<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->string('product_sku_snapshot', 120)->nullable()->after('product_name');
        });

        Schema::create('pos_sale_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('session_id')->constrained('pos_cash_sessions')->restrictOnDelete();
            $table->foreignId('cashier_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 16)->default('draft');
            $table->string('creation_idempotency_key', 100)->unique();
            $table->char('creation_request_hash', 64);
            $table->char('draft_payload_hash', 64);
            $table->json('items_snapshot');
            $table->json('buyer_snapshot');
            $table->json('receipt_request')->nullable();
            $table->json('quote_snapshot');
            $table->char('quote_hash', 64);
            $table->foreignId('confirmed_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $table->string('confirmation_idempotency_key', 100)->nullable()->unique();
            $table->char('confirmation_request_hash', 64)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->timestamps();
            $table->index(['session_id', 'status', 'updated_at']);
            $table->index(['cashier_user_id', 'status']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('pos_sale_drafts') && DB::table('pos_sale_drafts')->exists()) {
            throw new RuntimeException('No se puede revertir POS mientras existan borradores o ventas con su clave de recuperación.');
        }
        if (Schema::hasTable('order_items') && DB::table('order_items')->whereNotNull('product_sku_snapshot')->exists()) {
            throw new RuntimeException('No se puede quitar el snapshot SKU mientras haya líneas de venta POS que lo utilicen.');
        }

        Schema::dropIfExists('pos_sale_drafts');

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('product_sku_snapshot');
        });
    }
};
