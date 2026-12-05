<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('business_tax_profile_version_id')
                ->nullable()
                ->after('tax_calculation_version')
                ->constrained('business_tax_profile_versions')
                ->restrictOnDelete();
            $table->json('tax_profile_snapshot')->nullable()->after('business_tax_profile_version_id');
            $table->timestamp('tax_profile_resolved_at')->nullable()->after('tax_profile_snapshot');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'tax_profile_snapshot')
            && DB::table('orders')->where(function ($query): void {
                $query->whereNotNull('tax_profile_snapshot')
                    ->orWhereNotNull('business_tax_profile_version_id')
                    ->orWhereNotNull('tax_profile_resolved_at');
            })->exists()) {
            throw new RuntimeException('No se puede revertir: existen ventas con referencias o snapshots de perfil tributario que deben conservarse.');
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('business_tax_profile_version_id');
            $table->dropColumn(['tax_profile_snapshot', 'tax_profile_resolved_at']);
        });
    }
};
