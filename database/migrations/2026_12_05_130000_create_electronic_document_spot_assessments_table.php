<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('electronic_document_spot_assessments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('electronic_document_id');
            $table->unsignedInteger('version');
            $table->unsignedInteger('document_version');
            $table->uuid('idempotency_key');
            $table->char('request_hash', 64);
            $table->char('operation_fingerprint', 64);
            $table->json('operation_snapshot');
            $table->json('line_assessment_references');
            $table->string('outcome', 20);
            $table->text('facts_considered');
            $table->text('rationale');
            $table->string('evidence_reference', 255)->nullable();
            $table->unsignedBigInteger('actor_id');
            $table->timestamp('created_at');
            $table->unique(['electronic_document_id', 'version'], 'doc_spot_assessment_version_unique');
            $table->unique(['electronic_document_id', 'idempotency_key'], 'doc_spot_assessment_idempotency_unique');
            $table->index(['electronic_document_id', 'created_at'], 'doc_spot_assessment_history_index');
            $table->foreign('electronic_document_id', 'document_spot_document_fk')->references('id')->on('electronic_documents')->restrictOnDelete();
            $table->foreign('actor_id', 'document_spot_actor_fk')->references('id')->on('users')->restrictOnDelete();
        });

        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            DB::unprepared("CREATE TRIGGER electronic_document_spot_assessments_no_update BEFORE UPDATE ON electronic_document_spot_assessments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'document spot assessments are append-only'");
            DB::unprepared("CREATE TRIGGER electronic_document_spot_assessments_no_delete BEFORE DELETE ON electronic_document_spot_assessments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'document spot assessments are append-only'");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER electronic_document_spot_assessments_no_update BEFORE UPDATE ON electronic_document_spot_assessments BEGIN SELECT RAISE(ABORT, 'document spot assessments are append-only'); END");
            DB::unprepared("CREATE TRIGGER electronic_document_spot_assessments_no_delete BEFORE DELETE ON electronic_document_spot_assessments BEGIN SELECT RAISE(ABORT, 'document spot assessments are append-only'); END");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('electronic_document_spot_assessments') && DB::table('electronic_document_spot_assessments')->exists()) {
            throw new RuntimeException('Cannot roll back document SPOT assessment history while records exist.');
        }

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'sqlite'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS electronic_document_spot_assessments_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS electronic_document_spot_assessments_no_delete');
        }

        Schema::dropIfExists('electronic_document_spot_assessments');
    }
};
