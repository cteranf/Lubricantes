<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InventoryMovement;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use App\Services\InventoryService;
use App\Support\HostingerLocalOnlyQaSeederGuard;
use Database\Seeders\HostingerLocalOnlyQaSeeder;
use Database\Seeders\Support\HostingerLocalOnlyQaSeedPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

class HostingerLocalOnlyQaSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_guard_accepts_only_the_exact_staging_local_only_mysql_qa_target(): void
    {
        $guard = app(HostingerLocalOnlyQaSeederGuard::class);
        $guard->assertEnvironment('staging', true);
        $guard->assertDatabase('mysql', HostingerLocalOnlyQaSeederGuard::AUTHORIZED_DATABASE, 'InnoDB');

        try {
            $guard->assertEnvironment('production', true);
            $this->fail('Production must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('APP_ENV', $exception->getMessage());
        }

        try {
            $guard->assertEnvironment('staging', false);
            $this->fail('The disabled local-only switch must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('LOCAL_ONLY', $exception->getMessage());
        }

        foreach (['lubricantes', 'lubristore_remote_payments_test', 'u387317232_qa_lubricantes_copy'] as $database) {
            try {
                $guard->assertDatabase('mysql', $database, 'InnoDB');
                $this->fail("Unauthorized database {$database} must be rejected.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('no coincide exactamente', $exception->getMessage());
            }
        }

        try {
            $guard->assertDatabase('mysql', HostingerLocalOnlyQaSeederGuard::AUTHORIZED_DATABASE, 'MyISAM');
            $this->fail('A non-InnoDB engine must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('InnoDB', $exception->getMessage());
        }
    }

    public function test_artisan_seeder_rejects_production_before_any_write(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['electronic_invoicing.local_only' => true]);

        try {
            app(HostingerLocalOnlyQaSeeder::class)->run();
            $this->fail('The explicit Hostinger seeder must reject APP_ENV=production.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('APP_ENV', $exception->getMessage());
        }

        $this->assertDatabaseMissing('categories', ['slug' => HostingerLocalOnlyQaSeedPlan::CATEGORY_SLUG]);
        $this->assertDatabaseMissing('brands', ['slug' => HostingerLocalOnlyQaSeedPlan::BRAND_SLUG]);
        $this->assertDatabaseMissing('products', ['sku' => HostingerLocalOnlyQaSeedPlan::PRODUCT_SKU]);
        $this->assertDatabaseMissing('branches', ['code' => HostingerLocalOnlyQaSeedPlan::BRANCH_CODE]);
        $this->assertDatabaseMissing('warehouses', ['code' => HostingerLocalOnlyQaSeedPlan::WAREHOUSE_CODE]);
    }

    public function test_seed_plan_is_repeatable_without_duplicating_stock_or_movements(): void
    {
        $plan = app(HostingerLocalOnlyQaSeedPlan::class);

        $first = $plan->run();
        $second = $plan->run();

        $product = $first['product']->fresh();
        $balance = WarehouseInventory::query()->where('product_id', $product->id)->where('warehouse_id', $first['warehouse']->id)->firstOrFail();

        $this->assertSame($product->id, $second['product']->id);
        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame('118.00', number_format((float) $product->price, 2, '.', ''));
        $this->assertSame('10', $product->tax_affectation);
        $this->assertSame(1, (int) $product->is_active);
        $this->assertSame(10, (int) $product->stock);
        $this->assertSame(10, (int) $balance->quantity);
        $this->assertSame(0, (int) $balance->reserved_quantity);
        $this->assertSame(1, InventoryMovement::query()->where('product_id', $product->id)->count());
        $this->assertSame(1, Category::query()->where('slug', HostingerLocalOnlyQaSeedPlan::CATEGORY_SLUG)->count());
        $this->assertSame(1, Brand::query()->where('slug', HostingerLocalOnlyQaSeedPlan::BRAND_SLUG)->count());
        $this->assertSame(1, Branch::query()->where('code', HostingerLocalOnlyQaSeedPlan::BRANCH_CODE)->count());
        $this->assertSame(1, Warehouse::query()->where('code', HostingerLocalOnlyQaSeedPlan::WAREHOUSE_CODE)->count());
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('pos_registers', 0);
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertDatabaseCount('electronic_documents', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertStringNotContainsString('HostingerLocalOnlyQaSeeder', file_get_contents(database_path('seeders/DatabaseSeeder.php')));
    }

    public function test_existing_sales_or_inventory_changes_are_reported_without_replenishment(): void
    {
        $plan = app(HostingerLocalOnlyQaSeedPlan::class);
        $seeded = $plan->run();
        $product = $seeded['product']->fresh();
        $warehouse = $seeded['warehouse']->fresh();
        app(InventoryService::class)->manualOut($product, $warehouse, 1, 'QA synthetic sale evidence');

        try {
            $plan->run();
            $this->fail('Changed QA inventory must stop a repeated seed run.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('No se repondrá', $exception->getMessage());
        }

        $this->assertSame(9, (int) $product->fresh()->stock);
        $this->assertSame(9, (int) WarehouseInventory::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->value('quantity'));
        $this->assertSame(2, InventoryMovement::query()->where('product_id', $product->id)->count());
    }

    public function test_failure_after_creating_fixture_records_rolls_the_whole_plan_back(): void
    {
        Event::listen('eloquent.creating: '.InventoryMovement::class, static function (): void {
            throw new RuntimeException('Synthetic inventory failure.');
        });

        try {
            DB::transaction(fn () => app(HostingerLocalOnlyQaSeedPlan::class)->run());
            $this->fail('Synthetic movement failure should abort the transaction.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic inventory failure.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('categories', ['slug' => HostingerLocalOnlyQaSeedPlan::CATEGORY_SLUG]);
        $this->assertDatabaseMissing('brands', ['slug' => HostingerLocalOnlyQaSeedPlan::BRAND_SLUG]);
        $this->assertDatabaseMissing('products', ['sku' => HostingerLocalOnlyQaSeedPlan::PRODUCT_SKU]);
        $this->assertDatabaseMissing('branches', ['code' => HostingerLocalOnlyQaSeedPlan::BRANCH_CODE]);
        $this->assertDatabaseMissing('warehouses', ['code' => HostingerLocalOnlyQaSeedPlan::WAREHOUSE_CODE]);
        $this->assertSame(0, WarehouseInventory::query()->whereHas('product', fn ($query) => $query->where('sku', HostingerLocalOnlyQaSeedPlan::PRODUCT_SKU))->count());
        $this->assertSame(0, InventoryMovement::query()->whereHas('product', fn ($query) => $query->where('sku', HostingerLocalOnlyQaSeedPlan::PRODUCT_SKU))->count());
    }
}
