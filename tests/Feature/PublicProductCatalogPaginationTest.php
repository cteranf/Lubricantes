<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductModel;
use App\Models\ProductPromotion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicProductCatalogPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_filtered_catalog_paginator_reports_the_global_total_for_a_short_last_page_and_zero_results(): void
    {
        $category = $this->category('Aceites', 'aceites');
        $otherCategory = $this->category('Filtros', 'filtros');
        $brand = $this->brand('Marca Uno', 'marca-uno');
        $otherBrand = $this->brand('Marca Dos', 'marca-dos');

        foreach (range(1, 15) as $number) {
            $this->product($category, $brand, 'Aceite '.$number);
        }
        $this->product($category, $otherBrand, 'Aceite otra marca');
        $this->product($otherCategory, $brand, 'Filtro otra categoría');

        $lastPage = $this->getJson('/api/v1/products?category=aceites&brand=marca-uno&sort=newest&page=2')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 15);
        $this->assertSame(3, count($lastPage->json('data')));

        $this->getJson('/api/v1/products?category=aceites')
            ->assertOk()->assertJsonPath('meta.total', 16);
        $this->getJson('/api/v1/products?brand=marca-uno')
            ->assertOk()->assertJsonPath('meta.total', 16);
        $this->getJson('/api/v1/products?category=missing-category')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/products?search=Filtro%20otra')
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/products?page=999')
            ->assertOk()->assertJsonPath('meta.current_page', 2)->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(5, 'data');
        $this->getJson('/api/v1/products?page=1000001')->assertUnprocessable()->assertJsonValidationErrors('page');
        $this->getJson('/api/v1/products?page%5B%5D=2')->assertUnprocessable()->assertJsonValidationErrors('page');
    }

    public function test_offer_filter_and_price_sort_use_current_promotion_and_legacy_sale_price_before_pagination(): void
    {
        $category = $this->category('Lubricantes', 'lubricantes-ofertas');
        $brand = $this->brand('Marca Oferta', 'marca-oferta');
        $otherBrand = $this->brand('Otra Marca', 'otra-marca-oferta');
        $regular = $this->product($category, $brand, 'Aceite regular', 'OFFER-REGULAR');
        $legacy = $this->product($category, $brand, 'Aceite legacy', 'OFFER-LEGACY');
        $legacy->update(['price' => '100.00', 'sale_price' => '70.00']);
        $promoted = $this->product($category, $brand, 'Aceite con oferta vigente', 'OFFER-CURRENT');
        $promoted->update(['price' => '100.00', 'sale_price' => '80.00']);
        $samePrice = $this->product($category, $brand, 'Aceite con oferta al mismo precio', 'OFFER-SAME-PRICE');
        $samePrice->update(['price' => '100.00', 'sale_price' => '100.00']);
        $expired = $this->product($category, $brand, 'Aceite con oferta vencida', 'OFFER-EXPIRED');
        $expired->update(['price' => '100.00', 'sale_price' => '100.00']);
        $future = $this->product($category, $brand, 'Aceite con oferta futura', 'OFFER-FUTURE');
        $future->update(['price' => '100.00', 'sale_price' => '100.00']);
        $otherBrandProduct = $this->product($category, $otherBrand, 'Aceite en otra marca', 'OFFER-OTHER');
        $otherBrandProduct->update(['price' => '100.00', 'sale_price' => '100.00']);

        ProductPromotion::query()->create(['product_id' => $promoted->id, 'promotion_price' => '50.00', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'is_active' => true]);
        ProductPromotion::query()->create(['product_id' => $samePrice->id, 'promotion_price' => '50.00', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'is_active' => true]);
        ProductPromotion::query()->create(['product_id' => $expired->id, 'promotion_price' => '20.00', 'starts_at' => now()->subDays(3), 'ends_at' => now()->subDay(), 'is_active' => true]);
        ProductPromotion::query()->create(['product_id' => $future->id, 'promotion_price' => '10.00', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2), 'is_active' => true]);
        ProductPromotion::query()->create(['product_id' => $otherBrandProduct->id, 'promotion_price' => '40.00', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'is_active' => true]);

        $offers = $this->getJson('/api/v1/products?offers=1&sort=price_asc')
            ->assertOk()->assertJsonPath('meta.total', 4)->assertJsonCount(4, 'data');
        $offerIds = array_column($offers->json('data'), 'id');
        $this->assertSame([$otherBrandProduct->id, $promoted->id, $samePrice->id, $legacy->id], $offerIds);
        $this->assertNotContains($regular->id, $offerIds);
        $this->assertNotContains($expired->id, $offerIds);
        $this->assertNotContains($future->id, $offerIds);
        $this->assertSame('40.00', $offers->json('data.0.sale_price'));
        $this->assertSame('50.00', $offers->json('data.1.sale_price'));
        $this->assertSame('50.00', $offers->json('data.2.sale_price'));

        $this->getJson('/api/v1/products?offers=1&sort=price_desc&category=lubricantes-ofertas&brand=marca-oferta&search=Aceite')
            ->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.id', $legacy->id)
            ->assertJsonPath('data.1.id', $promoted->id)
            ->assertJsonPath('data.2.id', $samePrice->id);

        $this->getJson('/api/v1/products?offers=1&brand=otra-marca-oferta&search=Aceite%20regular')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
    }

    public function test_public_catalog_search_matches_product_model_name_without_breaking_other_search_or_filters(): void
    {
        $oils = $this->category('Aceites', 'aceites');
        $filters = $this->category('Filtros', 'filtros');
        $castrol = $this->brand('Castrol', 'castrol');
        $otherBrand = $this->brand('Marca Dos', 'marca-dos');
        $topc = $this->model($castrol, 'TOPC');
        $otherTopc = $this->model($otherBrand, 'TOPC');
        $codeModel = $this->model($castrol, 'ABC-00123');

        $oneLitre = $this->product($oils, $castrol, 'Castrol Edge 1 L', 'CASTROL-EDGE-1L', $topc->id);
        $fiveLitres = $this->product($oils, $castrol, 'Castrol Edge 5 L', 'CASTROL-EDGE-5L', $topc->id);
        $otherCategory = $this->product($filters, $castrol, 'Castrol cabin filter', 'CASTROL-FILTER', $topc->id);
        $otherBrandProduct = $this->product($oils, $otherBrand, 'Other brand product', 'OTHER-TOPC-SKU', $otherTopc->id);
        $hidden = $this->product($oils, $castrol, 'Hidden product', 'HIDDEN-TOPC-SKU', $topc->id, false);
        $codeProduct = $this->product($filters, $castrol, 'Filtro de habitáculo', 'CABIN-FILTER-001', $codeModel->id);
        $plainNameProduct = $this->product($filters, $castrol, 'Filtro de cabina de carbón', 'CABIN-CARBON-002');
        $plainSkuProduct = $this->product($filters, $castrol, 'Elemento filtrante', 'FILTRO-7788');

        $this->getJson('/api/v1/products?search=TOPC')
            ->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonFragment(['id' => $oneLitre->id])
            ->assertJsonFragment(['id' => $fiveLitres->id])
            ->assertJsonFragment(['id' => $otherCategory->id])
            ->assertJsonFragment(['id' => $otherBrandProduct->id])
            ->assertJsonMissing(['id' => $hidden->id]);

        $this->getJson('/api/v1/products?search=TOPC&category=aceites&brand=castrol&sort=newest&page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['id' => $oneLitre->id])
            ->assertJsonFragment(['id' => $fiveLitres->id])
            ->assertJsonMissing(['id' => $otherCategory->id])
            ->assertJsonMissing(['id' => $otherBrandProduct->id]);

        $this->getJson('/api/v1/products?search=ABC-00123')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $codeProduct->id);
        $this->getJson('/api/v1/products?search=Filtro%20de%20cabina%20de%20carb%C3%B3n')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $plainNameProduct->id);
        $this->getJson('/api/v1/products?search=FILTRO-7788')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $plainSkuProduct->id);
    }

    public function test_catalog_and_option_query_counts_do_not_grow_with_products_categories_or_brands(): void
    {
        $category = $this->category('Categoría principal', 'categoria-principal');
        $brand = $this->brand('Marca principal', 'marca-principal');
        foreach (range(1, 2) as $number) {
            $this->product($category, $brand, 'Producto '.$number);
        }

        $smallProductQueryCount = $this->queryCountFor('/api/v1/products');
        $smallOfferQueryCount = $this->queryCountFor('/api/v1/products?offers=1&sort=price_asc');
        foreach (range(3, 18) as $number) {
            $this->product($category, $brand, 'Producto '.$number);
        }
        $manyProductQueryCount = $this->queryCountFor('/api/v1/products');
        $manyOfferQueryCount = $this->queryCountFor('/api/v1/products?offers=1&sort=price_asc');
        $this->assertSame($smallProductQueryCount, $manyProductQueryCount, 'The listing query count must remain constant as products grow.');
        $this->assertSame($smallOfferQueryCount, $manyOfferQueryCount, 'Offer filtering and effective-price sorting must not add queries per product.');

        $smallCategoryCount = $this->queryCountFor('/api/v1/categories');
        foreach (range(1, 25) as $number) {
            $this->category('Categoría adicional '.$number, 'categoria-adicional-'.$number);
        }
        $manyCategoryCount = $this->queryCountFor('/api/v1/categories');
        $this->assertSame($smallCategoryCount, $manyCategoryCount, 'Category options must be eager-loaded, not queried per option.');

        $smallBrandCount = $this->queryCountFor('/api/v1/brands');
        foreach (range(1, 25) as $number) {
            $this->brand('Marca adicional '.$number, 'marca-adicional-'.$number);
        }
        $manyBrandCount = $this->queryCountFor('/api/v1/brands');
        $this->assertSame($smallBrandCount, $manyBrandCount, 'Brand options must be returned by a bounded query.');
    }

    private function queryCountFor(string $uri): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($uri)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function category(string $name, string $slug): Category
    {
        return Category::create(['name' => $name, 'slug' => $slug, 'is_active' => true]);
    }

    private function brand(string $name, string $slug): Brand
    {
        return Brand::create(['name' => $name, 'slug' => $slug, 'is_active' => true]);
    }

    private function product(Category $category, Brand $brand, string $name, ?string $sku = null, ?int $productModelId = null, bool $isActive = true): Product
    {
        return Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'product_model_id' => $productModelId,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'sku' => $sku ?? Str::upper(Str::random(12)),
            'price' => '10.00',
            'is_active' => $isActive,
        ]);
    }

    private function model(Brand $brand, string $name): ProductModel
    {
        return ProductModel::create([
            'brand_id' => $brand->id,
            'name' => $name,
            'normalized_name' => ProductModel::normalizeName($name),
            'is_active' => true,
        ]);
    }
}
