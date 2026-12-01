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
            $table->string('line_type', 16)->default('product')->after('order_id')->index('order_items_line_type_index');
            $table->foreignId('service_id')->nullable()->after('product_id')->constrained('services')->restrictOnDelete();
            $table->string('line_name_snapshot', 180)->nullable()->after('product_name');
            $table->string('line_code_snapshot', 50)->nullable()->after('product_sku_snapshot');
        });

        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            // MySQL rejects CHECK references to product_id because its legacy FK
            // uses ON DELETE SET NULL. Triggers enforce the cross-reference rule.
            DB::unprepared("CREATE TRIGGER order_items_service_line_insert_check BEFORE INSERT ON order_items FOR EACH ROW BEGIN IF NOT ((NEW.line_type = 'product' AND NEW.service_id IS NULL) OR (NEW.line_type = 'service' AND NEW.service_id IS NOT NULL AND NEW.product_id IS NULL)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order_items line reference mismatch'; END IF; END");
            DB::unprepared("CREATE TRIGGER order_items_service_line_update_check BEFORE UPDATE ON order_items FOR EACH ROW BEGIN IF NOT ((NEW.line_type = 'product' AND NEW.service_id IS NULL) OR (NEW.line_type = 'service' AND NEW.service_id IS NOT NULL AND NEW.product_id IS NULL)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order_items line reference mismatch'; END IF; END");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER order_items_service_line_insert_check BEFORE INSERT ON order_items WHEN NOT ((NEW.line_type = 'product' AND NEW.service_id IS NULL) OR (NEW.line_type = 'service' AND NEW.service_id IS NOT NULL AND NEW.product_id IS NULL)) BEGIN SELECT RAISE(ABORT, 'order_items line reference mismatch'); END");
            DB::unprepared("CREATE TRIGGER order_items_service_line_update_check BEFORE UPDATE OF line_type, product_id, service_id ON order_items WHEN NOT ((NEW.line_type = 'product' AND NEW.service_id IS NULL) OR (NEW.line_type = 'service' AND NEW.service_id IS NOT NULL AND NEW.product_id IS NULL)) BEGIN SELECT RAISE(ABORT, 'order_items line reference mismatch'); END");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_items', 'service_id')
            && DB::table('order_items')->where('line_type', 'service')->orWhereNotNull('service_id')->exists()) {
            throw new RuntimeException('Cannot roll back service order lines while historical service lines exist. Archive them through an approved procedure first.');
        }

        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS order_items_service_line_insert_check');
            DB::unprepared('DROP TRIGGER IF EXISTS order_items_service_line_update_check');
        } elseif ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS order_items_service_line_insert_check');
            DB::unprepared('DROP TRIGGER IF EXISTS order_items_service_line_update_check');
        }

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropForeign(['service_id']);
            $table->dropIndex('order_items_line_type_index');
            $table->dropColumn(['line_type', 'service_id', 'line_name_snapshot', 'line_code_snapshot']);
        });
    }
};
