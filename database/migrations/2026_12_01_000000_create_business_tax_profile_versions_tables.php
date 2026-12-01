<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_tax_profile_controls', function (Blueprint $table): void {
            $table->string('singleton_key', 20)->primary();
            $table->unsignedInteger('current_version')->default(0);
            $table->timestamps();
        });

        Schema::create('business_tax_profile_versions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('version')->unique();
            $table->enum('action', ['declared', 'withdrawn']);
            $table->enum('regime_code', ['nrus', 'rer', 'rmt', 'general'])->nullable();
            $table->date('effective_from');
            $table->enum('reason_code', ['initial_declaration', 'regime_change', 'correction', 'withdrawal']);
            $table->uuid('idempotency_key')->unique();
            $table->char('request_hash', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index(['effective_from', 'version']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE business_tax_profile_versions ADD CONSTRAINT chk_business_tax_profile_action_regime CHECK ((action = 'declared' AND regime_code IS NOT NULL AND reason_code <> 'withdrawal') OR (action = 'withdrawn' AND regime_code IS NULL AND reason_code = 'withdrawal'))");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER business_tax_profile_versions_insert_consistency BEFORE INSERT ON business_tax_profile_versions WHEN NOT ((NEW.action = 'declared' AND NEW.regime_code IS NOT NULL AND NEW.reason_code <> 'withdrawal') OR (NEW.action = 'withdrawn' AND NEW.regime_code IS NULL AND NEW.reason_code = 'withdrawal')) BEGIN SELECT RAISE(ABORT, 'invalid business tax profile version'); END");
            DB::unprepared("CREATE TRIGGER business_tax_profile_versions_update_consistency BEFORE UPDATE ON business_tax_profile_versions WHEN NOT ((NEW.action = 'declared' AND NEW.regime_code IS NOT NULL AND NEW.reason_code <> 'withdrawal') OR (NEW.action = 'withdrawn' AND NEW.regime_code IS NULL AND NEW.reason_code = 'withdrawal')) BEGIN SELECT RAISE(ABORT, 'invalid business tax profile version'); END");
        }

        DB::table('business_tax_profile_controls')->insert([
            'singleton_key' => 'primary',
            'current_version' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (Schema::hasTable('business_tax_profile_versions') && DB::table('business_tax_profile_versions')->exists()) {
            throw new RuntimeException('No se puede revertir la migración: existen versiones del perfil tributario que deben conservarse.');
        }

        Schema::dropIfExists('business_tax_profile_versions');
        Schema::dropIfExists('business_tax_profile_controls');
    }
};
