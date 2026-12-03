<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CatalogService;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderServiceExecutionEvent;
use App\Models\PaymentSubmission;
use App\Models\PaymentTransaction;
use App\Models\ServiceBranchAssignment;
use App\Models\ServiceBranchAssignmentEvent;
use App\Models\ServiceWorkOrder;
use App\Models\ServiceWorkOrderAudit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

#[Group('mysql')]
class MySqlServiceOrderLinesConcurrencyTest extends TestCase
{
    private const DATABASE = 'lubristore_service_order_lines_20261201_test';

    private string $directory;

    private string $connectionConfigFile;

    /** @var array<int, Process> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('SERVICE_ORDER_LINES_MYSQL_DATABASE') !== self::DATABASE) {
            $this->markTestSkipped('Set SERVICE_ORDER_LINES_MYSQL_DATABASE to the dedicated service-line QA schema.');
        }

        config(['database.connections.service_order_lines_mysql' => [
            'driver' => 'mysql',
            'host' => getenv('SERVICE_ORDER_LINES_MYSQL_HOST') ?: '127.0.0.1',
            'port' => getenv('SERVICE_ORDER_LINES_MYSQL_PORT') ?: '3306',
            'database' => self::DATABASE,
            'username' => getenv('SERVICE_ORDER_LINES_MYSQL_USERNAME') ?: 'root',
            'password' => getenv('SERVICE_ORDER_LINES_MYSQL_PASSWORD') ?: '',
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => 'InnoDB',
            'options' => [\PDO::ATTR_TIMEOUT => 10],
        ]]);
        DB::purge('service_order_lines_mysql');
        DB::setDefaultConnection('service_order_lines_mysql');

        $target = DB::selectOne('SELECT DATABASE() AS database_name, @@default_storage_engine AS engine');
        $this->assertSame(self::DATABASE, $target->database_name);
        $this->assertSame('InnoDB', $target->engine);

        // The dedicated schema is disposable; create an isolated, deterministic test fixture.
        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->assertSame('InnoDB', DB::table('information_schema.tables')->where('table_schema', self::DATABASE)->where('table_name', 'order_items')->value('ENGINE'));

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'service-order-lines-race-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        $this->connectionConfigFile = $this->directory.DIRECTORY_SEPARATOR.'connection.json';
        file_put_contents($this->connectionConfigFile, json_encode(config('database.connections.service_order_lines_mysql'), JSON_THROW_ON_ERROR), LOCK_EX);
        @chmod($this->connectionConfigFile, 0600);
    }

    protected function tearDown(): void
    {
        if (isset($this->directory) && is_dir($this->directory)) {
            @touch($this->path('release'));
        }
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            foreach (glob($this->directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function test_two_independent_checkouts_with_the_same_service_token_create_one_order_line(): void
    {
        $warehouse = Warehouse::query()->where('is_default', true)->sole();
        $branch = Branch::query()->findOrFail($warehouse->branch_id);
        $branch->update(['is_active' => true, 'allows_pickup' => true, 'serves_public' => true]);
        $service = CatalogService::query()->create([
            'code' => 'RACE-'.Str::upper(Str::random(8)),
            'normalized_code' => 'RACE-'.Str::upper(Str::random(8)),
            'name' => 'Servicio de concurrencia QA',
            'price' => '34.50',
            'currency' => 'PEN',
            'is_active' => true,
        ]);
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $payload = [
            'checkout_token' => (string) Str::uuid(),
            'delivery_type' => 'pickup',
            'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia',
            'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        ];
        $account = ['token' => $customer->createToken('service-checkout-race')->plainTextToken, 'payload' => $payload];
        $accountsPath = $this->path('accounts.json');
        file_put_contents($accountsPath, json_encode([$account, $account], JSON_THROW_ON_ERROR), LOCK_EX);
        @chmod($accountsPath, 0600);

        config(['database.connections.service_order_lines_observer' => DB::connection()->getConfig()]);
        $observer = DB::connection('service_order_lines_observer');
        $observerId = (int) $observer->selectOne('SELECT CONNECTION_ID() AS id')->id;

        $first = $this->startWorker('hold-and-checkout', $accountsPath, 'service-a', '-', '0');
        $firstId = (int) $this->waitForFile('service-a.ready');
        $this->waitForFile('service-a.held');
        $second = $this->startWorker('checkout', $accountsPath, 'service-b', 'start', '1');
        $secondId = (int) $this->waitForFile('service-b.ready');
        $this->assertNotSame($firstId, $secondId);
        $this->assertNotSame($observerId, $firstId);
        $this->assertNotSame($observerId, $secondId);
        touch($this->path('start'));
        $this->waitForFile('service-b.started');
        $this->waitForBranchLockWait($observer, $secondId, $firstId);
        touch($this->path('release'));
        $first->wait();
        $second->wait();
        $firstResult = $this->readResult($first, 'service-a');
        $secondResult = $this->readResult($second, 'service-b');
        DB::purge('service_order_lines_observer');

        $this->assertSame(201, $firstResult['status']);
        $this->assertSame(200, $secondResult['status']);
        $this->assertSame($firstResult['order_id'], $secondResult['order_id']);
        $orderId = $firstResult['order_id'];
        $this->assertSame(1, DB::table('orders')->where('checkout_token', $payload['checkout_token'])->count());
        $this->assertSame(1, DB::table('service_work_orders')->where('order_id', $orderId)->count());
        $this->assertSame(1, DB::table('service_work_order_audits')->where('service_work_order_id', DB::table('service_work_orders')->where('order_id', $orderId)->value('id'))->where('event', 'created')->count());
        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId,
            'line_type' => 'service',
            'service_id' => $service->id,
            'product_id' => null,
            'quantity' => 1,
            'price' => '34.50',
        ]);
        $this->assertSame(0, InventoryReservation::query()->where('order_id', $orderId)->count());
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'order')->where('reference_id', (string) $orderId)->count());
    }

    public function test_service_start_and_cancellation_race_serializes_on_the_order_lock(): void
    {
        [$order, $line, $admin] = $this->serviceOrderFixture(readyForExecution: true);
        $startAccount = ['token' => $admin->createToken('service-start-race')->plainTextToken, 'path' => '/api/v1/admin/orders/'.$order->id.'/service-lines/'.$line->id.'/start', 'method' => 'POST', 'payload' => []];
        $cancelAccount = ['token' => $admin->createToken('service-cancel-race')->plainTextToken, 'path' => '/api/v1/admin/orders/'.$order->id.'/fulfillment/cancel', 'method' => 'POST', 'payload' => ['reason' => 'Cancelación concurrente QA']];

        [$startResult, $cancelResult] = $this->raceAccounts($startAccount, $cancelAccount);
        $this->assertContains($startResult['status'], [200, 422]);
        $this->assertContains($cancelResult['status'], [200, 422]);
        $final = $order->fresh();
        $lineState = OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->orderByDesc('id')->value('to_status');
        if ($startResult['status'] === 200) {
            $this->assertSame('in_progress', $lineState);
            $this->assertNotSame('canceled', $final->status);
            $this->assertSame(422, $cancelResult['status']);
        } else {
            $this->assertSame(200, $cancelResult['status']);
            $this->assertSame('cancelled', $lineState);
            $this->assertSame('canceled', $final->status);
        }
        $this->assertSame(1, OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->where('to_status', $lineState)->count());
        $this->assertSame(0, InventoryReservation::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'order')->where('reference_id', (string) $order->id)->count());
        $this->assertSame($final->status === 'canceled' ? 1 : 0, DB::table('order_fulfillment_histories')->where('order_id', $order->id)->where('to_status', 'canceled')->count());
    }

    public function test_service_execution_and_reassignment_race_keeps_the_order_lock_and_branch_rule(): void
    {
        [$order, $line, $admin] = $this->serviceOrderFixture(readyForExecution: true);
        $workOrder = ServiceWorkOrder::query()->where('order_id', $order->id)->sole();
        $assignedTechnician = User::query()->findOrFail($workOrder->assigned_to);
        $newBranch = Branch::query()->create([
            'code' => 'WORACE-'.Str::upper(Str::random(5)), 'name' => 'Sede secundaria QA', 'address' => 'Av. QA 500',
            'department' => 'Lima', 'province' => 'Lima', 'district' => 'Lima', 'allows_pickup' => true,
            'serves_public' => true, 'is_active' => true,
        ]);
        $newTechnician = User::factory()->create(['role' => 'service_technician', 'is_active' => true]);
        $assignment = ServiceBranchAssignment::query()->create([
            'branch_id' => $newBranch->id, 'user_id' => $newTechnician->id, 'assigned_by' => $admin->id,
            'is_active' => true, 'assigned_at' => now(),
        ]);
        ServiceBranchAssignmentEvent::query()->create([
            'assignment_id' => $assignment->id, 'actor_id' => $admin->id, 'event' => 'assigned',
            'reason' => 'MySQL reassign race fixture', 'created_at' => now(),
        ]);
        $startAccount = [
            'token' => $assignedTechnician->createToken('work-order-start-race')->plainTextToken,
            'path' => '/api/v1/service-work-orders/orders/'.$order->id.'/lines/'.$line->id.'/start', 'method' => 'POST', 'payload' => [],
        ];
        $assignAccount = [
            'token' => $admin->createToken('work-order-assign-race')->plainTextToken,
            'path' => '/api/v1/service-work-orders/'.$workOrder->id.'/assign', 'method' => 'POST',
            'payload' => ['branch_id' => $newBranch->id, 'assigned_to' => $newTechnician->id, 'reason' => 'Cambio concurrente QA'],
        ];

        [$startResult, $assignResult] = $this->raceAccounts($startAccount, $assignAccount);
        $this->assertSame(200, $startResult['status']);
        $this->assertSame(422, $assignResult['status']);
        $this->assertSame($workOrder->branch_id, $workOrder->fresh()->branch_id);
        $this->assertSame($assignedTechnician->id, $workOrder->fresh()->assigned_to);
        $this->assertSame('in_progress', OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->orderByDesc('id')->value('to_status'));
        $this->assertSame(1, OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->where('to_status', 'in_progress')->count());
        $this->assertSame(1, ServiceWorkOrderAudit::query()->where('service_work_order_id', $workOrder->id)->where('event', 'assigned')->count());
        $this->assertSame(0, InventoryReservation::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'order')->where('reference_id', (string) $order->id)->count());
    }

    public function test_service_cancellation_and_treasury_payment_approval_race_preserves_serialized_result(): void
    {
        [$order, $line, $admin, $customer] = $this->serviceOrderFixture(includeCustomer: true);
        $treasury = User::factory()->create(['role' => 'treasury', 'is_active' => true]);
        $submission = PaymentSubmission::query()->create([
            'order_id' => $order->id, 'channel' => 'bank_transfer', 'status' => PaymentSubmission::PENDING_REVIEW,
            'expected_amount' => $order->total, 'amount' => $order->total, 'currency' => 'PEN',
            'operation_number' => 'RACE-'.$order->id, 'normalized_operation_number' => 'RACE'.$order->id,
            'duplicate_fingerprint' => hash('sha256', 'service-race-'.$order->id), 'declared_paid_at' => now(),
            'origin_bank' => 'Banco sintético', 'receiving_account_snapshot' => ['id' => 1],
            'submitted_by' => $customer->id, 'submitted_at' => now(), 'idempotency_key' => 'service-race-'.$order->id,
        ]);
        $cancelAccount = ['token' => $admin->createToken('service-cancel-approval-race')->plainTextToken, 'path' => '/api/v1/admin/orders/'.$order->id.'/fulfillment/cancel', 'method' => 'POST', 'payload' => ['reason' => 'Cancelación contra aprobación QA']];
        $approveAccount = ['token' => $treasury->createToken('service-approval-race')->plainTextToken, 'path' => '/api/v1/treasury/payment-submissions/'.$submission->id.'/approve', 'method' => 'PATCH', 'payload' => []];

        [$cancelResult, $approveResult] = $this->raceAccounts($cancelAccount, $approveAccount);
        $this->assertContains($cancelResult['status'], [200, 422]);
        $this->assertContains($approveResult['status'], [200, 409, 422]);
        $this->assertSame('canceled', $order->fresh()->status);
        if ($approveResult['status'] === 200) {
            $this->assertSame('approved', $order->fresh()->payment_status);
            $this->assertSame(PaymentSubmission::APPROVED, $submission->fresh()->status);
            $this->assertSame(1, PaymentTransaction::query()->where('order_id', $order->id)->where('status', PaymentTransaction::APPROVED)->count());
        } else {
            $this->assertSame(200, $cancelResult['status']);
            $this->assertSame('pending', $order->fresh()->payment_status);
            $this->assertSame(PaymentSubmission::PENDING_REVIEW, $submission->fresh()->status);
            $this->assertSame(0, PaymentTransaction::query()->where('order_id', $order->id)->count());
        }
        $this->assertSame('cancelled', OrderServiceExecutionEvent::query()->where('order_item_id', $line->id)->orderByDesc('id')->value('to_status'));
        $this->assertSame(0, InventoryReservation::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'order')->where('reference_id', (string) $order->id)->count());
        $this->assertSame(1, DB::table('order_fulfillment_histories')->where('order_id', $order->id)->where('to_status', 'canceled')->count());
    }

    private function serviceOrderFixture(bool $includeCustomer = false, bool $readyForExecution = false): array
    {
        $warehouse = Warehouse::query()->where('is_default', true)->sole();
        $branch = Branch::query()->findOrFail($warehouse->branch_id);
        $branch->update(['is_active' => true, 'allows_pickup' => true, 'serves_public' => true]);
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $code = 'EXEC-'.Str::upper(Str::random(8));
        $service = CatalogService::query()->create(['code' => $code, 'normalized_code' => $code, 'name' => 'Servicio de carrera QA', 'price' => '34.50', 'currency' => 'PEN', 'is_active' => true]);
        Sanctum::actingAs($customer);
        $response = $this->postJson('/api/v1/orders', [
            'checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
            'payment_method' => 'transferencia', 'items' => [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        ])->assertCreated();
        $order = Order::with('items')->findOrFail($response->json('id'));

        if ($readyForExecution) {
            $confirmedAt = now();
            PaymentTransaction::forceCreate([
                'order_id' => $order->id, 'gateway' => 'manual', 'payment_method' => 'transferencia',
                'transaction_type' => PaymentTransaction::PAYMENT, 'status' => PaymentTransaction::APPROVED,
                'amount' => $order->total, 'currency' => 'PEN', 'idempotency_key' => 'mysql-service-exec-'.$order->id,
                'approved_scope_key' => PaymentTransaction::approvedScopeKeyForOrder((int) $order->id),
                'confirmed_by' => $admin->id, 'confirmed_at' => $confirmedAt,
            ]);
            $order->forceFill(['payment_status' => 'approved', 'paid_at' => $confirmedAt])->save();
            $technician = User::factory()->create(['role' => 'service_technician', 'is_active' => true]);
            $assignment = ServiceBranchAssignment::query()->create([
                'branch_id' => $branch->id, 'user_id' => $technician->id, 'assigned_by' => $admin->id,
                'is_active' => true, 'assigned_at' => now(),
            ]);
            ServiceBranchAssignmentEvent::query()->create([
                'assignment_id' => $assignment->id, 'actor_id' => $admin->id, 'event' => 'assigned',
                'reason' => 'MySQL concurrency fixture', 'created_at' => now(),
            ]);
            ServiceWorkOrder::query()->where('order_id', $order->id)->update(['assigned_to' => $technician->id]);
            $workOrder = ServiceWorkOrder::query()->where('order_id', $order->id)->sole();
            ServiceWorkOrderAudit::query()->create([
                'service_work_order_id' => $workOrder->id, 'actor_id' => $admin->id,
                'event' => 'assigned', 'reason' => 'MySQL concurrency fixture',
                'before_values' => ['branch_id' => $branch->id, 'assigned_to' => null],
                'after_values' => ['branch_id' => $branch->id, 'assigned_to' => $technician->id],
                'created_at' => now(),
            ]);
        }

        return $includeCustomer ? [$order, $order->items->sole(), $admin, $customer] : [$order, $order->items->sole(), $admin];
    }

    private function raceAccounts(array $firstAccount, array $secondAccount): array
    {
        $firstPath = $this->path('account-first.json');
        $secondPath = $this->path('account-second.json');
        file_put_contents($firstPath, json_encode($firstAccount, JSON_THROW_ON_ERROR), LOCK_EX);
        file_put_contents($secondPath, json_encode($secondAccount, JSON_THROW_ON_ERROR), LOCK_EX);
        @chmod($firstPath, 0600);
        @chmod($secondPath, 0600);
        config(['database.connections.service_order_lines_observer' => DB::connection()->getConfig()]);
        $observer = DB::connection('service_order_lines_observer');
        $observerId = (int) $observer->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $first = $this->startExecutionWorker($firstPath, 'exec-a', true);
        $firstId = (int) $this->waitForFile('exec-a.ready');
        $this->assertNotSame($observerId, $firstId);
        touch($this->path('exec-a.go'));
        $this->waitForFile('exec-a.held');
        $second = $this->startExecutionWorker($secondPath, 'exec-b', false);
        $secondId = (int) $this->waitForFile('exec-b.ready');
        $this->assertNotSame($firstId, $secondId);
        $this->assertNotSame($observerId, $secondId);
        touch($this->path('exec-b.go'));
        $this->waitForFile('exec-b.started');
        $this->waitForOrderLockWait($observer, $secondId, $firstId);
        touch($this->path('release'));
        $first->wait();
        $second->wait();
        $firstResult = $this->readExecutionResult($first, 'exec-a');
        $secondResult = $this->readExecutionResult($second, 'exec-b');
        DB::purge('service_order_lines_observer');

        return [$firstResult, $secondResult];
    }

    private function startExecutionWorker(string $accountPath, string $label, bool $hold): Process
    {
        $process = new Process([
            PHP_BINARY, base_path('tests/Support/mysql_service_execution_worker.php'), $this->connectionConfigFile,
            $accountPath, $this->path($label.'.ready'), $this->path($label.'.started'), $this->path($label.'.go'),
            $this->path($label.'.held'), $this->path('release'), $this->path($label.'.result'), $hold ? '1' : '0',
        ], base_path(), null, null, 45);
        $process->start();
        $this->workers[] = $process;

        return $process;
    }

    private function readExecutionResult(Process $process, string $label): array
    {
        $this->assertSame(0, $process->getExitCode(), 'Service execution concurrency worker failed.');

        return json_decode($this->waitForFile($label.'.result'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function waitForOrderLockWait($observer, int $requesting, int $blocking): void
    {
        $deadline = microtime(true) + 15;
        do {
            $wait = $observer->selectOne(
                "SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w
                 JOIN performance_schema.threads r ON r.THREAD_ID = w.REQUESTING_THREAD_ID
                 JOIN performance_schema.threads b ON b.THREAD_ID = w.BLOCKING_THREAD_ID
                 JOIN performance_schema.data_locks l ON l.ENGINE = w.ENGINE AND l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                 WHERE r.PROCESSLIST_ID = ? AND b.PROCESSLIST_ID = ? AND l.OBJECT_SCHEMA = DATABASE()
                   AND l.OBJECT_NAME = 'orders' AND l.LOCK_STATUS = 'WAITING'",
                [$requesting, $blocking]
            );
            if ((int) $wait->n > 0) {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        $this->fail('The competing service operation did not wait on the order row lock.');
    }

    private function startWorker(string $mode, string $accountsPath, string $label, string $start, string $accountIndex): Process
    {
        $process = new Process([
            PHP_BINARY,
            base_path('tests/Support/mysql_service_order_lines_worker.php'),
            $this->connectionConfigFile,
            $mode,
            $accountsPath,
            $label,
            $this->path($label.'.ready'),
            $this->path($label.'.held'),
            $this->path($label.'.started'),
            $start === '-' ? '-' : $this->path($start),
            $this->path('release'),
            $this->path($label.'.result'),
            $accountIndex,
        ], base_path(), null, null, 30);
        $process->start();
        $this->workers[] = $process;

        return $process;
    }

    private function readResult(Process $process, string $label): array
    {
        $this->assertSame(0, $process->getExitCode(), 'Service checkout worker failed.');

        return json_decode($this->waitForFile($label.'.result'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function waitForBranchLockWait($observer, int $requesting, int $blocking): void
    {
        $deadline = microtime(true) + 10;
        do {
            $wait = $observer->selectOne(
                "SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w
                 JOIN performance_schema.threads r ON r.THREAD_ID = w.REQUESTING_THREAD_ID
                 JOIN performance_schema.threads b ON b.THREAD_ID = w.BLOCKING_THREAD_ID
                 JOIN performance_schema.data_locks l ON l.ENGINE = w.ENGINE AND l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                 WHERE r.PROCESSLIST_ID = ? AND b.PROCESSLIST_ID = ? AND l.OBJECT_SCHEMA = DATABASE()
                   AND l.OBJECT_NAME = 'branches' AND l.LOCK_STATUS = 'WAITING'",
                [$requesting, $blocking]
            );
            if ((int) $wait->n > 0) {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        $this->fail('The second service checkout did not wait on the locked branch row.');
    }

    private function waitForFile(string $name): string
    {
        $path = $this->path($name);
        $deadline = microtime(true) + 20;
        while (! is_file($path) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $this->assertFileExists($path, 'A service checkout worker did not reach its synchronization point.');

        return trim((string) file_get_contents($path));
    }

    private function path(string $name): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.$name;
    }
}
