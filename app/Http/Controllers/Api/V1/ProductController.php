<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Models\WarehouseInventory;
use App\Services\InventoryService;
use App\Services\ProductPricingService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;

class ProductController extends Controller
{
    public function __construct(private InventoryService $inventory, private ProductPricingService $pricing) {}

    public function index(Request $request)
    {
        $validated = $request->validate([
            'offers' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);
        $query = Product::query()->with([
            'category', 'brand', 'productModel', 'images', 'activePromotion',
            'specifications:id,product_id,name,value,sort_order',
        ])->where('is_active', true);

        // Filters
        if ($request->has('category')) {
            $query->whereHas('category', function ($q) use ($request) {
                $q->where('slug', $request->category);
            });
        }

        if ($request->has('brand')) {
            $query->whereHas('brand', function ($q) use ($request) {
                $q->where('slug', $request->brand);
            });
        }

        if ($request->has('search')) {
            $term = '%'.$request->search.'%';
            $query->where(fn ($search) => $search->where('name', 'like', $term)
                ->orWhere('sku', 'like', $term)
                ->orWhereHas('productModel', fn ($model) => $model->where('name', 'like', $term)));
        }

        if ($request->has('viscosity')) {
            $query->where('viscosity', $request->viscosity);
        }

        if ($request->has('type')) {
            $query->where('type', $request->type);
        }

        if ($request->boolean('offers')) {
            $this->pricing->applyOfferFilter($query);
        }

        // Sorting
        $sort = $request->input('sort', 'newest');
        if ($sort === 'price_asc' || $sort === 'price_desc') {
            $this->pricing->orderByEffectivePrice($query, $sort === 'price_asc' ? 'asc' : 'desc');
        } elseif ($sort === 'newest') {
            $query->orderByDesc('created_at')->orderByDesc('products.id');
        } else {
            $query->orderByDesc('products.is_featured')->orderByDesc('products.created_at')->orderByDesc('products.id');
        }

        $perPage = 12;
        $total = (clone $query)->count('products.id');
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($validated['page'] ?? 1), $lastPage);
        $products = new LengthAwarePaginator(
            (clone $query)->forPage($page, $perPage)->get(),
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );
        if (Schema::hasTable('warehouse_inventories')) {
            $warehouseId = $this->inventory->defaultWarehouse()->id;
            $sellable = WarehouseInventory::where('warehouse_id', $warehouseId)
                ->whereIn('product_id', $products->getCollection()->pluck('id'))
                ->get(['product_id', 'quantity', 'reserved_quantity'])->keyBy('product_id');
            $products->getCollection()->each(function ($product) use ($sellable) {
                $inventory = $sellable->get($product->id);
                $product->setAttribute('stock', $inventory ? max(0, $inventory->quantity - $inventory->reserved_quantity) : 0);
            });
        }

        return ProductResource::collection($products);
    }

    public function show($slug)
    {
        $product = Product::with([
            'category', 'brand', 'productModel', 'images', 'activePromotion',
            'specifications:id,product_id,name,value,sort_order',
        ])
            ->where('slug', $slug)
            ->where('is_active', true)
            ->firstOrFail();

        if (Schema::hasTable('warehouse_inventories')) {
            $product->setAttribute('stock', $this->inventory->sellableStock($product));
        }

        return response()->json((new ProductResource($product))->resolve($request = request()));
    }
}
