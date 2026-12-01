<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50);
            $table->string('normalized_code', 50)->unique('services_normalized_code_unique');
            $table->string('name', 180);
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2);
            $table->char('currency', 3)->default('PEN');
            $table->unsignedSmallInteger('estimated_duration_minutes')->nullable();
            $table->string('tax_affectation', 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'name', 'id'], 'services_status_name_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('services');
    }
};
