<?php

namespace App\Livewire\Storefront;

use App\Models\Product;
use App\Models\Wishlist;
use App\Services\Cart\CartSessionService;
use App\Services\Logistics\ShippingCalculatorService;
use Exception;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.storefront')]
class CartComponent extends Component
{
    public string $errorMessage = '';

    public string $couponCode = '';

    public string $couponSuccessMessage = '';

    public string $couponErrorMessage = '';

    public function applyCoupon(): void
    {
        $this->couponErrorMessage = '';
        $this->couponSuccessMessage = '';

        $code = trim($this->couponCode);
        if ($code === '') {
            $this->couponErrorMessage = 'Please enter a coupon code.';

            return;
        }

        $cart = app(CartSessionService::class);
        $result = $cart->applyCoupon($code, Auth::id());

        if ($result['valid']) {
            $this->couponSuccessMessage = $result['message'];
            $this->couponCode = '';
        } else {
            $this->couponErrorMessage = $result['message'] ?? 'Invalid coupon code.';
        }
    }

    public function removeCoupon(): void
    {
        $cart = app(CartSessionService::class);
        $cart->removeCoupon();
        $this->couponSuccessMessage = '';
        $this->couponErrorMessage = '';
    }

    public function moveToWishlist(string $key, int $productId): void
    {
        if (! Auth::check()) {
            $this->redirectRoute('filament.seller.auth.login');

            return;
        }

        if (Product::sellable()->whereKey($productId)->exists()) {
            Wishlist::firstOrCreate([
                'user_id' => Auth::id(),
                'product_id' => $productId,
            ]);
        }

        $this->removeItem($key);
        $this->couponSuccessMessage = 'Item moved to your wishlist.';
    }

    public function updateQuantity(string $key, int $newQuantity): void
    {
        $this->errorMessage = '';
        $cart = app(CartSessionService::class);

        try {
            $cart->updateQuantity($key, $newQuantity);
            $this->dispatch('cartUpdated');
        } catch (Exception $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    public function removeItem(string $key): void
    {
        $cart = app(CartSessionService::class);
        $cart->removeItem($key);
        $this->dispatch('cartUpdated');
    }

    public function clearCart(): void
    {
        $cart = app(CartSessionService::class);
        $cart->clear();
        $this->dispatch('cartUpdated');
    }

    public function render()
    {
        $cart = app(CartSessionService::class);
        $cart->refreshPrices();
        $items = $cart->getItems();
        $subtotal = $cart->getSubtotal();
        $itemCount = $cart->getItemCount();
        $appliedCoupon = $cart->getCoupon();
        $discountAmount = $cart->getDiscountAmount();
        $subtotalAfterDiscount = $cart->getSubtotalAfterDiscount();
        $offerGroups = $cart->offerGroups();

        // Same calculation checkout charges: admin zone fees, seller overrides and each seller's free-delivery threshold
        $calculator = app(ShippingCalculatorService::class);
        $shippingByZone = [];
        foreach (ShippingCalculatorService::ZONES as $zone) {
            $shippingByZone[$zone] = $calculator->calculateShipping($items, $zone);
        }
        $insideDhakaShipping = $shippingByZone['inside_dhaka']['total_shipping'];

        $productImages = Product::query()
            ->with('primaryImage')
            ->whereIn('id', collect($items)->pluck('product_id')->unique())
            ->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => $product->primaryImage?->public_url]);

        return view('livewire.storefront.cart-component', [
            'productImages' => $productImages,
            'shippingByZone' => $shippingByZone,
            'insideDhakaShipping' => $insideDhakaShipping,
            'estimatedTotal' => round($subtotalAfterDiscount + $insideDhakaShipping, 2),
            'items' => $items,
            'subtotal' => $subtotal,
            'itemCount' => $itemCount,
            'appliedCoupon' => $appliedCoupon,
            'discountAmount' => $discountAmount,
            'subtotalAfterDiscount' => $subtotalAfterDiscount,
            'offerGroups' => $offerGroups,
            // Same sum as CartSessionService::cartSaving(), from the groups already worked out above
            'mixMatchSaving' => round(array_sum(array_column($offerGroups, 'saving')), 2),
            // Wholesale lots below their minimum, by product id; checkout refuses them, so say so here first (UX-7)
            'wholesaleShortfalls' => collect($cart->wholesaleMoqViolations())->keyBy('product_id')->all(),
        ]);
    }
}
