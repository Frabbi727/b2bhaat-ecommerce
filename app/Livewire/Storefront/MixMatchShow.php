<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Models\MixMatchOffer;
use App\Models\Product;
use App\Models\SalesChannel;
use App\Services\Cart\CartSessionService;
use App\Services\Promotions\MixMatchPricing;
use Exception;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.storefront')]
class MixMatchShow extends Component
{
    public MixMatchOffer $offer;

    /**
     * @var array<int, int>
     */
    public array $quantities = [];

    public string $feedbackMessage = '';

    public string $errorMessage = '';

    public function mount(MixMatchOffer $offer): void
    {
        if (! $offer->isLive()) {
            abort(404);
        }

        $this->offer = $offer->loadMissing(['tiers', 'category', 'seller.sellerProfile']);
    }

    public function incrementQuantity(int $productId): void
    {
        $current = max(1, (int) ($this->quantities[$productId] ?? 1));
        $this->quantities[$productId] = $current + 1;
    }

    public function decrementQuantity(int $productId): void
    {
        $current = (int) ($this->quantities[$productId] ?? 1);
        $this->quantities[$productId] = max(1, $current - 1);
    }

    public function addToMix(int $productId, CartSessionService $cart): void
    {
        $this->feedbackMessage = '';
        $this->errorMessage = '';

        if (! $this->offer->isLive()) {
            $this->errorMessage = 'This Mix & Match offer is no longer active.';
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);

            return;
        }

        $product = $this->offer
            ->eligibleProductQuery()
            ->listable()
            ->with(['variations', 'salesChannel', 'seller.sellerProfile'])
            ->find($productId);

        if (! $product instanceof Product) {
            $this->errorMessage = 'This product is not available in this offer right now.';
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);

            return;
        }

        if ($product->seller?->sellerProfile?->is_on_vacation) {
            $this->errorMessage = 'This merchant is on vacation mode and cannot accept orders right now.';
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);

            return;
        }

        if ($product->has_variations && $product->variations->count() > 1) {
            $this->redirect(route('catalog.show', $product->slug));

            return;
        }

        $qty = max(1, (int) ($this->quantities[$productId] ?? 1));
        $variationId = $product->variations->count() === 1 ? (int) $product->variations->first()->id : null;
        $channelSlug = $product->salesChannel?->slug === SalesChannel::WHOLESALE
            ? SalesChannel::WHOLESALE
            : SalesChannel::RETAIL;

        try {
            $cart->addItem(
                productId: $product->id,
                variationId: $variationId,
                channelSlug: $channelSlug,
                quantity: $qty,
            );

            $this->quantities[$productId] = 1;
            $this->feedbackMessage = "Added {$qty} × {$product->title} to your mix.";
            $this->dispatch('toast', message: $this->feedbackMessage, tone: 'success', cart: true);
            $this->dispatch('cartUpdated');
        } catch (Exception $e) {
            $this->errorMessage = $e->getMessage();
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);
        }
    }

    public function render(CartSessionService $cart, MixMatchPricing $pricing): View
    {
        $products = $this->offer
            ->eligibleProductQuery()
            ->listable()
            ->with(['primaryImage', 'unit', 'variations', 'retailPrice', 'wholesalePrice', 'salesChannel', 'prices.salesChannel'])
            ->orderBy('title')
            ->get();

        foreach ($products as $product) {
            $this->quantities[$product->id] ??= 1;
        }

        $cartGroup = collect($cart->offerGroups())->firstWhere('offer_id', $this->offer->id);

        $cartQuantitiesByProduct = collect($cart->getItems())
            ->where('mix_match_offer_id', $this->offer->id)
            ->groupBy('product_id')
            ->map(fn ($lines): int => (int) $lines->sum('quantity'))
            ->all();

        $activePercent = (float) ($cartGroup['percent'] ?? 0);
        $previewPercent = $activePercent > 0
            ? $activePercent
            : (float) ($this->offer->tiers->first()?->discount_percent ?? 0);

        return view('livewire.storefront.mix-match-show', [
            'products' => $products,
            'cartGroup' => $cartGroup,
            'cartQuantitiesByProduct' => $cartQuantitiesByProduct,
            'activePercent' => $activePercent,
            'previewPercent' => $previewPercent,
            'pricing' => $pricing,
        ]);
    }
}
