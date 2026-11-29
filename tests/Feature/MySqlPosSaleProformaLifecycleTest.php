<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\PosCashierAssignment;
use App\Models\PosCashSession;
use App\Models\PosRegister;
use App\Models\PosSaleDraft;
use App\Models\PosSaleProforma;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use App\Services\InventoryService;
use App\Services\PosCashSessionService;
use App\Services\PosSaleService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

#[Group('mysql')]
class MySqlPosSaleProformaLifecycleTest extends TestCase
{
    private const DATABASE = 'lubristore_pos_proformas_20261128_test';

    private string $directory;

    private string $connectionConfigFile;

    /** @var array<int, Process> */
    private array $workers = [];

    private ?Connection $observer = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Las validaciones de proformas InnoDB requieren MySQL.');
        }
        $this->assertSame(self::DATABASE, getenv('LARAVEL13_POS_PROFORMAS_TEST_DATABASE'));
        $this->assertSame('testing', app()->environment());
        $this->assertFalse((bool) config('app.debug'));
        $this->assertSame(self::DATABASE, config('database.connections.mysql.database'));
        $this->assertSame(self::DATABASE, DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame('INNODB', strtoupper((string) DB::selectOne('SELECT @@default_storage_engine AS engine')->engine));
        $this->assertSame('8.4.3', substr((string) DB::selectOne('SELECT VERSION() AS version')->version, 0, 5));

        Artisan::call('migrate:fresh', ['--force' => true]);
        $engine = DB::table('information_schema.tables')->where('table_schema', self::DATABASE)
            ->where('table_name', 'pos_sale_proformas')->value('ENGINE');
        $this->assertSame('INNODB', strtoupper((string) $engine));

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pos-proforma-race-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        $this->connectionConfigFile = $this->path('connection.json');
        file_put_contents($this->connectionConfigFile, json_encode(config('database.connections.mysql'), JSON_THROW_ON_ERROR), LOCK_EX);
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
        DB::purge('pos_proforma_observer');
        parent::tearDown();
    }

    public function test_proforma_migration_rolls_back_and_reapplies_only_while_empty(): void
    {
        $migration = 'database/migrations/2026_11_28_210000_create_pos_sale_proformas.php';
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $migration, '--force' => true]), Artisan::output());
        $this->assertFalse(Schema::hasTable('pos_sale_proformas'));
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $migration, '--force' => true]), Artisan::output());
        $this->assertTrue(Schema::hasTable('pos_sale_proformas'));
        $this->assertSame('INNODB', strtoupper((string) DB::table('information_schema.tables')
            ->where('table_schema', self::DATABASE)->where('table_name', 'pos_sale_proformas')->value('ENGINE')));
    }

    public function test_rollback_is_blocked_without_losing_saved_proforma_snapshot(): void
    {
        [$cashier, $session, $draft, $quote] = $this->draftFixture();
        $proforma = app(PosSaleService::class)->createProforma((int) $draft->id, $cashier, (int) $draft->version, $quote['quote_hash'], (string) Str::uuid());
        $snapshot = $proforma->snapshot;

        try {
            Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_11_28_210000_create_pos_sale_proformas.php', '--force' => true]);
            $this->fail('El rollback debía proteger las proformas existentes.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('No se puede revertir POS mientras existan proformas', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasTable('pos_sale_proformas'));
        $this->assertEquals($snapshot, PosSaleProforma::query()->findOrFail($proforma->id)->snapshot);
    }

    public function test_concurrent_generation_with_the_same_key_creates_one_proforma_and_recovers_its_result(): void
    {
        [$cashier, $session, $draft, $quote] = $this->draftFixture();
        $key = (string) Str::uuid();
        $first = $this->startWorker('hold', $draft, $cashier, $key, $quote, 'proforma-a');
        $firstIdentity = json_decode($this->waitForFile('proforma-a.ready'), true, flags: JSON_THROW_ON_ERROR);
        $second = $this->startWorker('run', $draft, $cashier, $key, $quote, 'proforma-b', 'start');
        $secondIdentity = json_decode($this->waitForFile('proforma-b.ready'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotSame($firstIdentity['connection_id'], $secondIdentity['connection_id']);
        touch($this->path('start'));
        $this->waitForFile('proforma-b.started');
        $this->waitForLockWait($this->observer(), (int) $secondIdentity['connection_id'], (int) $firstIdentity['connection_id']);
        touch($this->path('release'));
        $first->wait();
        $second->wait();
        $a = $this->workerResult($first, 'proforma-a');
        $b = $this->workerResult($second, 'proforma-b');

        $this->assertTrue($a['ok'], json_encode($a, JSON_THROW_ON_ERROR));
        $this->assertTrue($b['ok'], json_encode($b, JSON_THROW_ON_ERROR));
        $this->assertSame($a['created'], $b['created']);
        $this->assertSame($a['id'], $b['id']);
        $this->assertSame($a['reference'], $b['reference']);
        $this->assertSame(1, PosSaleProforma::query()->where('idempotency_key', $key)->count());
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('payment_transactions')->count());
        $this->assertSame(0, InventoryMovement::query()->where('type', InventoryMovement::SALE)->count());
        $this->assertSame(0, PosCashSession::query()->sole()->movements()->where('kind', 'sale')->count());
        $balance = WarehouseInventory::query()->where('product_id', $draft->items_snapshot[0]['product_id'])->sole();
        $this->assertSame(5, (int) $balance->quantity);
        $this->assertSame(0, (int) $balance->reserved_quantity);
        $this->assertSame(5, (int) Product::query()->whereKey($draft->items_snapshot[0]['product_id'])->value('stock'));
    }

    private function draftFixture(): array
    {
        $suffix = Str::lower(Str::random(8));
        $branch = Branch::query()->create(['code' => 'PFP-'.$suffix, 'name' => 'Sede Proforma QA', 'address' => 'QA', 'is_active' => true]);
        $warehouse = Warehouse::query()->create(['branch_id' => $branch->id, 'code' => 'PFP-'.$suffix, 'name' => 'Almacén Proforma QA', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $cashier = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $register = PosRegister::query()->create(['warehouse_id' => $warehouse->id, 'code' => 'PFP-'.$suffix, 'name' => 'Caja proforma', 'is_active' => true, 'created_by' => $admin->id]);
        PosCashierAssignment::query()->create(['register_id' => $register->id, 'user_id' => $cashier->id, 'assigned_by' => $admin->id, 'is_active' => true, 'assigned_at' => now()]);
        $session = app(PosCashSessionService::class)->open($register, $cashier, '0.00', (string) Str::uuid());
        $product = Product::query()->create(['name' => 'Proforma sintética áéíóú ñ '.$suffix, 'slug' => 'proforma-qa-'.$suffix, 'sku' => 'PFP-'.$suffix, 'price' => '10.00', 'stock' => 0, 'is_active' => true]);
        app(InventoryService::class)->initializeProduct($product, 5, $warehouse);
        $draft = app(PosSaleService::class)->create($session, $cashier, [
            'idempotency_key' => (string) Str::uuid(), 'items' => [['product_id' => $product->id, 'quantity' => 2]], 'buyer' => ['type' => 'occasional'],
        ]);
        $quote = app(PosSaleService::class)->show((int) $draft->id, $cashier);

        return [$cashier, $session, $draft, $quote];
    }

    private function startWorker(string $mode, PosSaleDraft $draft, User $cashier, string $key, array $quote, string $label, string $start = '-'): Process
    {
        $payloadPath = $this->path($label.'.json');
        file_put_contents($payloadPath, json_encode([
            'draft_id' => (int) $draft->id, 'cashier_id' => (int) $cashier->id,
            'version' => (int) $draft->version, 'quote_hash' => $quote['quote_hash'], 'idempotency_key' => $key,
        ], JSON_THROW_ON_ERROR), LOCK_EX);
        @chmod($payloadPath, 0600);
        $process = new Process([PHP_BINARY, base_path('tests/Support/mysql_pos_proforma_worker.php'), $this->connectionConfigFile,
            $mode, $payloadPath, $this->path($label.'.ready'), $this->path($label.'.started'),
            $start === '-' ? '-' : $this->path($start), $this->path('release'), $this->path($label.'.result')], base_path(), null, null, 40);
        $process->start();
        $this->workers[] = $process;

        return $process;
    }

    private function observer(): Connection
    {
        $config = DB::connection()->getConfig();
        config(['database.connections.pos_proforma_observer' => $config]);
        $this->observer = DB::connection('pos_proforma_observer');
        $identity = $this->observer->selectOne('SELECT CONNECTION_ID() AS id, DATABASE() AS name');
        $this->assertSame(self::DATABASE, $identity->name);
        $this->assertNotSame((int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id, (int) $identity->id);
        $this->assertSame(1, (int) $this->observer->selectOne('SELECT @@performance_schema AS enabled')->enabled);

        return $this->observer;
    }

    private function waitForLockWait(Connection $observer, int $requesting, int $blocking): void
    {
        $deadline = microtime(true) + 15;
        do {
            $wait = $observer->selectOne(
                "SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w
                 JOIN performance_schema.threads r ON r.THREAD_ID = w.REQUESTING_THREAD_ID
                 JOIN performance_schema.threads b ON b.THREAD_ID = w.BLOCKING_THREAD_ID
                 JOIN performance_schema.data_locks rl ON rl.ENGINE = w.ENGINE AND rl.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                 WHERE r.PROCESSLIST_ID = ? AND b.PROCESSLIST_ID = ? AND rl.OBJECT_SCHEMA = DATABASE()
                   AND rl.OBJECT_NAME = 'pos_registers' AND rl.LOCK_STATUS = 'WAITING'",
                [$requesting, $blocking],
            );
            if ((int) $wait->n > 0) {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        $this->fail('No se observó espera real de lock InnoDB en pos_registers.');
    }

    private function workerResult(Process $process, string $label): array
    {
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return json_decode($this->waitForFile($label.'.result'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function waitForFile(string $name): string
    {
        $path = $this->path($name);
        $deadline = microtime(true) + 30;
        while (! is_file($path) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $this->assertFileExists($path, 'El worker de proformas no alcanzó su barrera.');

        return trim((string) file_get_contents($path));
    }

    private function path(string $name): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.$name;
    }
}
