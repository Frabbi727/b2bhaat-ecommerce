<?php

namespace App\Http\Resources;

use App\Models\MixMatchOfferTier;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\SalesChannel;
use App\Services\Promotions\MixMatchPricing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /**
     * Transform the resource into an array with server-side channel masking.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $isWholesaleUser = $user && $user->isWholesaleBuyer();
        $channelSlug = $this->salesChannel?->slug ?? SalesChannel::BOTH;

        // Fetch retail and wholesale prices
        $retailPriceRecord = $this->prices
            ->first(fn (ProductPrice $p) => $p->salesChannel?->slug === SalesChannel::RETAIL && is_null($p->variation_id));

        $wholesalePriceRecord = $this->prices
            ->first(fn (ProductPrice $p) => $p->salesChannel?->slug === SalesChannel::WHOLESALE && is_null($p->variation_id));

        $pricing = [];
        $wholesaleTeaser = null;

        if ($isWholesaleUser) {
            $pricing = [
                'wholesale_price' => $wholesalePriceRecord ? (float) $wholesalePriceRecord->unit_price : null,
                'min_order_quantity' => $wholesalePriceRecord ? $wholesalePriceRecord->min_quantity : 1,
                'retail_price' => $retailPriceRecord ? (float) $retailPriceRecord->unit_price : null,
            ];
        } else {
            // Retail buyer or unauthenticated guest: strictly mask wholesale pricing
            $pricing = [
                'retail_price' => $retailPriceRecord ? (float) $retailPriceRecord->unit_price : null,
                'min_order_quantity' => $retailPriceRecord ? $retailPriceRecord->min_quantity : 1,
            ];

            if (in_array($channelSlug, [SalesChannel::WHOLESALE, SalesChannel::BOTH])) {
                $wholesaleTeaser = [
                    'available' => true,
                    'message' => 'Wholesale bulk pricing available for verified businesses. Login to unlock.',
                ];
            }
        }

        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'channel' => $channelSlug,
            'category' => $this->category?->name,
            'brand' => $this->brand?->name,
            'unit' => $this->unit?->symbol,
            'short_description' => $this->short_description,
            'full_description' => $this->full_description,
            'pricing' => $pricing,
            'wholesale_teaser' => $wholesaleTeaser,
            'mix_match_offer' => $this->mixMatchOffer(),
            'images' => $this->images->map(fn ($img) => [
                'url' => $img->public_url,
                'is_primary' => $img->is_primary,
            ]),
            'variations' => $this->variations->map(fn ($variation) => [
                'id' => $variation->id,
                'sku' => $variation->sku,
                'stock_available' => $isWholesaleUser ? $variation->stock_quantity : null,
                'in_stock' => $variation->stock_quantity > 0,
                'attributes' => $variation->attributeValues->pluck('value', 'attribute.name'),
            ]),
        ];
    }

    /**
     * The live Mix & Match offer pricing this product, with its tiers lowest first.
     *
     * @return array{id: int, name: string, tiers: list<array{min_quantity: int, discount_percent: float}>}|null
     */
    private function mixMatchOffer(): ?array
    {
        $offer = app(MixMatchPricing::class)->offerFor($this->resource);
        if ($offer === null) {
            return null;
        }

        return [
            'id' => (int) $offer->id,
            'name' => (string) $offer->name,
            'tiers' => $offer->tiers->map(fn (MixMatchOfferTier $tier): array => [
                'min_quantity' => (int) $tier->min_quantity,
                'discount_percent' => (float) $tier->discount_percent,
            ])->values()->all(),
        ];
    }
}
