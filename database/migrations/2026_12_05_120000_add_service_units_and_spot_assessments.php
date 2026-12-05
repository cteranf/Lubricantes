<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            $table->string('unit_code', 3)->nullable()->after('tax_affectation');
            $table->string('quantity_nature', 24)->nullable()->after('unit_code');
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->string('service_unit_code_snapshot', 3)->nullable()->after('line_code_snapshot');
            $table->string('service_quantity_nature_snapshot', 24)->nullable()->after('service_unit_code_snapshot');
        });

        Schema::create('service_spot_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('electronic_document_id')->constrained('electronic_documents')->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->uuid('idempotency_key');
            $table->char('request_hash', 64);
            $table->char('operation_fingerprint', 64);
            $table->json('operation_snapshot');
            $table->string('outcome', 20);
            $table->text('rationale');
            $table->string('evidence_reference', 255)->nullable();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['electronic_document_id', 'order_item_id', 'version'], 'spot_assessment_line_version_unique');
            $table->unique(['electronic_document_id', 'idempotency_key'], 'spot_assessment_idempotency_unique');
            $table->index(['electronic_document_id', 'order_item_id', 'created_at'], 'spot_assessment_history_index');
        });

        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            DB::unprepared("CREATE TRIGGER services_unit_insert_check BEFORE INSERT ON services FOR EACH ROW BEGIN IF NOT ((NEW.unit_code IS NULL AND NEW.quantity_nature IS NULL) OR (NEW.unit_code IS NOT NULL AND NEW.unit_code = 'ZZ' AND NEW.quantity_nature IS NOT NULL AND NEW.quantity_nature IN ('quantifiable', 'non_quantifiable'))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invalid service unit definition'; END IF; END");
            DB::unprepared("CREATE TRIGGER services_unit_update_check BEFORE UPDATE ON services FOR EACH ROW BEGIN IF NOT ((NEW.unit_code IS NULL AND NEW.quantity_nature IS NULL) OR (NEW.unit_code IS NOT NULL AND NEW.unit_code = 'ZZ' AND NEW.quantity_nature IS NOT NULL AND NEW.quantity_nature IN ('quantifiable', 'non_quantifiable'))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invalid service unit definition'; END IF; END");
            DB::unprepared("CREATE TRIGGER service_spot_assessments_no_update BEFORE UPDATE ON service_spot_assessments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'service spot assessments are append-only'");
            DB::unprepared("CREATE TRIGGER service_spot_assessments_no_delete BEFORE DELETE ON service_spot_assessments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'service spot assessments are append-only'");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER services_unit_insert_check BEFORE INSERT ON services WHEN NOT ((NEW.unit_code IS NULL AND NEW.quantity_nature IS NULL) OR (NEW.unit_code IS NOT NULL AND NEW.unit_code = 'ZZ' AND NEW.quantity_nature IS NOT NULL AND NEW.quantity_nature IN ('quantifiable', 'non_quantifiable'))) BEGIN SELECT RAISE(ABORT, 'invalid service unit definition'); END");
            DB::unprepared("CREATE TRIGGER services_unit_update_check BEFORE UPDATE OF unit_code, quantity_nature ON services WHEN NOT ((NEW.unit_code IS NULL AND NEW.quantity_nature IS NULL) OR (NEW.unit_code IS NOT NULL AND NEW.unit_code = 'ZZ' AND NEW.quantity_nature IS NOT NULL AND NEW.quantity_nature IN ('quantifiable', 'non_quantifiable'))) BEGIN SELECT RAISE(ABORT, 'invalid service unit definition'); END");
            DB::unprepared("CREATE TRIGGER service_spot_assessments_no_update BEFORE UPDATE ON service_spot_assessments BEGIN SELECT RAISE(ABORT, 'service spot assessments are append-only'); END");
            DB::unprepared("CREATE TRIGGER service_spot_assessments_no_delete BEFORE DELETE ON service_spot_assessments BEGIN SELECT RAISE(ABORT, 'service spot assessments are append-only'); END");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('service_spot_assessments') && DB::table('service_spot_assessments')->exists()) {
            throw new RuntimeException('Cannot roll back service units/SPOT assessments while assessment history exists.');
        }
        if (Schema::hasColumn('order_items', 'service_unit_code_snapshot')
            && DB::table('order_items')->whereNotNull('service_unit_code_snapshot')->orWhereNotNull('service_quantity_nature_snapshot')->exists()) {
            throw new RuntimeException('Cannot roll back service unit snapshots while order history references them.');
        }
        if (Schema::hasColumn('services', 'unit_code')
            && DB::table('services')->whereNotNull('unit_code')->orWhereNotNull('quantity_nature')->exists()) {
            throw new RuntimeException('Cannot roll back service unit definitions while the catalog uses them.');
        }

        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql' || $driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS services_unit_insert_check');
            DB::unprepared('DROP TRIGGER IF EXISTS services_unit_update_check');
            DB::unprepared('DROP TRIGGER IF EXISTS service_spot_assessments_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS service_spot_assessments_no_delete');
        }
        Schema::dropIfExists('service_spot_assessments');
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn(['service_unit_code_snapshot', 'service_quantity_nature_snapshot']));
        Schema::table('services', fn (Blueprint $table) => $table->dropColumn(['unit_code', 'quantity_nature']));
    }
};
