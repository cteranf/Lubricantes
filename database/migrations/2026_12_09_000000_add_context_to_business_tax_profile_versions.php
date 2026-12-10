<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_tax_profile_versions', function (Blueprint $table): void {
            $table->string('profile_context', 32)->nullable()->after('reason_code');
            $table->string('profile_context_label', 160)->nullable()->after('profile_context');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE business_tax_profile_versions ADD CONSTRAINT chk_business_tax_profile_context CHECK ((profile_context IS NULL AND profile_context_label IS NULL) OR (profile_context IS NOT NULL AND BINARY profile_context = BINARY 'synthetic_qa' AND profile_context_label IS NOT NULL AND BINARY profile_context_label = BINARY 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL'))");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER business_tax_profile_context_insert_consistency BEFORE INSERT ON business_tax_profile_versions WHEN NOT ((NEW.profile_context IS NULL AND NEW.profile_context_label IS NULL) OR (NEW.profile_context IS NOT NULL AND NEW.profile_context = 'synthetic_qa' AND NEW.profile_context_label IS NOT NULL AND NEW.profile_context_label = 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL')) BEGIN SELECT RAISE(ABORT, 'invalid business tax profile context'); END");
            DB::unprepared("CREATE TRIGGER business_tax_profile_context_update_consistency BEFORE UPDATE ON business_tax_profile_versions WHEN NOT ((NEW.profile_context IS NULL AND NEW.profile_context_label IS NULL) OR (NEW.profile_context IS NOT NULL AND NEW.profile_context = 'synthetic_qa' AND NEW.profile_context_label IS NOT NULL AND NEW.profile_context_label = 'ESCENARIO SINTÉTICO QA — NO ES DECLARACIÓN TRIBUTARIA REAL')) BEGIN SELECT RAISE(ABORT, 'invalid business tax profile context'); END");
        }
    }

    public function down(): void
    {
        if (DB::table('business_tax_profile_versions')->where(function ($query): void {
            $query->whereNotNull('profile_context')->orWhereNotNull('profile_context_label');
        })->exists()) {
            throw new RuntimeException('No se puede revertir: existen versiones con contexto tributario que deben conservarse.');
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE business_tax_profile_versions DROP CONSTRAINT chk_business_tax_profile_context');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS business_tax_profile_context_insert_consistency');
            DB::unprepared('DROP TRIGGER IF EXISTS business_tax_profile_context_update_consistency');
        }

        Schema::table('business_tax_profile_versions', function (Blueprint $table): void {
            $table->dropColumn(['profile_context', 'profile_context_label']);
        });
    }
};
