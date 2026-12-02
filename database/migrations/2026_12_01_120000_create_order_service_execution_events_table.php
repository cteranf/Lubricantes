<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_service_execution_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->string('event_type', 32);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('observation', 500)->nullable();
            $table->string('idempotency_key', 191)->unique();
            $table->timestamp('created_at');
            $table->index(['order_item_id', 'id']);
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER order_service_execution_events_insert_check BEFORE INSERT ON order_service_execution_events FOR EACH ROW BEGIN IF NOT (NEW.to_status IN ('not_started', 'in_progress', 'completed', 'cancelled') AND (NEW.from_status IS NULL OR NEW.from_status IN ('not_started', 'in_progress', 'completed', 'cancelled')) AND NEW.event_type IN ('registered_at_checkout', 'started', 'completed', 'cancelled')) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invalid service execution event'; END IF; END");
            DB::unprepared("CREATE TRIGGER order_service_execution_events_no_update BEFORE UPDATE ON order_service_execution_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'service execution history is immutable'");
            DB::unprepared("CREATE TRIGGER order_service_execution_events_no_delete BEFORE DELETE ON order_service_execution_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'service execution history is immutable'");
        } elseif (DB::connection()->getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER order_service_execution_events_insert_check BEFORE INSERT ON order_service_execution_events WHEN NOT (NEW.to_status IN ('not_started', 'in_progress', 'completed', 'cancelled') AND (NEW.from_status IS NULL OR NEW.from_status IN ('not_started', 'in_progress', 'completed', 'cancelled')) AND NEW.event_type IN ('registered_at_checkout', 'started', 'completed', 'cancelled')) BEGIN SELECT RAISE(ABORT, 'invalid service execution event'); END");
            DB::unprepared("CREATE TRIGGER order_service_execution_events_no_update BEFORE UPDATE ON order_service_execution_events BEGIN SELECT RAISE(ABORT, 'service execution history is immutable'); END");
            DB::unprepared("CREATE TRIGGER order_service_execution_events_no_delete BEFORE DELETE ON order_service_execution_events BEGIN SELECT RAISE(ABORT, 'service execution history is immutable'); END");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('order_service_execution_events') && DB::table('order_service_execution_events')->exists()) {
            throw new RuntimeException('Cannot roll back service execution history while events exist. Archive them through an approved procedure first.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS order_service_execution_events_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS order_service_execution_events_no_delete');
        DB::unprepared('DROP TRIGGER IF EXISTS order_service_execution_events_insert_check');
        Schema::dropIfExists('order_service_execution_events');
    }
};
