<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CatalogService;
use App\Models\Product;
use App\Services\CheckoutTaxQuoteService;
use App\Services\InventoryService;
use App\Services\MoneyService;
use App\Services\OrderTaxCalculationService;
use App\Services\OrderTaxProfileSnapshotService;
use App\Services\ProductPricingService;
use Illuminate\Http\Request;

class CartController extends Controller
{
    public function __construct(
        private InventoryService $inventory,
        private ProductPricingService $pricing,
        private MoneyService $money,
        private OrderTaxCalculationService $taxes,
        private CheckoutTaxQuoteService $taxQuotes,
        private OrderTaxProfileSnapshotService $taxProfiles,
    ) {}

    // Simple endpoint to sync cart or validate stock if needed
    // For now, valid for checking if items are available
    public function store(Request $request)
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.line_type' => ['nullable', 'in:product,service'],
            'items.*.product_id' => ['nullable', 'integer', 'distinct', 'exists:products,id'],
            'items.*.service_id' => ['nullable', 'integer', 'distinct', 'exists:services,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'shipping_amount' => ['nullable', 'regex:/^\\d+(?:\\.\\d{1,2})?$/'],
        ]);
        foreach ($data['items'] as $index => $item) {
            $hasProduct = isset($item['product_id']);
            $hasService = isset($item['service_id']);
            if ($hasProduct === $hasService || (isset($item['line_type']) && $item['line_type'] !== ($hasService ? 'service' : 'product'))) {
                return response()->json(['errors' => ["items.{$index}" => ['Cada línea debe referenciar exactamente un producto o un servicio.']]], 422);
            }
        }
        $productIds = collect($data['items'])->pluck('product_id')->filter()->unique()->values();
        $serviceIds = collect($data['items'])->pluck('service_id')->filter()->unique()->values();
        $products = Product::query()->with('activePromotion')->whereIn('id', $productIds)->get()->keyBy('id');
        abort_unless($products->count() === $productIds->count(), 404);
        $availability = [];
        $taxItems = [];
        foreach ($data['items'] as $item) {
            if (isset($item['service_id'])) {
                $service = CatalogService::query()->where('is_active', true)->find($item['service_id']);
                if (! $service) {
                    return response()->json(['errors' => ['items' => ['Uno de los servicios ya no está disponible.']]], 422);
                }
                if ($service->quantity_nature === 'non_quantifiable' && (int) $item['quantity'] !== 1) {
                    return response()->json(['errors' => ['items' => ['El servicio no cuantificable debe tener cantidad 1.']]], 422);
                }
                $minor = $this->money->toMinor((string) $service->price) * (int) $item['quantity'];
                $taxItems[] = [
                    'line_type' => 'service', 'service_id' => (int) $service->id,
                    'service' => $service, 'quantity' => (int) $item['quantity'],
                    'tax_affectation' => $service->tax_affectation,
                    'regular_price' => (string) $service->price, 'price' => (string) $service->price,
                    'subtotal' => $this->money->fromMinor($minor),
                ];
                $availability[] = [
                    'line_type' => 'service', 'service_id' => (int) $service->id,
                    'available_quantity' => null, 'requested_quantity' => (int) $item['quantity'],
                    'available' => true, 'regular_price' => (string) $service->price,
                    'applied_price' => (string) $service->price,
                    'unit_code' => $service->unit_code,
                    'quantity_nature' => $service->quantity_nature,
                ];

                continue;
            }
            $product = $products->get((int) $item['product_id']);
            $available = $this->inventory->sellableStock($product);
            $quote = $this->pricing->quote($product);
            $availability[] = [
                'line_type' => 'product',
                'product_id' => (int) $product->id,
                'available_quantity' => $available,
                'requested_quantity' => $item['quantity'],
                'available' => $item['quantity'] <= $available,
                'regular_price' => $quote['regular_price'],
                'applied_price' => $quote['price'],
            ];
            $lineMinor = $this->money->toMinor((string) $quote['price']) * (int) $item['quantity'];
            $taxItems[] = [
                'line_type' => 'product',
                'product_id' => (int) $product->id,
                'tax_affectation' => $product->tax_affectation,
                'quantity' => (int) $item['quantity'],
                'regular_price' => (string) $quote['regular_price'],
                'price' => (string) $quote['price'],
                'subtotal' => $this->money->fromMinor($lineMinor),
            ];
        }
        $shippingMinor = isset($data['shipping_amount']) ? $this->money->toMinor((string) $data['shipping_amount']) : 0;
        $taxSnapshot = $this->taxes->calculate($taxItems, $shippingMinor);
        $taxProfileIdentity = $this->taxProfiles->quoteIdentity();
        $taxQuoteInput = [
            'items' => array_map(static fn (array $item): array => [
                'line_type' => $item['line_type'] ?? 'product',
                'product_id' => $item['product_id'] ?? null, 'service_id' => $item['service_id'] ?? null, 'quantity' => $item['quantity'],
                'regular_price' => $item['regular_price'], 'price' => $item['price'],
                'subtotal' => $item['subtotal'], 'tax_affectation' => $item['tax_affectation'],
                'service_unit_code' => $item['service']->unit_code ?? null,
                'service_quantity_nature' => $item['service']->quantity_nature ?? null,
            ], $taxItems),
            'shipping_amount' => $this->money->fromMinor($shippingMinor),
            'tax_snapshot' => $taxSnapshot,
            'business_tax_profile' => $taxProfileIdentity,
        ];

        return response()->json([
            'items' => $availability,
            'valid' => collect($availability)->every('available'),
            'tax_preview' => $taxSnapshot,
            'tax_quote_token' => $this->taxQuotes->issue($taxQuoteInput),
        ]);
    }
}
