<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_branch_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamp('assigned_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'user_id']);
            $table->index(['user_id', 'is_active']);
        });

        Schema::create('service_branch_assignment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assignment_id')->constrained('service_branch_assignments')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 20);
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at');
            $table->index(['assignment_id', 'id']);
        });

        Schema::create('service_work_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('vehicle_plate', 16)->nullable();
            $table->string('vehicle_make', 80)->nullable();
            $table->string('vehicle_model', 80)->nullable();
            $table->unsignedInteger('odometer_km')->nullable();
            $table->text('internal_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['branch_id', 'assigned_to', 'updated_at']);
            $table->index(['branch_id', 'created_at']);
        });

        Schema::create('service_work_order_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_work_order_id')->constrained('service_work_orders')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 32);
            $table->string('reason', 500)->nullable();
            $table->json('before_values')->nullable();
            $table->json('after_values')->nullable();
            $table->timestamp('created_at');
            $table->index(['service_work_order_id', 'id']);
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            foreach (['service_branch_assignment_events', 'service_work_order_audits'] as $table) {
                DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'service work order history is immutable'");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'service work order history is immutable'");
            }
        } elseif (DB::connection()->getDriverName() === 'sqlite') {
            foreach (['service_branch_assignment_events', 'service_work_order_audits'] as $table) {
                DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'service work order history is immutable'); END");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'service work order history is immutable'); END");
            }
        }
    }

    public function down(): void
    {
        foreach (['service_work_order_audits', 'service_branch_assignment_events'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Cannot roll back service work order history while audit events exist. Archive them through an approved procedure first.');
            }
        }
        if (Schema::hasTable('service_work_orders') && DB::table('service_work_orders')->exists()) {
            throw new RuntimeException('Cannot roll back service work orders while records exist. Archive them through an approved procedure first.');
        }
        if (Schema::hasTable('service_branch_assignments') && DB::table('service_branch_assignments')->exists()) {
            throw new RuntimeException('Cannot roll back service branch assignments while records exist.');
        }

        foreach (['service_branch_assignment_events', 'service_work_order_audits'] as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_update");
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_delete");
        }
        Schema::dropIfExists('service_work_order_audits');
        Schema::dropIfExists('service_work_orders');
        Schema::dropIfExists('service_branch_assignment_events');
        Schema::dropIfExists('service_branch_assignments');
    }
};
