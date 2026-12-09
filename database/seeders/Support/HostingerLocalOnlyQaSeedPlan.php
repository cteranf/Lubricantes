<?php

namespace Database\Seeders\Support;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use App\Services\InventoryService;
use RuntimeException;

/** Deterministic QA records; invoked only by the guarded Hostinger seeder. */
final class HostingerLocalOnlyQaSeedPlan
{
    public const CATEGORY_SLUG = 'qa-facturacion-local-only';

    public const BRAND_SLUG = 'qa-facturacion-local-only';

    public const PRODUCT_SKU = 'QA-LOCALONLY-118';

    public const PRODUCT_SLUG = 'producto-de-prueba-qa-local-only';

    public const BRANCH_CODE = 'QA-LOCALONLY';

    public const WAREHOUSE_CODE = 'QA-LOCALONLY-ALM';

    public function __construct(private InventoryService $inventory) {}

    /** @return array{category: Category, brand: Brand, product: Product, branch: Branch, warehouse: Warehouse, created: bool} */
    public function run(): array
    {
        $category = $this->category();
        $brand = $this->brand();
        $branch = $this->branch();
        $warehouse = $this->warehouse($branch);

        $product = Product::query()->where('sku', self::PRODUCT_SKU)->first();
        $created = $product === null;
        if ($created) {
            $product = Product::query()->create([
                'category_id' => $category->id,
                'brand_id' => $brand->id,
                'name' => 'Producto de prueba QA',
                'slug' => self::PRODUCT_SLUG,
                'sku' => self::PRODUCT_SKU,
                'description' => 'Producto sintético para validar generación fiscal local-only en QA.',
                'price' => '118.00',
                'tax_affectation' => '10',
                'is_active' => true,
                'is_featured' => false,
            ]);
        } else {
            $this->assertProductMatches($product, $category, $brand);
        }

        if ($created) {
            $movement = $this->inventory->initializeProduct($product, 10, $warehouse);
            if (! $movement instanceof InventoryMovement) {
                throw new RuntimeException('InventoryService no creó el movimiento de saldo inicial QA.');
            }
        } else {
            $this->assertUntouchedInitialInventory($product, $warehouse);
        }

        return compact('category', 'brand', 'product', 'branch', 'warehouse', 'created');
    }

    private function category(): Category
    {
        $category = Category::query()->where('slug', self::CATEGORY_SLUG)->first();
        if (! $category) {
            return Category::query()->create([
                'name' => 'Categoría QA facturación local-only',
                'slug' => self::CATEGORY_SLUG,
                'is_active' => true,
            ]);
        }

        if ($category->name !== 'Categoría QA facturación local-only' || ! $category->is_active) {
            throw new RuntimeException('Conflicto: la categoría QA determinista fue modificada; no se sobrescribió.');
        }

        return $category;
    }

    private function brand(): Brand
    {
        $brand = Brand::query()->where('slug', self::BRAND_SLUG)->first();
        if (! $brand) {
            return Brand::query()->create([
                'name' => 'Marca QA local-only',
                'slug' => self::BRAND_SLUG,
                'is_active' => true,
            ]);
        }

        if ($brand->name !== 'Marca QA local-only' || ! $brand->is_active) {
            throw new RuntimeException('Conflicto: la marca QA determinista fue modificada; no se sobrescribió.');
        }

        return $brand;
    }

    private function branch(): Branch
    {
        $branch = Branch::query()->where('code', self::BRANCH_CODE)->first();
        if (! $branch) {
            return Branch::query()->create([
                'code' => self::BRANCH_CODE,
                'name' => 'Sede QA local-only',
                'address' => 'Dirección sintética de pruebas QA',
                'allows_pickup' => true,
                'serves_public' => false,
                'is_main' => false,
                'is_active' => true,
            ]);
        }

        if ($branch->name !== 'Sede QA local-only' || $branch->address !== 'Dirección sintética de pruebas QA'
            || ! $branch->allows_pickup || $branch->serves_public || $branch->is_main || ! $branch->is_active) {
            throw new RuntimeException('Conflicto: la sede QA determinista fue modificada; no se sobrescribió.');
        }

        return $branch;
    }

    private function warehouse(Branch $branch): Warehouse
    {
        $warehouse = Warehouse::query()->where('code', self::WAREHOUSE_CODE)->first();
        if (! $warehouse) {
            return Warehouse::query()->create([
                'branch_id' => $branch->id,
                'code' => self::WAREHOUSE_CODE,
                'name' => 'Almacén QA local-only',
                'description' => 'Almacén sintético para pruebas; no es el almacén principal web.',
                'is_default' => false,
                'is_active' => true,
            ]);
        }

        if ((int) $warehouse->branch_id !== (int) $branch->id || $warehouse->name !== 'Almacén QA local-only'
            || $warehouse->is_default || ! $warehouse->is_active) {
            throw new RuntimeException('Conflicto: el almacén QA determinista fue modificado; no se sobrescribió.');
        }

        return $warehouse;
    }

    private function assertProductMatches(Product $product, Category $category, Brand $brand): void
    {
        if ((int) $product->category_id !== (int) $category->id || (int) $product->brand_id !== (int) $brand->id
            || $product->name !== 'Producto de prueba QA' || $product->slug !== self::PRODUCT_SLUG
            || $product->description !== 'Producto sintético para validar generación fiscal local-only en QA.'
            || number_format((float) $product->price, 2, '.', '') !== '118.00' || (string) $product->tax_affectation !== '10'
            || $product->sale_price !== null || $product->product_model_id !== null
            || ! (bool) $product->is_active || (bool) $product->is_featured) {
            throw new RuntimeException('Conflicto: el producto QA determinista fue modificado; no se sobrescribió.');
        }
    }

    private function assertUntouchedInitialInventory(Product $product, Warehouse $warehouse): void
    {
        $movements = InventoryMovement::query()->where('product_id', $product->id)->orderBy('id')->get();
        $balance = WarehouseInventory::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->first();
        $otherBalances = WarehouseInventory::query()->where('product_id', $product->id)->where('warehouse_id', '!=', $warehouse->id)->exists();
        $reservations = InventoryReservation::query()->where('product_id', $product->id)->exists();
        $orderItems = OrderItem::query()->where('product_id', $product->id)->exists();
        $initial = $movements->first();

        if ($movements->count() !== 1 || ! $initial || $initial->type !== InventoryMovement::INITIAL
            || $initial->idempotency_key !== 'initial-product-'.$product->id
            || (int) $initial->warehouse_id !== (int) $warehouse->id
            || (int) $initial->quantity !== 10 || (int) $initial->quantity_before !== 0 || (int) $initial->quantity_after !== 10
            || ! $balance || (int) $balance->quantity !== 10 || (int) $balance->reserved_quantity !== 0
            || $otherBalances || $reservations || $orderItems || (int) $product->stock !== 10) {
            throw new RuntimeException('Conflicto de inventario QA: hubo una venta, reserva o ajuste. No se repondrá ni sobrescribirá el saldo.');
        }
    }
}
