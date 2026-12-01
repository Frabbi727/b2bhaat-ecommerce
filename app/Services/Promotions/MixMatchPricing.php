<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Models\MixMatchOffer;
use App\Models\MixMatchOfferProduct;
use App\Models\MixMatchOfferTier;
use App\Models\Product;
use App\Models\SalesChannel;
use Illuminate\Support\Collection;

/**
 * The single place that decides which live Mix & Match offer prices a product and at what percentage.
 * Bound as a scoped singleton, so the memo lives for one request only.
 */
class MixMatchPricing
{
    /**
     * Live offers per seller id (earliest approval first), loaded with tiers and product rules.
     *
     * @var array<int, Collection<int, MixMatchOffer>>
     */
    private array $offersBySeller = [];

    /**
     * Winning offer (or null for "no offer") per product id.
     *
     * @var array<int, MixMatchOffer|null>
     */
    private array $offers = [];

    /**
     * Id of the wholesale-only sales channel, looked up once per request.
     */
    private ?int $wholesaleChannelId = null;

    /**
     * The live offer that prices this product, or null. With overlapping offers the earliest approved wins.
     */
    public function offerFor(Product $product): ?MixMatchOffer
    {
        $productId = (int) $product->getKey();

        if (! array_key_exists($productId, $this->offers)) {
            $this->primeFor([$product]);
        }

        $offer = $this->offers[$productId] ?? null;

        return $offer?->isLive() ? $offer : null;
    }

    /**
     * Load the live offers of many products at once so listing pages do not query per card.
     *
     * @param  iterable<Product>  $products
     */
    public function primeFor(iterable $products): void
    {
        $pending = [];
        $sellerIds = [];
        foreach ($products as $product) {
            $productId = (int) $product->getKey();
            if (! array_key_exists($productId, $this->offers)) {
                $pending[$productId] = $product;
                $sellerIds[(int) $product->seller_id] = (int) $product->seller_id;
            }
        }

        if ($pending === []) {
            return;
        }

        // Badges need it per card; looked up here so a primed listing asks no more
        $this->wholesaleChannelId();

        $missingSellers = array_values(array_filter(
            $sellerIds,
            fn (int $sellerId): bool => ! array_key_exists($sellerId, $this->offersBySeller),
        ));

        if ($missingSellers !== []) {
            $this->loadSellerOffers($missingSellers);
        }

        foreach ($pending as $productId => $product) {
            $this->offers[$productId] = $this->winningOffer($product);
        }
    }

    /**
     * The highest tier whose minimum combined quantity has been reached, or null.
     */
    public function tierFor(MixMatchOffer $offer, int $combinedQuantity): ?MixMatchOfferTier
    {
        $reached = null;
        foreach ($offer->tiers as $tier) {
            if ($tier->min_quantity <= $combinedQuantity && ($reached === null || $tier->min_quantity > $reached->min_quantity)) {
                $reached = $tier;
            }
        }

        return $reached;
    }

    /**
     * The next tier above the combined quantity, or null when the top tier is already reached.
     */
    public function nextTierFor(MixMatchOffer $offer, int $combinedQuantity): ?MixMatchOfferTier
    {
        $next = null;
        foreach ($offer->tiers as $tier) {
            if ($tier->min_quantity > $combinedQuantity && ($next === null || $tier->min_quantity < $next->min_quantity)) {
                $next = $tier;
            }
        }

        return $next;
    }

    public function discountedPrice(float $basePrice, float $percent): float
    {
        return round($basePrice * (1 - $percent / 100), 2);
    }

    /**
     * Listing badge such as "Mix & Match · up to 10% off", from already loaded tiers. Product cards show the retail
     * price, so a wholesale-only product gets no badge.
     */
    public function badgeFor(Product $product): ?string
    {
        if ($this->isWholesaleOnly($product)) {
            return null;
        }

        $offer = $this->offerFor($product);
        if ($offer === null || $offer->tiers->isEmpty()) {
            return null;
        }

        $max = (float) $offer->tiers->max('discount_percent');

        return 'Mix & Match · up to '.self::formatPercent($max).'% off';
    }

    private function isWholesaleOnly(Product $product): bool
    {
        if ($product->relationLoaded('salesChannel')) {
            return $product->salesChannel?->slug === SalesChannel::WHOLESALE;
        }

        return (int) $product->sales_channel_id === $this->wholesaleChannelId();
    }

    private function wholesaleChannelId(): int
    {
        return $this->wholesaleChannelId ??= (int) SalesChannel::where('slug', SalesChannel::WHOLESALE)->value('id');
    }

    /**
     * A tier percentage for buyer copy without trailing zeros: 10.00 → "10", 12.50 → "12.5".
     */
    public static function formatPercent(float|string $percent): string
    {
        return rtrim(rtrim(number_format((float) $percent, 2, '.', ''), '0'), '.');
    }

    /**
     * Forget every remembered offer, e.g. after an offer or its products changed.
     */
    public function flush(): void
    {
        $this->offersBySeller = [];
        $this->offers = [];
    }

    /**
     * Flush the memo of the current request's instance, if one was created.
     */
    public static function flushResolved(): void
    {
        if (app()->resolved(self::class)) {
            app(self::class)->flush();
        }
    }

    /**
     * @param  list<int>  $sellerIds
     */
    private function loadSellerOffers(array $sellerIds): void
    {
        $found = MixMatchOffer::query()
            ->live()
            ->whereIn('seller_id', $sellerIds)
            ->with(['tiers', 'productRules'])
            ->orderBy('reviewed_at')
            ->orderBy('id')
            ->get()
            ->groupBy('seller_id');

        foreach ($sellerIds as $sellerId) {
            $this->offersBySeller[$sellerId] = $found->get($sellerId, new Collection);
        }
    }

    private function winningOffer(Product $product): ?MixMatchOffer
    {
        foreach ($this->offersBySeller[(int) $product->seller_id] ?? [] as $offer) {
            if ($this->covers($offer, $product)) {
                return $offer;
            }
        }

        return null;
    }

    private function covers(MixMatchOffer $offer, Product $product): bool
    {
        $mode = $offer->scope === MixMatchOffer::SCOPE_CATEGORY
            ? MixMatchOfferProduct::MODE_EXCLUDE
            : MixMatchOfferProduct::MODE_INCLUDE;
        $listed = $offer->productRules->contains(
            fn (MixMatchOfferProduct $rule): bool => $rule->mode === $mode && (int) $rule->product_id === (int) $product->getKey(),
        );

        if ($offer->scope === MixMatchOffer::SCOPE_CATEGORY) {
            return $offer->category_id !== null
                && (int) $product->category_id === (int) $offer->category_id
                && ! $listed;
        }

        return $listed;
    }
}
