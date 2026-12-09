<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use App\Services\InventoryReservationExpirationService;
use App\Services\InventoryService;
use App\Services\OrderFulfillmentService;
use App\Services\OrderPickingPackingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('mysql')]
class MySqlWebPickupPaymentConcurrencyTest extends TestCase
{
    public static function races(): array
    {
        return [
            'double pickup' => ['pickup', 'pickup', true],
            'pickup before cancel' => ['pickup', 'cancel', true],
            'cancel before pickup' => ['cancel', 'pickup', true],
            'pickup before expiry consumed' => ['pickup', 'expire', true],
            'expiry before pickup consumed' => ['expire', 'pickup', true],
            'pickup before expiry active overdue' => ['pickup', 'expire', false],
            'expiry before pickup active overdue' => ['expire', 'pickup', false],
        ];
    }

    #[DataProvider('races')]
    public function test_serialized_pickup_outcomes(string $first, string $second, bool $ready): void
    {
        if (DB::getDriverName() !== 'mysql' || ! getenv('WEB_PICKUP_MYSQL_DATABASE')) {
            $this->markTestSkipped('Requires dedicated MySQL QA configuration.');
        }
        $target = DB::selectOne('SELECT DATABASE() AS db, VERSION() AS version, @@default_storage_engine AS engine');
        $this->assertSame(getenv('WEB_PICKUP_MYSQL_DATABASE'), $target->db);
        $this->assertMatchesRegularExpression('/^lubristore_pickup_[a-z0-9_]+_test$/', $target->db);
        $this->assertSame('innodb', strtolower($target->engine));
        foreach (['orders', 'order_items', 'payment_transactions', 'inventory_reservations', 'inventory_movements', 'warehouse_inventories', 'products', 'order_fulfillment_histories', 'order_handling_processes', 'order_handling_items'] as $table) {
            $this->assertSame('InnoDB', DB::table('information_schema.tables')->where('table_schema', $target->db)->where('table_name', $table)->value('engine'), $table);
        }
        Http::preventStrayRequests();
        [$order, $actor, $product, $warehouse] = $this->fixture($ready);
        $beforeHistory = $order->fulfillmentHistory()->count();
        $config = config('database.connections.mysql');
        $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => $config['host'], 'DB_PORT' => (string) $config['port'], 'DB_DATABASE' => $target->db, 'DB_USERNAME' => $config['username'], 'DB_PASSWORD' => $config['password'], 'WEB_PICKUP_MYSQL_DATABASE' => $target->db, 'ELECTRONIC_INVOICING_LOCAL_ONLY' => 'true', 'SUNAT_BETA_RECEIPT_SUMMARY_ENABLED' => 'false']);
        DB::beginTransaction();
        $process = null;
        try {
            Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $command = [PHP_BINARY];
            if (php_ini_loaded_file()) {
                array_push($command, '-c', php_ini_loaded_file());
            }
            array_push($command, base_path('tests/Support/mysql_pickup_worker.php'), (string) $order->id, (string) $actor->id, $second);
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(), $env);
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 20);
            $hello = json_decode(fgets($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
            $this->assertNotSame((int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id, (int) $hello['connection_id']);
            $deadline = microtime(true) + 15;
            do {
                $wait = DB::selectOne('SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w JOIN performance_schema.threads t ON t.THREAD_ID = w.REQUESTING_THREAD_ID JOIN performance_schema.threads b ON b.THREAD_ID = w.BLOCKING_THREAD_ID WHERE t.PROCESSLIST_ID = ? AND b.PROCESSLIST_ID = CONNECTION_ID()', [$hello['connection_id']]);
                if ($wait->n > 0) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            $this->assertGreaterThan(0, (int) $wait->n, 'Independent worker must actually wait on our order lock.');
            $firstResult = $this->act($first, $order, $actor);
            DB::commit();
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $process = null;
            $this->assertSame('', $error);
            $this->assertSame(0, $exit);
            $secondResult = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        $cancelled = $ready && $first === 'cancel';
        $paid = $ready && ! $cancelled;
        $this->assertSame($ready ? 200 : ($first === 'pickup' ? 422 : 200), $firstResult['status']);
        $expectedSecond = ! $ready ? ($second === 'pickup' ? 422 : 200) : ($second === 'expire' || $first === 'expire' ? 200 : 422);
        $this->assertSame($expectedSecond, $secondResult['status']);
        if (in_array('expire', [$first, $second], true)) {
            $this->assertFalse(($first === 'expire' ? $firstResult : $secondResult)['processed']);
        }
        $order->refresh();
        $this->assertSame($paid ? 'approved' : 'pending', $order->payment_status);
        $this->assertSame($paid ? 'delivered' : ($cancelled ? 'canceled' : 'reserved'), $order->fulfillment_status);
        $this->assertSame($paid, $order->paid_at !== null);
        $this->assertSame($paid, $order->picked_up_at !== null);
        $this->assertSame($paid ? 1 : 0, PaymentTransaction::where('order_id', $order->id)->count());
        $this->assertSame($paid ? 1 : 0, PaymentTransaction::where('order_id', $order->id)->where('status', 'approved')->whereNotNull('approved_scope_key')->where('amount', '20.00')->count());
        $balance = WarehouseInventory::where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->firstOrFail();
        $this->assertSame($ready && ! $cancelled ? 3 : 5, (int) $balance->quantity);
        $this->assertSame($ready ? 0 : 2, (int) $balance->reserved_quantity);
        $this->assertSame((int) $balance->quantity, (int) $product->fresh()->stock);
        $this->assertSame($ready ? 'consumed' : 'active', InventoryReservation::where('order_id', $order->id)->sole()->status);
        $this->assertSame($ready ? 1 : 0, InventoryMovement::where('product_id', $product->id)->where('type', InventoryMovement::SALE)->count());
        $this->assertSame(1 + ($ready ? 1 : 0) + ($cancelled ? 1 : 0), InventoryMovement::where('product_id', $product->id)->count());
        $this->assertSame($beforeHistory + ($ready ? 1 : 0), $order->fulfillmentHistory()->count());
        $state = [$order->getAttributes(), $balance->getAttributes(), InventoryMovement::where('product_id', $product->id)->count(), PaymentTransaction::where('order_id', $order->id)->count(), $order->fulfillmentHistory()->count()];
        $retry = $this->act('pickup', $order, $actor);
        $this->assertSame(422, $retry['status']);
        if ($cancelled) {
            $this->assertSame(200, $this->act('cancel', $order, $actor)['status']);
        }
        $this->assertFalse($this->act('expire', $order, $actor)['processed']);
        $this->assertSame($state, [$order->fresh()->getAttributes(), $balance->fresh()->getAttributes(), InventoryMovement::where('product_id', $product->id)->count(), PaymentTransaction::where('order_id', $order->id)->count(), $order->fulfillmentHistory()->count()]);
    }

    private function act(string $action, Order $order, User $actor): array
    {
        try {
            $result = match ($action) {
                'pickup' => app(OrderFulfillmentService::class)->markAsPickedUp($order, $actor, null, true, 'cash'),
                'cancel' => app(OrderFulfillmentService::class)->cancelFulfillment($order, $actor, 'QA concurrent cancellation'),
                'expire' => app(InventoryReservationExpirationService::class)->expireOrder($order->id),
            };

            return ['status' => 200, 'processed' => $result['processed'] ?? null];
        } catch (ValidationException $e) {
            return ['status' => 422];
        }
    }

    private function fixture(bool $ready): array
    {
        $suffix = bin2hex(random_bytes(5));
        $actor = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $branch = Branch::create(['code' => 'QA'.$suffix, 'name' => 'QA pickup', 'address' => 'QA', 'is_active' => true, 'allows_pickup' => true, 'serves_public' => true]);
        $warehouse = Warehouse::create(['branch_id' => $branch->id, 'code' => 'QA'.$suffix, 'name' => 'QA warehouse', 'is_active' => true, 'is_default' => false]);
        $product = Product::create(['name' => 'QA pickup', 'slug' => 'qa-'.$suffix, 'sku' => 'QA'.$suffix, 'price' => '10.00', 'is_active' => true]);
        app(InventoryService::class)->initializeProduct($product, 5, $warehouse, $actor);
        $order = Order::create(['user_id' => User::factory()->create()->id, 'status' => 'pending', 'total' => '20.00', 'shipping_info' => [], 'payment_method' => 'pago_en_sede', 'payment_status' => 'pending', 'reserved_until' => now()->addHour(), 'delivery_type' => 'pickup', 'pickup_branch_id' => $branch->id, 'fulfillment_status' => 'reserved', 'tracking_status' => 'pending']);
        $item = $order->items()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => 2, 'price' => '10.00', 'subtotal' => '20.00']);
        app(InventoryService::class)->reserveForOrder($item, now()->addHour());
        if ($ready) {
            $fulfillment = app(OrderFulfillmentService::class);
            $handling = app(OrderPickingPackingService::class);
            $fulfillment->startPreparation($order, $actor);
            $handling->startPicking($order, $actor);
            $handling->updatePickedQuantity($order, $item, 2, $actor);
            $handling->completePicking($order, $actor);
            $handling->startPacking($order, $actor);
            $handling->updatePackedQuantity($order, $item, 2, $actor);
            $handling->completePacking($order, $actor);
            $fulfillment->markAsReady($order, $actor);
        }
        // Exercise elapsed deadlines without inventing an active reservation for a ready order.
        $order->refresh()->update(['reserved_until' => now()->subMinute()]);
        $order->reservations()->update(['expires_at' => now()->subMinute()]);

        return [$order->refresh(), $actor, $product, $warehouse];
    }
}
