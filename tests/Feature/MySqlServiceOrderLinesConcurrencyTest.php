<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CatalogService;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
