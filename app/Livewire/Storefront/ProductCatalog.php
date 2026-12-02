<?php

declare(strict_types=1);

namespace App\Livewire\Storefront;

use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\FlashSale;
use App\Models\MixMatchOffer;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\SalesChannel;
use App\Models\SellerProfile;
use App\Models\Wishlist;
use App\Services\Cart\CartSessionService;
use App\Services\Promotions\FlashSalePricing;
use App\Services\Promotions\MixMatchPricing;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.storefront')]
class ProductCatalog extends Component
{
    use WithPagination;

    /**
     * Storefront pages share one pagination look.
     */
    public function paginationView(): string
    {
        return 'components.storefront.pagination';
    }

    #[Url(as: 'search')]
    public string $search = '';

    #[Url(as: 'category')]
    public ?int $selectedCategoryId = null;

    #[Url(as: 'brand')]
    public ?int $selectedBrandId = null;

    #[Url(as: 'channel')]
    public string $channelFilter = 'all';

    #[Url(as: 'sort')]
    public string $sort = 'newest';

    #[Url(as: 'min_price')]
    public ?float $minPrice = null;

    #[Url(as: 'max_price')]
    public ?float $maxPrice = null;

    #[Url(as: 'flash_sale')]
    public bool $onlyFlashSale = false;

    #[Url(as: 'in_stock')]
    public bool $inStockOnly = false;

    #[Url(as: 'verified_only')]
    public bool $verifiedSupplierOnly = false;

    /** Mix & Match offer whose eligible products to list; ignored unless the offer is live. */
    #[Url(as: 'offer')]
    public ?int $offerId = null;

    public string $feedbackMessage = '';

    public string $errorMessage = '';

    public bool $showQuickView = false;

    public ?Product $quickViewProduct = null;

    public ?int $quickViewVariationId = null;

    public int $quickViewQuantity = 1;

    public string $quickViewActiveImageUrl = '';

    public function mount(): void
    {
        // Bind incoming request parameters if present
        if (request()->has('category')) {
            $this->selectedCategoryId = (int) request('category');
        }
        if (request()->has('search')) {
            $this->search = (string) request('search');
        }
    }

    public function openQuickView(int $productId): void
    {
        $this->resetMessages();
        $this->quickViewProduct = Product::with([
            'images',
            'category',
            'brand',
            'seller.sellerProfile',
            'retailPrice',
            'wholesalePrice',
            'prices',
            'variations.attributeValues.attribute',
        ])->sellable()->find($productId);

        if (! $this->quickViewProduct) {
            $this->errorMessage = 'Product not found.';
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);

            return;
        }

        $this->quickViewActiveImageUrl = $this->quickViewProduct->primaryImage?->public_url
            ?? $this->quickViewProduct->images->first()?->public_url
            ?? 'https://images.unsplash.com/photo-1593784991095-a205069470b6?w=800';

        $firstVariation = $this->quickViewProduct->variations->where('is_active', true)->first()
            ?? $this->quickViewProduct->variations->first();
        $this->quickViewVariationId = $firstVariation?->id;
        $this->quickViewQuantity = 1;
        $this->showQuickView = true;
    }

    public function closeQuickView(): void
    {
        $this->showQuickView = false;
        $this->quickViewProduct = null;
        $this->quickViewVariationId = null;
        $this->quickViewQuantity = 1;
        $this->quickViewActiveImageUrl = '';
    }

    public function selectQuickViewImage(string $url): void
    {
        $this->quickViewActiveImageUrl = $url;
    }

    public function selectQuickViewVariation(int $variationId): void
    {
        $this->quickViewVariationId = $variationId;
    }

    public function updateQuickViewQuantity(int $amount): void
    {
        $newQty = $this->quickViewQuantity + $amount;
        if ($newQty >= 1) {
            $this->quickViewQuantity = $newQty;
        }
    }

    public function quickViewAddToCart(CartSessionService $cart): void
    {
        if (! $this->quickViewProduct) {
            return;
        }

        if ($this->quickViewProduct->seller?->sellerProfile?->is_on_vacation) {
            $this->errorMessage = 'This merchant is on vacation mode and cannot accept orders right now.';
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);

            return;
        }

        try {
            $cart->addItem(
                productId: $this->quickViewProduct->id,
                variationId: $this->quickViewVariationId,
                channelSlug: SalesChannel::RETAIL,
                quantity: $this->quickViewQuantity
            );

            $this->feedbackMessage = "Added {$this->quickViewQuantity}x '{$this->quickViewProduct->title}' to your cart.";
            $this->dispatch('toast', message: $this->feedbackMessage, tone: 'success', cart: true);
            $this->dispatch('cartUpdated');
            $this->closeQuickView();
        } catch (Exception $e) {
            $this->errorMessage = $e->getMessage();
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);
        }
    }

    public function quickViewBuyNow(CartSessionService $cart): void
    {
        if (! $this->quickViewProduct) {
            return;
        }

        if ($this->quickViewProduct->seller?->sellerProfile?->is_on_vacation) {
            $this->errorMessage = 'This merchant is on vacation mode and cannot accept orders right now.';
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);

            return;
        }

        try {
            $cart->addItem(
                productId: $this->quickViewProduct->id,
                variationId: $this->quickViewVariationId,
                channelSlug: SalesChannel::RETAIL,
                quantity: $this->quickViewQuantity
            );

            $this->dispatch('cartUpdated');
            $this->redirect(route('checkout.index'));
        } catch (Exception $e) {
            $this->errorMessage = $e->getMessage();
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);
        }
    }

    public function selectCategory(?int $categoryId): void
    {
        $this->selectedCategoryId = ($this->selectedCategoryId === $categoryId) ? null : $categoryId;
        $this->resetPage();
    }

    public function selectBrand(?int $brandId): void
    {
        $this->selectedBrandId = ($this->selectedBrandId === $brandId) ? null : $brandId;
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedSelectedCategoryId(): void
    {
        $this->resetPage();
    }

    public function updatedSelectedBrandId(): void
    {
        $this->resetPage();
    }

    public function updatedChannelFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSort(): void
    {
        $this->resetPage();
    }

    public function updatedMinPrice(): void
    {
        $this->resetPage();
    }

    public function updatedMaxPrice(): void
    {
        $this->resetPage();
    }

    public function updatedOnlyFlashSale(): void
    {
        $this->resetPage();
    }

    public function updatedInStockOnly(): void
    {
        $this->resetPage();
    }

    public function updatedVerifiedSupplierOnly(): void
    {
        $this->resetPage();
    }

    public function updatedOfferId(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->selectedCategoryId = null;
        $this->selectedBrandId = null;
        $this->channelFilter = 'all';
        $this->sort = 'newest';
        $this->minPrice = null;
        $this->maxPrice = null;
        $this->onlyFlashSale = false;
        $this->inStockOnly = false;
        $this->verifiedSupplierOnly = false;
        $this->offerId = null;
        $this->resetPage();
    }

    public function toggleWishlist(int $productId): void
    {
        if (! auth()->check()) {
            session()->flash('error', 'Please sign in to save products to your wishlist.');
            $this->redirect(route('login'));

            return;
        }

        $userId = auth()->id();
        $existing = Wishlist::where('user_id', $userId)->where('product_id', $productId)->first();

        if ($existing) {
            $existing->delete();
            $this->feedbackMessage = 'Product removed from your Wishlist.';
            $this->dispatch('toast', message: $this->feedbackMessage, tone: 'success', cart: false);
        } elseif (! Product::sellable()->whereKey($productId)->exists()) {
            $this->errorMessage = 'This product is not available right now.';
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);
        } else {
            Wishlist::create([
                'user_id' => $userId,
                'product_id' => $productId,
            ]);
            $this->feedbackMessage = 'Product saved to your Wishlist!';
            $this->dispatch('toast', message: $this->feedbackMessage, tone: 'success', cart: false);
        }
    }

    public function quickAddToCart(int $productId): void
    {
        $this->resetMessages();

        $product = Product::with(['retailPrice', 'variations', 'seller.sellerProfile'])->find($productId);
        if (! $product) {
            $this->errorMessage = 'Product not found.';
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);

            return;
        }

        if ($product->seller?->sellerProfile?->is_on_vacation) {
            $this->errorMessage = 'This merchant is on vacation mode and cannot accept orders right now.';
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);

            return;
        }

        // If product has variations, redirect to PDP for exact specification selection
        if ($product->has_variations && $product->variations->count() > 1) {
            $this->redirect(route('catalog.show', $product->slug));

            return;
        }

        $variationId = $product->variations->first()?->id;

        $cart = app(CartSessionService::class);
        try {
            $cart->addItem(
                productId: $product->id,
                variationId: $variationId,
                channelSlug: SalesChannel::RETAIL,
                quantity: 1
            );

            $this->feedbackMessage = "Added '{$product->title}' to your cart.";
            $this->dispatch('toast', message: $this->feedbackMessage, tone: 'success', cart: true);
            $this->dispatch('cartUpdated');
        } catch (Exception $e) {
            $this->errorMessage = $e->getMessage();
            $this->dispatch('toast', message: $this->errorMessage, tone: 'error', cart: false);
        }
    }

    public function resetMessages(): void
    {
        $this->feedbackMessage = '';
        $this->errorMessage = '';
    }

    public function render()
    {
        $categories = Category::where('is_active', true)->whereNull('parent_id')->with('children')->orderBy('sort_order')->get();
        $brands = Brand::where('is_active', true)->orderBy('name')->get();
        $featuredSellers = SellerProfile::where('is_approved', true)
            ->whereHas('products', fn ($products) => $products->listable())
            ->with('user')
            ->withCount(['products' => fn ($products) => $products->listable()])
            ->take(4)
            ->get();
        $heroBanners = Banner::active()->forPosition('hero_slider')->get();
        $promoStripBanners = Banner::active()->forPosition('promo_strip')->get();

        // Top priority live campaign for the homepage section
        // Only a campaign with approved, sellable products earns the homepage slot
        $activeFlashSale = FlashSale::query()->live()
            ->whereHas('approvedProducts', fn ($products) => $products->listable())
            ->orderByDesc('is_featured')
            ->orderByDesc('display_priority')
            ->orderBy('ends_at')
            ->first();

        $liveCampaignsCount = FlashSale::query()->live()
            ->whereHas('approvedProducts', fn ($products) => $products->listable())
            ->count();

        $flashSaleProducts = $activeFlashSale
            ? $activeFlashSale->approvedProducts()
                ->listable()
                ->with(['seller.sellerProfile', 'category', 'brand', 'primaryImage', 'retailPrice', 'variations'])
                ->take(6)
                ->get()
            : collect();

        $flashDealStock = [];
        if ($flashSaleProducts->isNotEmpty()) {
            $flashDealStock = app(FlashSalePricing::class)->dealStockFor($flashSaleProducts);
        }

        // Featured Products Section
        $featuredProducts = Product::query()
            ->listable()
            ->featured()
            ->whereNotIn('id', $flashSaleProducts->pluck('id'))
            ->with(['seller.sellerProfile', 'category', 'brand', 'primaryImage', 'retailPrice', 'variations'])
            ->take(8)
            ->get();

        // Keep the featured grid to whole rows of four, so the section never ends on a half-empty row.
        if ($featuredProducts->count() > 4) {
            $featuredProducts = $featuredProducts->take(intdiv($featuredProducts->count(), 4) * 4);
        }

        $user = auth()->user();
        $isWholesaleUser = $user && $user->isWholesaleBuyer();
        $userWishlistIds = $user ? $user->wishlists()->pluck('product_id')->toArray() : [];

        // Main Query with filters & sorting
        $query = Product::query()
            ->listable()
            ->with([
                'seller.sellerProfile',
                'category',
                'brand',
                'salesChannel',
                'unit',
                'primaryImage',
                'prices.salesChannel',
                'retailPrice',
                'variations',
            ]);

        if ($this->search) {
            $like = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $term = '%'.$this->search.'%';
            $query->where(function ($q) use ($like, $term) {
                $q->where('title', $like, $term)
                    ->orWhere('sku', $like, $term)
                    ->orWhere('model_number', $like, $term)
                    ->orWhere('short_description', $like, $term)
                    ->orWhere('full_description', $like, $term)
                    ->orWhereHas('brand', fn ($b) => $b->where('name', $like, $term))
                    ->orWhereHas('category', fn ($c) => $c->where('name', $like, $term))
                    ->orWhereHas('seller.sellerProfile', fn ($s) => $s->where('store_name', $like, $term))
                    ->orWhereHas('variations', fn ($v) => $v->where('sku', $like, $term));
            });
        }

        if ($this->selectedCategoryId) {
            $query->where(function ($q) {
                $q->where('category_id', $this->selectedCategoryId)
                    ->orWhereHas('category', fn ($c) => $c->where('parent_id', $this->selectedCategoryId));
            });
        }

        if ($this->selectedBrandId) {
            $query->where('brand_id', $this->selectedBrandId);
        }

        $selectedOffer = $this->offerId
            ? MixMatchOffer::query()->live()->find($this->offerId)
            : null;
        if ($selectedOffer) {
            $query->whereIn('products.id', $selectedOffer->eligibleProductQuery()->select('products.id'));
        }

        if ($this->onlyFlashSale) {
            $query->flashSale();
        }

        if ($this->inStockOnly) {
            $query->whereHas('variations', function ($v) {
                $v->where('stock_quantity', '>', 0);
            });
        }

        if ($this->verifiedSupplierOnly) {
            $query->whereHas('seller.sellerProfile', function ($s) {
                $s->where('is_approved', true);
            });
        }

        if ($this->channelFilter !== 'all') {
            $query->whereHas('salesChannel', function ($q) {
                $q->where('slug', $this->channelFilter)
                    ->orWhere('slug', SalesChannel::BOTH);
            });
        }

        if (! is_null($this->minPrice)) {
            $query->where(function ($q) {
                $q->where('regular_price', '>=', $this->minPrice)
                    ->orWhereHas('prices', fn ($p) => $p->where('unit_price', '>=', $this->minPrice));
            });
        }

        if (! is_null($this->maxPrice)) {
            $query->where(function ($q) {
                $q->where('regular_price', '<=', $this->maxPrice)
                    ->orWhereHas('prices', fn ($p) => $p->where('unit_price', '<=', $this->maxPrice));
            });
        }

        // Sorting
        switch ($this->sort) {
            case 'price_asc':
                $query->orderBy('regular_price', 'asc')->orderBy('id', 'asc');
                break;
            case 'price_desc':
                $query->orderBy('regular_price', 'desc')->orderBy('id', 'desc');
                break;
            case 'popularity':
                $query->orderBy('views_count', 'desc')->orderBy('sales_count', 'desc');
                break;
            case 'discount':
                $this->orderByRetailDiscount($query);
                break;
            case 'newest':
            default:
                $query->latest();
                break;
        }

        $products = $query->paginate(12);

        app(FlashSalePricing::class)->primeFor([...$flashSaleProducts, ...$featuredProducts, ...$products->items()]);
        app(MixMatchPricing::class)->primeFor([...$flashSaleProducts, ...$featuredProducts, ...$products->items()]);

        // Determine if customer is filtering/searching or viewing standard homepage
        $isFiltering = ! empty($this->search)
            || ! is_null($this->selectedCategoryId)
            || ! is_null($this->selectedBrandId)
            || $this->channelFilter !== 'all'
            || ! is_null($this->minPrice)
            || ! is_null($this->maxPrice)
            || $this->onlyFlashSale
            || $this->inStockOnly
            || $this->verifiedSupplierOnly
            || $selectedOffer !== null;

        return view('livewire.storefront.product-catalog', [
            'products' => $products,
            'categories' => $categories,
            'brands' => $brands,
            'featuredSellers' => $featuredSellers,
            'isWholesaleUser' => $isWholesaleUser,
            'isWholesalePending' => (bool) $user?->isWholesalePending(),
            'heroBanners' => $heroBanners,
            'promoStripBanners' => $promoStripBanners,
            'activeFlashSale' => $activeFlashSale,
            'liveCampaignsCount' => $liveCampaignsCount,
            'flashSaleProducts' => $flashSaleProducts,
            'flashDealStock' => $flashDealStock,
            'flashSaleEndsAt' => $activeFlashSale?->ends_at,
            'featuredProducts' => $featuredProducts,
            'userWishlistIds' => $userWishlistIds,
            'isFiltering' => $isFiltering,
            'selectedOffer' => $selectedOffer,
            'categoryOffers' => $this->categoryOffers(),
        ]);
    }

    /**
     * Live category offers for the chosen category (or its sub-categories), one per banner line, at most three.
     *
     * @return Collection<int, MixMatchOffer>
     */
    private function categoryOffers(): Collection
    {
        if (! $this->selectedCategoryId) {
            return new Collection;
        }

        return MixMatchOffer::query()
            ->live()
            ->where('scope', MixMatchOffer::SCOPE_CATEGORY)
            ->where(function (Builder $category): void {
                $category->where('category_id', $this->selectedCategoryId)
                    ->orWhereHas('category', fn (Builder $parent): Builder => $parent->where('parent_id', $this->selectedCategoryId));
            })
            ->whereHas('tiers')
            ->with(['seller.sellerProfile', 'category', 'tiers'])
            ->orderBy('reviewed_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (MixMatchOffer $offer): bool => $offer->eligibleProductQuery()->listable()->exists())
            ->take(3)
            ->values();
    }

    /**
     * Biggest saving of the shop price against the list (regular) price first. Campaign prices are left out of the sort.
     *
     * @param  Builder<Product>  $query
     */
    private function orderByRetailDiscount(Builder $query): void
    {
        $retailPrice = ProductPrice::query()
            ->select('unit_price')
            ->whereColumn('product_prices.product_id', 'products.id')
            ->whereNull('product_prices.variation_id')
            ->whereHas('salesChannel', fn (Builder $channel): Builder => $channel->where('slug', SalesChannel::RETAIL))
            ->orderBy('product_prices.min_quantity')
            ->limit(1);

        $query->orderByRaw(
            "(CASE WHEN products.regular_price > 0 THEN ((products.regular_price - COALESCE(({$retailPrice->toSql()}), products.regular_price)) / products.regular_price) ELSE 0 END) DESC",
            $retailPrice->getBindings(),
        )->orderBy('products.id', 'desc');
    }
}
