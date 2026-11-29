<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_sale_proformas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('draft_id')->constrained('pos_sale_drafts')->restrictOnDelete();
            $table->foreignId('cashier_user_id')->constrained('users')->restrictOnDelete();
            $table->string('reference', 40)->unique();
            $table->uuid('idempotency_key')->unique();
            $table->unsignedInteger('draft_version');
            $table->char('quote_hash', 64);
            $table->json('snapshot');
            $table->timestamp('issued_at');
            $table->timestamp('valid_until');
            $table->timestamps();
            $table->index(['draft_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('pos_sale_proformas') && DB::table('pos_sale_proformas')->exists()) {
            throw new RuntimeException('No se puede revertir POS mientras existan proformas emitidas con snapshots históricos.');
        }

        Schema::dropIfExists('pos_sale_proformas');
    }
};
