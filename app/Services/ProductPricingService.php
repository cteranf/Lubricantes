<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

class ProductPricingService
{
    public function applyOfferFilter(Builder $query): Builder
    {
        [$promotionPrice, $bindings] = $this->promotionPriceSubquery();

        return $query->where(function (Builder $query) use ($promotionPrice, $bindings): void {
            $query->whereRaw("(($promotionPrice) > 0 AND ($promotionPrice) < products.price)", [...$bindings, ...$bindings])
                ->orWhere(function (Builder $query): void {
                    $query->whereNotNull('products.sale_price')
                        ->where('products.sale_price', '>', 0)
                        ->whereColumn('products.sale_price', '<', 'products.price');
                });
        });
    }

    public function orderByEffectivePrice(Builder $query, string $direction): Builder
    {
        $direction = strtolower($direction) === 'desc' ? 'DESC' : 'ASC';
        [$promotionPrice, $bindings] = $this->promotionPriceSubquery();
        $legacySaleIsValid = '(products.sale_price IS NOT NULL AND products.sale_price > 0 AND products.sale_price < products.price)';
        $expression = "CASE WHEN ($promotionPrice) > 0 AND ($promotionPrice) < products.price THEN ($promotionPrice) WHEN $legacySaleIsValid THEN products.sale_price ELSE products.price END";

        return $query->orderByRaw("$expression $direction", [...$bindings, ...$bindings, ...$bindings])
            ->orderBy('products.id');
    }

    public function quote(Product $product): array
    {
        $regularPrice = (string) $product->price;
        $promotion = $product->relationLoaded('activePromotion')
            ? $product->getRelation('activePromotion')
            : null;

        if ($promotion && $this->money($promotion->promotion_price) > 0 && $this->money($promotion->promotion_price) < $this->money($regularPrice)) {
            return [
                'regular_price' => $regularPrice,
                'price' => (string) $promotion->promotion_price,
                'promotion_id' => (int) $promotion->id,
            ];
        }

        $legacySale = $product->sale_price;
        if ($legacySale !== null && $this->money($legacySale) > 0 && $this->money($legacySale) < $this->money($regularPrice)) {
            return ['regular_price' => $regularPrice, 'price' => (string) $legacySale, 'promotion_id' => null];
        }

        return ['regular_price' => $regularPrice, 'price' => $regularPrice, 'promotion_id' => null];
    }

    private function money(string|int|float $value): int
    {
        return app(MoneyService::class)->toMinor((string) $value);
    }

    /** @return array{0: string, 1: array{0: string, 1: string}} */
    private function promotionPriceSubquery(): array
    {
        $now = now()->format('Y-m-d H:i:s');

        return [
            '(SELECT catalog_promotions.promotion_price FROM product_promotions AS catalog_promotions WHERE catalog_promotions.product_id = products.id AND catalog_promotions.is_active = 1 AND catalog_promotions.starts_at <= ? AND catalog_promotions.ends_at > ? ORDER BY catalog_promotions.starts_at DESC, catalog_promotions.id DESC LIMIT 1)',
            [$now, $now],
        ];
    }
}
