<?php

namespace App\Livewire\Storefront;

use App\Models\Product;
use App\Models\SalesChannel;
use App\Services\Cart\CartSessionService;
use App\Services\Promotions\FlashSalePricing;
use App\Services\Promotions\MixMatchPricing;
use Exception;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.storefront')]
class CustomerWishlist extends Component
{
    public string $feedbackMessage = '';

    public string $errorMessage = '';

    public function mount(): void
    {
        if (! Auth::check()) {
            $this->redirectRoute('filament.seller.auth.login');
        }
    }

    public function removeFromWishlist(int $wishlistId): void
    {
        $wishlist = Auth::user()->wishlists()->findOrFail($wishlistId);
        $wishlist->delete();

        $this->feedbackMessage = 'Item removed from your wishlist.';
        $this->dispatch('toast', message: $this->feedbackMessage, tone: 'success', cart: false);
    }

    public function quickAddToCart(int $productId, CartSessionService $cart): void
    {
        $user = Auth::user();
        $isWholesale = $user && $user->canSeeWholesalePrices();
        $channel = $isWholesale ? SalesChannel::WHOLESALE : SalesChannel::RETAIL;

        try {
            $product = Product::with('variations')->findOrFail($productId);
            $variationId = $product->has_variations && $product->variations->isNotEmpty()
                ? $product->variations->first()->id
                : null;

            $cart->addItem(
                productId: $productId,
                variationId: $variationId,
                channelSlug: $channel,
                quantity: 1
            );

            $this->dispatch('cartUpdated');
            $this->feedbackMessage = 'Product added to your cart successfully!';
            $this->dispatch('toast', message: $this->feedbackMessage, tone: 'success', cart: true);
        } catch (Exception $e) {
            $this->errorMessage = $e->getMessage();
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);
        }
    }

    public function render()
    {
        $wishlists = Auth::check()
            ? Auth::user()->wishlists()
                ->with([
                    'product' => fn ($product) => $product->sellable(),
                    'product.seller.sellerProfile',
                    'product.images',
                    'product.category',
                    'product.retailPrice',
                    'product.wholesalePrice',
                    'product.variations',
                ])
                ->latest()
                ->get()
            : collect();

        app(FlashSalePricing::class)->primeFor($wishlists->pluck('product')->filter());
        app(MixMatchPricing::class)->primeFor($wishlists->pluck('product')->filter());

        return view('livewire.storefront.customer-wishlist', [
            'wishlists' => $wishlists,
        ]);
    }
}
