<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_qa_email_dispatches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('electronic_document_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('document_version');
            $table->string('recipient', 254);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resend_of_id')->nullable()->constrained('billing_qa_email_dispatches')->restrictOnDelete();
            $table->uuid('request_key');
            $table->string('status', 24)->default('pending');
            $table->string('subject', 255);
            $table->char('xml_sha256', 64);
            $table->char('pdf_sha256', 64);
            $table->string('xml_path', 255);
            $table->string('pdf_path', 255);
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('uncertain_at')->nullable();
            $table->text('safe_error')->nullable();
            $table->timestamps();
            $table->unique(['electronic_document_id', 'request_key'], 'bqa_email_document_request_unique');
            $table->index(['electronic_document_id', 'created_at'], 'bqa_email_document_created_index');
        });
        Schema::create('billing_qa_email_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('billing_qa_email_dispatch_id')->constrained('billing_qa_email_dispatches')->restrictOnDelete();
            $table->unsignedInteger('attempt_number');
            $table->string('status', 24);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('safe_message')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['billing_qa_email_dispatch_id', 'id'], 'bqa_email_events_dispatch_id_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('billing_qa_email_events') && Schema::hasTable('billing_qa_email_dispatches') && DB::table('billing_qa_email_dispatches')->exists()) {
            throw new RuntimeException('No se pueden revertir envíos QA existentes sin perder su historial.');
        }
        Schema::dropIfExists('billing_qa_email_events');
        Schema::dropIfExists('billing_qa_email_dispatches');
    }
};
