<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CatalogService;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderServiceExecutionEvent;
use App\Models\PaymentTransaction;
use App\Models\PosCashierAssignment;
use App\Models\PosCashMovement;
use App\Models\PosRegister;
use App\Models\PosSaleDraft;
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
class MySqlPosCashSalesConcurrencyTest extends TestCase
{
    private const DATABASE = 'lubristore_pos_services_20261202_test';

    private string $directory;

    private string $connectionConfigFile;

    /** @var array<int, Process> */
    private array $workers = [];

    private ?Connection $observer = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Las carreras POS requieren MySQL/InnoDB.');
        }
        $this->assertSame(self::DATABASE, getenv('LARAVEL13_POS_CASH_SALES_TEST_DATABASE'));
        $this->assertSame('testing', app()->environment());
        $this->assertFalse((bool) config('app.debug'));
        $this->assertSame(self::DATABASE, config('database.connections.mysql.database'));
        $this->assertSame(self::DATABASE, DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->assertSame('INNODB', strtoupper((string) DB::selectOne('SELECT @@default_storage_engine AS engine')->engine));
        $this->assertSame('8.4.3', substr((string) DB::selectOne('SELECT VERSION() AS version')->version, 0, 5));
        Artisan::call('migrate:fresh', ['--force' => true]);
        $engines = DB::table('information_schema.tables')->where('table_schema', self::DATABASE)
            ->whereIn('table_name', ['pos_registers', 'pos_cash_sessions', 'pos_sale_drafts', 'warehouse_inventories', 'orders'])
            ->pluck('ENGINE')->map(fn ($engine) => strtoupper((string) $engine))->sort()->values()->all();
        $this->assertSame(['INNODB', 'INNODB', 'INNODB', 'INNODB', 'INNODB'], $engines);

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pos-sale-race-'.bin2hex(random_bytes(8));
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
        DB::purge('pos_sale_race_observer');
        parent::tearDown();
    }

    public function test_concurrent_confirmations_of_the_same_draft_charge_once_and_recover_the_same_order(): void
    {
        [$warehouse, $product] = $this->warehouseAndProduct(2);
        [$cashier, $register, $session, $draft, $confirmation] = $this->saleFixture($warehouse, $product, '20.00');
        $first = $this->startWorker('confirm', 'hold', $register->id, $session->id, $draft->id, $cashier->id, $warehouse->id, [$product->id], $confirmation, 'same-a');
        $firstIdentity = json_decode($this->waitForFile('same-a.ready'), true, flags: JSON_THROW_ON_ERROR);
        $second = $this->startWorker('confirm', 'run', $register->id, $session->id, $draft->id, $cashier->id, $warehouse->id, [$product->id], $confirmation, 'same-b', 'start');
        $secondIdentity = json_decode($this->waitForFile('same-b.ready'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotSame($firstIdentity['connection_id'], $secondIdentity['connection_id']);
        touch($this->path('start'));
        $this->waitForFile('same-b.started');
        $this->waitForLockWait($this->observer(), $secondIdentity['connection_id'], $firstIdentity['connection_id'], 'pos_registers');
        touch($this->path('release'));
        $first->wait();
        $second->wait();
        $a = $this->workerResult($first, 'same-a');
        $b = $this->workerResult($second, 'same-b');

        $this->assertTrue($a['ok']);
        $this->assertTrue($b['ok']);
        $this->assertSame($a['order_id'], $b['order_id'], json_encode([$a, $b], JSON_THROW_ON_ERROR));
        $this->assertFalse($a['recovered']);
        $this->assertTrue($b['recovered']);
        $this->assertSame(1, Order::query()->where('sales_channel', 'pos')->count());
        $this->assertSame(1, PaymentTransaction::query()->where('transaction_type', 'payment')->count());
        $this->assertSame(1, PosCashMovement::query()->where('kind', 'sale')->count());
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'pos_sale')->count());
    }

    public function test_concurrent_confirmations_of_a_service_only_sale_charge_once_without_inventory_effects(): void
    {
        [$warehouse, $product] = $this->warehouseAndProduct(2);
        $stockBefore = (int) $product->fresh()->stock;
        $balance = WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->firstOrFail();
        $physicalBefore = (int) $balance->quantity;
        $reservedBefore = (int) $balance->reserved_quantity;
        $serviceCode = 'MYSQL-POS-SVC-'.Str::upper(Str::random(8));
        $service = CatalogService::query()->create([
            'code' => $serviceCode,
            'normalized_code' => $serviceCode,
            'name' => 'Servicio de carrera QA', 'price' => '35.00', 'currency' => 'PEN', 'is_active' => true,
        ]);
        [$cashier, $register, $session, $draft, $confirmation] = $this->saleFixture(
            $warehouse,
            $product,
            '35.00',
            additionalItems: [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
            productOnly: false,
        );
        $first = $this->startWorker('confirm', 'hold', $register->id, $session->id, $draft->id, $cashier->id, $warehouse->id, [], $confirmation, 'service-a');
        $firstIdentity = json_decode($this->waitForFile('service-a.ready'), true, flags: JSON_THROW_ON_ERROR);
        $second = $this->startWorker('confirm', 'run', $register->id, $session->id, $draft->id, $cashier->id, $warehouse->id, [], $confirmation, 'service-b', 'start');
        $secondIdentity = json_decode($this->waitForFile('service-b.ready'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotSame($firstIdentity['connection_id'], $secondIdentity['connection_id']);
        touch($this->path('start'));
        $this->waitForFile('service-b.started');
        $this->waitForLockWait($this->observer(), $secondIdentity['connection_id'], $firstIdentity['connection_id'], 'pos_registers');
        touch($this->path('release'));
        $first->wait();
        $second->wait();
        $a = $this->workerResult($first, 'service-a');
        $b = $this->workerResult($second, 'service-b');

        $this->assertTrue($a['ok']);
        $this->assertTrue($b['ok']);
        $this->assertSame($a['order_id'], $b['order_id']);
        $this->assertFalse($a['recovered']);
        $this->assertTrue($b['recovered']);
        $order = Order::query()->findOrFail($a['order_id']);
        $serviceLine = OrderItem::query()->where('order_id', $order->id)->where('line_type', 'service')->sole();
        $this->assertSame('service', $serviceLine->line_type);
        $this->assertDatabaseHas('order_service_execution_events', [
            'order_item_id' => $serviceLine->id,
            'to_status' => OrderServiceExecutionEvent::NOT_STARTED,
            'event_type' => 'registered_at_checkout',
        ]);
        $this->assertSame(1, Order::query()->where('sales_channel', 'pos')->count());
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $order->id)->where('transaction_type', 'payment')->count());
        $this->assertSame(1, PosCashMovement::query()->where('order_id', $order->id)->where('kind', 'sale')->count());
        $this->assertSame(0, InventoryMovement::query()->where('reference_type', 'pos_sale')->count());
        $this->assertSame($stockBefore, (int) $product->fresh()->stock);
        $this->assertSame($physicalBefore, (int) $balance->fresh()->quantity);
        $this->assertSame($reservedBefore, (int) $balance->fresh()->reserved_quantity);
    }

    public function test_two_pos_registers_compete_for_the_last_unreserved_unit(): void
    {
        [$warehouse, $product] = $this->warehouseAndProduct(1);
        [$cashierA, $registerA, $sessionA, $draftA, $confirmA] = $this->saleFixture($warehouse, $product, '10.00');
        [$cashierB, $registerB, $sessionB, $draftB, $confirmB] = $this->saleFixture($warehouse, $product, '10.00');
        $first = $this->startWorker('confirm', 'hold', $registerA->id, $sessionA->id, $draftA->id, $cashierA->id, $warehouse->id, [$product->id], $confirmA, 'stock-a');
        $firstIdentity = json_decode($this->waitForFile('stock-a.ready'), true, flags: JSON_THROW_ON_ERROR);
        $second = $this->startWorker('confirm', 'run', $registerB->id, $sessionB->id, $draftB->id, $cashierB->id, $warehouse->id, [$product->id], $confirmB, 'stock-b', 'start');
        $secondIdentity = json_decode($this->waitForFile('stock-b.ready'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotSame($firstIdentity['connection_id'], $secondIdentity['connection_id']);
        touch($this->path('start'));
        $this->waitForFile('stock-b.started');
        $this->waitForLockWait($this->observer(), $secondIdentity['connection_id'], $firstIdentity['connection_id'], 'branches', $this->path('stock-b.result'));
        touch($this->path('release'));
        $first->wait();
        $second->wait();
        $a = $this->workerResult($first, 'stock-a');
        $b = $this->workerResult($second, 'stock-b');

        $this->assertTrue($a['ok']);
        $this->assertFalse($b['ok']);
        $this->assertSame(422, $b['http_status']);
        $this->assertSame(1, Order::query()->where('sales_channel', 'pos')->count());
        $this->assertSame(1, PaymentTransaction::query()->where('transaction_type', 'payment')->count());
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'pos_sale')->count());
        $this->assertSame(0, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertSame(0, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('reserved_quantity'));
        $this->assertSame(0, (int) $product->fresh()->stock);
    }

    public function test_pos_sale_competes_with_web_checkout_for_last_unit_and_reservation_is_not_created_twice(): void
    {
        $warehouse = Warehouse::query()->where('is_default', true)->sole();
        $branch = Branch::query()->findOrFail($warehouse->branch_id);
        $branch->update(['is_active' => true, 'allows_pickup' => true, 'serves_public' => true]);
        $warehouse->update(['is_active' => true]);
        $product = $this->productWithStock($warehouse, 1);
        $service = $this->createService('Mixed checkout race service');
        [$cashier, $register, $session, $draft, $confirmation] = $this->saleFixture($warehouse, $product, '25.00', additionalItems: [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]]);
        $customer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $checkout = [
            'user_id' => (int) $customer->id,
            'payload' => ['checkout_token' => (string) Str::uuid(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id,
                'payment_method' => 'transferencia', 'items' => [['product_id' => $product->id, 'quantity' => 1]]],
        ];
        file_put_contents($this->path('checkout.json'), json_encode($checkout, JSON_THROW_ON_ERROR), LOCK_EX);
        @chmod($this->path('checkout.json'), 0600);
        $first = $this->startWorker('confirm', 'hold', $register->id, $session->id, $draft->id, $cashier->id, $warehouse->id, [$product->id], $confirmation, 'pos-a');
        $firstIdentity = json_decode($this->waitForFile('pos-a.ready'), true, flags: JSON_THROW_ON_ERROR);
        $second = $this->startCheckoutWorker($product->id, 'checkout-b', 'start');
        $secondIdentity = (int) $this->waitForFile('checkout-b.ready');
        $this->assertNotSame($firstIdentity['connection_id'], $secondIdentity);
        touch($this->path('start'));
        $this->waitForFile('checkout-b.started');
        $this->waitForLockWait($this->observer(), $secondIdentity, $firstIdentity['connection_id'], 'branches', $this->path('checkout-b.result'));
        touch($this->path('release'));
        $first->wait();
        $second->wait();
        $pos = $this->workerResult($first, 'pos-a');
        $web = json_decode($this->waitForFile('checkout-b.result'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($pos['ok']);
        $this->assertSame(422, $web['status'], json_encode($web, JSON_THROW_ON_ERROR));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame('pos', Order::query()->sole()->sales_channel);
        $order = Order::query()->sole();
        $this->assertSame(2, OrderItem::query()->where('order_id', $order->id)->count());
        $serviceLine = OrderItem::query()->where('order_id', $order->id)->where('line_type', 'service')->sole();
        $this->assertDatabaseHas('order_service_execution_events', ['order_item_id' => $serviceLine->id, 'to_status' => OrderServiceExecutionEvent::NOT_STARTED]);
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $order->id)->count());
        $this->assertSame(1, PosCashMovement::query()->where('order_id', $order->id)->where('kind', 'sale')->count());
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'pos_sale')->where('reference_id', (string) $order->id)->count());
        $this->assertSame(0, DB::table('inventory_reservations')->count());
        $this->assertSame(0, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertSame(0, (int) WarehouseInventory::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('reserved_quantity'));
    }

    public function test_pos_sale_and_close_serialize_and_close_counts_the_committed_sale(): void
    {
        [$warehouse, $product] = $this->warehouseAndProduct(2);
        $service = $this->createService('Mixed sale close race service');
        [$cashier, $register, $session, $draft, $confirmation] = $this->saleFixture(
            $warehouse,
            $product,
            '25.00',
            '10.00',
            [['line_type' => 'service', 'service_id' => $service->id, 'quantity' => 1]],
        );
        $sale = $this->startWorker('confirm', 'hold', $register->id, $session->id, $draft->id, $cashier->id, $warehouse->id, [$product->id], $confirmation, 'sale-a');
        $saleIdentity = json_decode($this->waitForFile('sale-a.ready'), true, flags: JSON_THROW_ON_ERROR);
        $closePayload = ['counted_cash' => '35.00', 'closing_reason' => null, 'idempotency_key' => (string) Str::uuid()];
        $close = $this->startWorker('close', 'run', $register->id, $session->id, 0, $cashier->id, $warehouse->id, [], $closePayload, 'close-b', 'start');
        $closeIdentity = json_decode($this->waitForFile('close-b.ready'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotSame($saleIdentity['connection_id'], $closeIdentity['connection_id']);
        touch($this->path('start'));
        $this->waitForFile('close-b.started');
        $this->waitForLockWait($this->observer(), $closeIdentity['connection_id'], $saleIdentity['connection_id'], 'pos_registers');
        touch($this->path('release'));
        $sale->wait();
        $close->wait();
        $saleResult = $this->workerResult($sale, 'sale-a');
        $closeResult = json_decode($this->waitForFile('close-b.result'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($saleResult['ok']);
        $this->assertTrue($closeResult['ok'], json_encode($closeResult, JSON_THROW_ON_ERROR));
        $this->assertSame('closed', $closeResult['session_status']);
        $this->assertSame('35.00', $closeResult['expected_cash']);
        $this->assertSame('sale', PosCashMovement::query()->where('session_id', $session->id)->where('kind', 'sale')->sole()->kind);
        $this->assertSame(PosSaleDraft::CONFIRMED, $draft->fresh()->status);
        $order = Order::query()->where('sales_channel', 'pos')->sole();
        $this->assertSame(2, OrderItem::query()->where('order_id', $order->id)->count());
        $serviceLine = OrderItem::query()->where('order_id', $order->id)->where('line_type', 'service')->sole();
        $this->assertDatabaseHas('order_service_execution_events', ['order_item_id' => $serviceLine->id, 'to_status' => OrderServiceExecutionEvent::NOT_STARTED]);
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $order->id)->count());
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'pos_sale')->where('reference_id', (string) $order->id)->count());

        $recovery = $this->startWorker('confirm', 'run', $register->id, $session->id, $draft->id, $cashier->id, $warehouse->id, [$product->id], $confirmation, 'closed-recovery');
        $recovered = $this->workerResult($recovery, 'closed-recovery');
        $this->assertTrue($recovered['ok']);
        $this->assertTrue($recovered['recovered']);
        $this->assertSame($order->id, $recovered['order_id']);
        $this->assertSame(1, Order::query()->where('sales_channel', 'pos')->count());
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $order->id)->count());
        $this->assertSame(1, PosCashMovement::query()->where('order_id', $order->id)->where('kind', 'sale')->count());
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'pos_sale')->where('reference_id', (string) $order->id)->count());
    }

    public function test_pos_sale_migration_rollback_and_reapply_preserve_existing_order_lines(): void
    {
        $buyer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $order = Order::query()->create([
            'user_id' => $buyer->id, 'status' => 'pending', 'subtotal' => '27.00', 'total' => '30.00',
            'shipping_amount' => '3.00', 'shipping_info' => ['synthetic' => true], 'payment_method' => 'transferencia',
            'payment_status' => 'pending', 'delivery_type' => 'delivery', 'tracking_status' => 'pending',
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id, 'product_id' => null, 'product_name' => 'Histórico QA', 'quantity' => 3,
            'price' => '9.00', 'regular_price' => '9.00', 'subtotal' => '27.00',
        ]);
        $migration = 'database/migrations/2026_11_28_080000_create_pos_sale_drafts.php';
        $proformaMigration = 'database/migrations/2026_11_28_210000_create_pos_sale_proformas.php';

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $proformaMigration, '--force' => true]), Artisan::output());
        $this->assertFalse(Schema::hasTable('pos_sale_proformas'));
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $migration, '--force' => true]), Artisan::output());
        $this->assertFalse(Schema::hasTable('pos_sale_drafts'));
        $this->assertFalse(Schema::hasColumn('order_items', 'product_sku_snapshot'));
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'total' => '30.00']);
        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'product_name' => 'Histórico QA', 'quantity' => 3, 'subtotal' => '27.00']);

        $this->assertSame(0, Artisan::call('migrate', ['--path' => $migration, '--force' => true]), Artisan::output());
        $this->assertTrue(Schema::hasTable('pos_sale_drafts'));
        $this->assertTrue(Schema::hasColumn('order_items', 'product_sku_snapshot'));
        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'product_name' => 'Histórico QA', 'quantity' => 3, 'subtotal' => '27.00']);
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $proformaMigration, '--force' => true]), Artisan::output());
        $this->assertTrue(Schema::hasTable('pos_sale_proformas'));
    }

    private function warehouseAndProduct(int $quantity): array
    {
        $suffix = Str::lower(Str::random(8));
        $branch = Branch::query()->create(['code' => 'PSS-'.$suffix, 'name' => 'POS concurrency', 'address' => 'QA', 'is_active' => true, 'allows_pickup' => true, 'serves_public' => true]);
        $warehouse = Warehouse::query()->create(['branch_id' => $branch->id, 'code' => 'PSS-'.$suffix, 'name' => 'POS concurrency', 'is_active' => true]);

        return [$warehouse, $this->productWithStock($warehouse, $quantity)];
    }

    private function productWithStock(Warehouse $warehouse, int $quantity): Product
    {
        $suffix = Str::lower(Str::random(8));
        $product = Product::query()->create(['name' => 'Synthetic POS '.$suffix, 'slug' => 'synthetic-pos-'.$suffix, 'sku' => 'PSS-'.$suffix, 'price' => '10.00', 'stock' => 0, 'is_active' => true]);
        app(InventoryService::class)->initializeProduct($product, $quantity, $warehouse);

        return $product->fresh();
    }

    private function saleFixture(Warehouse $warehouse, Product $product, string $cashReceived, string $openingCash = '0.00', array $additionalItems = [], bool $productOnly = true): array
    {
        $suffix = Str::lower(Str::random(8));
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $cashier = User::factory()->create(['role' => 'treasury', 'is_active' => true]);
        $register = PosRegister::query()->create(['warehouse_id' => $warehouse->id, 'code' => 'PSS-'.$suffix, 'name' => 'Caja de carrera', 'is_active' => true, 'created_by' => $admin->id]);
        PosCashierAssignment::query()->create(['register_id' => $register->id, 'user_id' => $cashier->id, 'assigned_by' => $admin->id, 'is_active' => true, 'assigned_at' => now()]);
        $session = app(PosCashSessionService::class)->open($register, $cashier, $openingCash, (string) Str::uuid());
        $draft = app(PosSaleService::class)->create($session, $cashier, [
            'idempotency_key' => (string) Str::uuid(), 'items' => array_merge($productOnly ? [['product_id' => $product->id, 'quantity' => 1]] : [], $additionalItems),
            'buyer' => ['type' => 'occasional'],
        ]);
        $quote = app(PosSaleService::class)->show((int) $draft->id, $cashier);
        $confirm = ['version' => (int) $draft->version, 'accepted_quote_hash' => $quote['quote_hash'], 'cash_received' => $cashReceived, 'idempotency_key' => (string) Str::uuid()];

        return [$cashier, $register, $session, $draft, $confirm];
    }

    private function createService(string $name): CatalogService
    {
        $code = 'MYSQL-POS-SVC-'.Str::upper(Str::random(8));

        return CatalogService::query()->create([
            'code' => $code,
            'normalized_code' => $code,
            'name' => $name,
            'price' => '15.00',
            'currency' => 'PEN',
            'is_active' => true,
        ]);
    }

    private function startWorker(string $action, string $mode, int $registerId, int $sessionId, int $draftId, int $cashierId, int $warehouseId, array $productIds, array $payload, string $label, string $start = '-'): Process
    {
        $payloadPath = $this->path($label.'.json');
        file_put_contents($payloadPath, json_encode(['warehouse_id' => $warehouseId, 'product_ids' => $productIds, 'confirmation' => $payload] + $payload, JSON_THROW_ON_ERROR), LOCK_EX);
        @chmod($payloadPath, 0600);
        $process = new Process([PHP_BINARY, base_path('tests/Support/mysql_pos_sale_worker.php'), $this->connectionConfigFile,
            $action, $mode, (string) $registerId, (string) $sessionId, (string) $draftId, (string) $cashierId, $payloadPath,
            $this->path($label.'.ready'), $this->path($label.'.started'), $start === '-' ? '-' : $this->path($start), $this->path('release'), $this->path($label.'.result')], base_path(), null, null, 40);
        $process->start();
        $this->workers[] = $process;

        return $process;
    }

    private function startCheckoutWorker(int $productId, string $label, string $start): Process
    {
        $process = new Process([PHP_BINARY, base_path('tests/Support/mysql_pos_checkout_worker.php'), $this->connectionConfigFile,
            $this->path('checkout.json'), (string) $productId, $this->path($label.'.ready'), $this->path($label.'.started'),
            $this->path($start), $this->path($label.'.result')], base_path(), null, null, 40);
        $process->start();
        $this->workers[] = $process;

        return $process;
    }

    private function observer(): Connection
    {
        $config = DB::connection()->getConfig();
        config(['database.connections.pos_sale_race_observer' => $config]);
        $this->observer = DB::connection('pos_sale_race_observer');
        $identity = $this->observer->selectOne('SELECT CONNECTION_ID() AS id, DATABASE() AS name');
        $this->assertSame(self::DATABASE, $identity->name);
        $this->assertNotSame((int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id, (int) $identity->id);
        $this->assertSame(1, (int) $this->observer->selectOne('SELECT @@performance_schema AS enabled')->enabled);

        return $this->observer;
    }

    private function waitForLockWait(Connection $observer, int $requesting, int $blocking, string $table, ?string $earlyResultPath = null): void
    {
        $deadline = microtime(true) + 15;
        do {
            if ($earlyResultPath !== null && is_file($earlyResultPath)) {
                $this->fail('La operación competidora terminó antes de esperar por '.$table.': '.file_get_contents($earlyResultPath));
            }
            $wait = $observer->selectOne(
                "SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w
                 JOIN performance_schema.threads r ON r.THREAD_ID = w.REQUESTING_THREAD_ID
                 JOIN performance_schema.threads b ON b.THREAD_ID = w.BLOCKING_THREAD_ID
                 JOIN performance_schema.data_locks rl ON rl.ENGINE = w.ENGINE AND rl.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                 WHERE r.PROCESSLIST_ID = ? AND b.PROCESSLIST_ID = ? AND rl.OBJECT_SCHEMA = DATABASE()
                   AND rl.OBJECT_NAME = ? AND rl.LOCK_STATUS = 'WAITING'",
                [$requesting, $blocking, $table],
            );
            if ((int) $wait->n > 0) {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        $this->fail('No se observó solapamiento real de locks InnoDB en '.$table.'.');
    }

    private function workerResult(Process $process, string $label): array
    {
        $process->wait();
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
        $this->assertFileExists($path, 'El worker de concurrencia POS no alcanzó su barrera.');

        return trim((string) file_get_contents($path));
    }

    private function path(string $name): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.$name;
    }
}
