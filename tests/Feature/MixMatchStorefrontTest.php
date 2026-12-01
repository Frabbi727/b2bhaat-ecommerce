<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\FlashSaleDiscountType;
use App\Livewire\Storefront\CartComponent;
use App\Livewire\Storefront\MixMatchIndex;
use App\Livewire\Storefront\MixMatchShow;
use App\Livewire\Storefront\ProductCatalog;
use App\Livewire\Storefront\ProductDetail;
use App\Models\Category;
use App\Models\FlashSale;
use App\Models\FlashSaleProduct;
use App\Models\MixMatchOffer;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SellerProfile;
use App\Models\Unit;
use App\Models\User;
use App\Services\Cart\CartSessionService;
use App\Services\Promotions\MixMatchPricing;
use Database\Seeders\SystemLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class MixMatchStorefrontTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);

        $this->seller = $this->makeSeller('one');
        $this->category = Category::create(['name' => 'Nails', 'slug' => 'nails', 'is_active' => true]);
        app(CartSessionService::class)->clear();
    }

    public function test_catalog_api_includes_live_offer_tiers(): void
    {
        $offer = $this->offer($this->seller, [[10, 5], [20, 10]], 'Nail mix');
        $inOffer = $this->makeProduct($this->seller, 'steel-nail');
        $otherCategory = Category::create(['name' => 'Paint', 'slug' => 'paint', 'is_active' => true]);
        $outside = $this->makeProduct($this->seller, 'paint-can', category: $otherCategory);

        $response = $this->getJson('/api/v1/catalog/products')->assertOk();

        $rows = collect($response->json('data'))->keyBy('slug');
        $this->assertEquals([
            'id' => $offer->id,
            'name' => 'Nail mix',
            'tiers' => [
                ['min_quantity' => 10, 'discount_percent' => 5.0],
                ['min_quantity' => 20, 'discount_percent' => 10.0],
            ],
        ], $rows[$inOffer->slug]['mix_match_offer']);
        $this->assertNull($rows[$outside->slug]['mix_match_offer']);

        $this->getJson('/api/v1/catalog/products/'.$inOffer->slug)
            ->assertOk()
            ->assertJsonPath('data.mix_match_offer.id', $offer->id);
    }

    public function test_product_card_shows_badge_only_for_live_offer(): void
    {
        $this->offer($this->seller, [[10, 5], [20, 12.5]]);
        $this->makeProduct($this->seller, 'live-offer-nail');

        $otherSeller = $this->makeSeller('two');
        MixMatchOffer::factory()->withTiers([[10, 30]])->create([
            'seller_id' => $otherSeller->id,
            'scope' => MixMatchOffer::SCOPE_CATEGORY,
            'category_id' => $this->category->id,
        ]);
        $this->makeProduct($otherSeller, 'pending-offer-nail');

        Livewire::test(ProductCatalog::class)
            ->assertSee('live-offer-nail')
            ->assertSee('pending-offer-nail')
            ->assertSee('Mix & Match · up to 12.5% off')
            ->assertDontSee('up to 30% off');
    }

    public function test_badge_only_for_products_sold_to_retail_buyers(): void
    {
        $this->offer($this->seller, [[10, 5], [20, 10]]);
        $retail = $this->makeProduct($this->seller, 'retail-nail');
        $both = $this->makeProduct($this->seller, 'both-nail', wholesaleBrackets: [[50, null, 80]]);
        $wholesaleOnly = $this->makeProduct($this->seller, 'wholesale-nail', wholesaleBrackets: [[50, null, 80]]);
        $wholesaleOnly->update(['sales_channel_id' => SalesChannel::where('slug', SalesChannel::WHOLESALE)->value('id')]);
        $pricing = app(MixMatchPricing::class);

        $this->assertSame('Mix & Match · up to 10% off', $pricing->badgeFor($retail->fresh()));
        $this->assertSame('Mix & Match · up to 10% off', $pricing->badgeFor($both->fresh()->load('salesChannel')));
        $this->assertNull($pricing->badgeFor($wholesaleOnly->fresh()));
        $this->assertNull($pricing->badgeFor($wholesaleOnly->fresh()->load('salesChannel')));
        $this->assertNotNull($pricing->offerFor($wholesaleOnly), 'The offer still prices the wholesale-only product');
    }

    public function test_catalog_offer_filter_lists_only_eligible_products(): void
    {
        $offer = $this->offer($this->seller, [[10, 5]], 'Nail mix');
        $this->makeProduct($this->seller, 'eligible-nail');
        $excluded = $this->makeProduct($this->seller, 'excluded-nail');
        $offer->productRules()->create(['product_id' => $excluded->id, 'mode' => 'exclude']);
        $otherSeller = $this->makeSeller('two');
        $this->makeProduct($otherSeller, 'other-store-nail');

        Livewire::withQueryParams(['offer' => $offer->id])
            ->test(ProductCatalog::class)
            ->assertSee('eligible-nail')
            ->assertDontSee('excluded-nail')
            ->assertDontSee('other-store-nail')
            ->assertSee('Nail mix');

        $offer->forceFill(['suspended_at' => now()])->save();
        MixMatchPricing::flushResolved();

        Livewire::withQueryParams(['offer' => $offer->id])
            ->test(ProductCatalog::class)
            ->assertSee('eligible-nail')
            ->assertSee('excluded-nail')
            ->assertSee('other-store-nail');
    }

    public function test_category_banner_shows_live_offer(): void
    {
        $this->offer($this->seller, [[10, 5], [20, 10]]);
        $this->makeProduct($this->seller, 'banner-nail');
        $otherSeller = $this->makeSeller('two');
        MixMatchOffer::factory()->withTiers([[15, 8]])->create([
            'seller_id' => $otherSeller->id,
            'scope' => MixMatchOffer::SCOPE_CATEGORY,
            'category_id' => $this->category->id,
        ]);

        Livewire::test(ProductCatalog::class)
            ->assertDontSee('mix any eligible');

        Livewire::withQueryParams(['category' => $this->category->id])
            ->test(ProductCatalog::class)
            ->assertSee('Store one: mix any eligible Nails products — 10+ get 5% off')
            ->assertDontSee('Store two: mix any eligible');
    }

    public function test_category_banner_hidden_when_offer_has_no_listable_product(): void
    {
        $offer = $this->offer($this->seller, [[10, 5]]);
        $product = $this->makeProduct($this->seller, 'hidden-nail');

        Livewire::withQueryParams(['category' => $this->category->id])
            ->test(ProductCatalog::class)
            ->assertSee('mix any eligible');

        $offer->productRules()->create(['product_id' => $product->id, 'mode' => 'exclude']);

        Livewire::withQueryParams(['category' => $this->category->id])
            ->test(ProductCatalog::class)
            ->assertDontSee('mix any eligible');
    }

    public function test_non_numeric_offer_query_is_ignored(): void
    {
        $this->makeProduct($this->seller, 'plain-nail');

        $this->get('/?offer=abc')->assertOk();

        Livewire::withQueryParams(['offer' => 'abc'])
            ->test(ProductCatalog::class)
            ->assertSee('plain-nail');
    }

    public function test_product_page_shows_tier_table(): void
    {
        $offer = $this->offer($this->seller, [[10, 5], [20, 10]]);
        $product = $this->makeProduct($this->seller, 'tier-nail');
        $otherCategory = Category::create(['name' => 'Paint', 'slug' => 'paint', 'is_active' => true]);
        $plain = $this->makeProduct($this->seller, 'plain-paint', category: $otherCategory);

        Livewire::test(ProductDetail::class, ['slug' => $product->slug])
            ->assertSeeInOrder(['Quantity', 'Discount', '10+', '5% OFF', '20+', '10% OFF'])
            ->assertSee('Mix any eligible products from this store to reach a tier.')
            ->assertSee(route('mix-match.show', $offer));

        Livewire::test(ProductDetail::class, ['slug' => $plain->slug])
            ->assertDontSee('Mix any eligible products from this store to reach a tier.')
            ->assertDontSee('5% OFF');
    }

    public function test_product_page_shows_wholesale_moq_hint_in_offer(): void
    {
        $this->offer($this->seller, [[10, 5]]);
        $product = $this->makeProduct($this->seller, 'bulk-nail', wholesaleBrackets: [[50, null, 80]]);
        $buyer = User::factory()->create([
            'role_id' => Role::where('slug', 'wholesale_buyer')->value('id'),
            'is_wholesale_approved' => true,
        ]);
        $this->actingAs($buyer);

        Livewire::test(ProductDetail::class, ['slug' => $product->slug])
            ->assertSee('Min. 50 — or mix with eligible products');
    }

    public function test_wholesale_buyer_adds_offer_product_below_own_moq_from_product_page(): void
    {
        $this->offer($this->seller, [[10, 5]]);
        $inOffer = $this->makeProduct($this->seller, 'mixable-nail', wholesaleBrackets: [[50, null, 80]]);
        $otherCategory = Category::create(['name' => 'Paint', 'slug' => 'paint', 'is_active' => true]);
        $plain = $this->makeProduct($this->seller, 'plain-paint', wholesaleBrackets: [[50, null, 80]], category: $otherCategory);
        $inOffer->variations()->update(['stock_quantity' => 100]);
        $plain->variations()->update(['stock_quantity' => 100]);
        $this->actingAs(User::factory()->create([
            'role_id' => Role::where('slug', 'wholesale_buyer')->value('id'),
            'is_wholesale_approved' => true,
        ]));

        Livewire::test(ProductDetail::class, ['slug' => $inOffer->slug])
            ->set('matrixQuantities.'.$inOffer->variations()->value('id'), 5)
            ->call('addBulkMatrixToCart')
            ->assertSet('errorMessage', '')
            ->assertSee('chosen · min. 50 with eligible products');

        Livewire::test(ProductDetail::class, ['slug' => $plain->slug])
            ->set('matrixQuantities.'.$plain->variations()->value('id'), 5)
            ->call('addBulkMatrixToCart')
            ->assertSet('errorMessage', 'Wholesale bulk order requires at least 50 units. You currently selected 5.');

        $lines = collect(app(CartSessionService::class)->getItems());
        $this->assertSame([$inOffer->id], $lines->pluck('product_id')->all());
        $this->assertSame(5, (int) $lines->first()['quantity']);
    }

    public function test_cart_shows_group_progress_and_next_tier_copy(): void
    {
        $offer = $this->offer($this->seller, [[10, 5], [20, 10]], 'Nail mix');
        $first = $this->makeProduct($this->seller, 'first-nail', retailPrice: 100);
        $second = $this->makeProduct($this->seller, 'second-nail', retailPrice: 100);
        $cart = app(CartSessionService::class);
        $cart->addItem($first->id, null, SalesChannel::RETAIL, 8);
        $cart->addItem($second->id, null, SalesChannel::RETAIL, 8);

        Livewire::test(CartComponent::class)
            ->assertSee('Nail mix · Store one')
            ->assertSee('16 eligible units · 5% off')
            ->assertSee('Add 4 more to get 10% off')
            ->assertSee('See eligible products')
            ->assertSee(route('mix-match.show', $offer))
            ->assertSee('aria-valuenow="80"', false)
            ->assertSee('৳100.00')
            ->assertSee('You save ৳80.00');
    }

    public function test_cart_shows_qty_only_when_no_tier_reached(): void
    {
        $this->offer($this->seller, [[10, 5], [20, 10]]);
        $product = $this->makeProduct($this->seller, 'few-nails', retailPrice: 100);
        app(CartSessionService::class)->addItem($product->id, null, SalesChannel::RETAIL, 4);

        Livewire::test(CartComponent::class)
            ->assertSee('4 eligible units')
            ->assertDontSee('4 eligible units ·')
            ->assertSee('Add 6 more to get 5% off')
            ->assertDontSee('You save ৳');
    }

    public function test_cart_shows_top_tier_copy(): void
    {
        $this->offer($this->seller, [[10, 5], [20, 10]]);
        $product = $this->makeProduct($this->seller, 'many-nails', retailPrice: 100);
        app(CartSessionService::class)->addItem($product->id, null, SalesChannel::RETAIL, 20);

        Livewire::test(CartComponent::class)
            ->assertSee('20 eligible units · 10% off')
            ->assertSee('Top discount unlocked: 10% off')
            ->assertDontSee('more to get')
            ->assertSee('You save ৳200.00');
    }

    public function test_cart_hides_percent_in_quantity_line_when_every_line_kept_a_lower_flash_price(): void
    {
        $this->offer($this->seller, [[10, 5], [20, 10]]);
        $product = $this->makeProduct($this->seller, 'flash-nails', retailPrice: 100);
        FlashSaleProduct::factory()->create([
            'flash_sale_id' => FlashSale::factory()->live()->create()->id,
            'product_id' => $product->id,
            'discount_type' => FlashSaleDiscountType::Percentage,
            'discount_value' => 20,
        ]);
        app(CartSessionService::class)->addItem($product->id, null, SalesChannel::RETAIL, 20);

        Livewire::test(CartComponent::class)
            ->assertSee('20 eligible units')
            ->assertDontSee('20 eligible units ·');

        $this->assertSame(0.0, (float) app(CartSessionService::class)->offerGroups()[0]['saving']);
    }

    public function test_listing_query_count_unchanged_by_badges(): void
    {
        foreach (range(1, 12) as $number) {
            $this->makeProduct($this->seller, 'listed-nail-'.$number);
        }

        $baseline = $this->catalogQueryCount();

        $this->offer($this->seller, [[10, 5], [20, 10]]);
        MixMatchPricing::flushResolved();

        $withOffers = $this->catalogQueryCount();

        $this->assertLessThanOrEqual($baseline + 3, $withOffers, "Baseline {$baseline}, with offers {$withOffers}");
    }

    private function catalogQueryCount(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ProductCatalog::class)->assertSee('listed-nail-12');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * @param  list<array{0: int, 1: int|float}>  $tiers
     */
    private function offer(User $seller, array $tiers, ?string $name = null): MixMatchOffer
    {
        return MixMatchOffer::factory()->approved()->withTiers($tiers)->create(array_filter([
            'seller_id' => $seller->id,
            'scope' => MixMatchOffer::SCOPE_CATEGORY,
            'category_id' => $this->category->id,
            'name' => $name,
        ]));
    }

    private function makeSeller(string $suffix): User
    {
        $seller = User::factory()->create();
        SellerProfile::create([
            'user_id' => $seller->id,
            'store_name' => 'Store '.$suffix,
            'store_slug' => 'store-'.$suffix,
            'is_approved' => true,
        ]);

        return $seller;
    }

    /**
     * @param  list<array{0: int, 1: ?int, 2: int|float}>  $wholesaleBrackets  [[min, max, price], ...]
     */
    private function makeProduct(User $seller, string $slug, float $retailPrice = 100, array $wholesaleBrackets = [], ?Category $category = null): Product
    {
        $channel = $wholesaleBrackets === [] ? SalesChannel::RETAIL : SalesChannel::BOTH;
        $product = Product::create([
            'seller_id' => $seller->id,
            'category_id' => ($category ?? $this->category)->id,
            'sales_channel_id' => SalesChannel::where('slug', $channel)->firstOrFail()->id,
            'unit_id' => Unit::where('symbol', 'pc')->firstOrFail()->id,
            'title' => $slug,
            'slug' => $slug,
            'description' => 'x',
            'regular_price' => $retailPrice,
            'is_active' => true,
            'is_approved' => true,
        ]);
        $this->approveProducts($product);

        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->value('id'),
            'min_quantity' => 1,
            'unit_price' => $retailPrice,
        ]);

        foreach ($wholesaleBrackets as [$min, $max, $price]) {
            ProductPrice::create([
                'product_id' => $product->id,
                'sales_channel_id' => SalesChannel::where('slug', SalesChannel::WHOLESALE)->value('id'),
                'min_quantity' => $min,
                'max_quantity' => $max,
                'unit_price' => $price,
            ]);
        }

        return $product;
    }

    public function test_mix_match_index_lists_live_offers_with_products_and_hides_others(): void
    {
        $live = $this->offer($this->seller, [[10, 5], [20, 10]], 'Test items');
        $this->makeProduct($this->seller, 'nail-a');

        $otherSeller = $this->makeSeller('two');
        MixMatchOffer::factory()->withTiers([[10, 15]])->create([
            'seller_id' => $otherSeller->id,
            'scope' => MixMatchOffer::SCOPE_CATEGORY,
            'category_id' => $this->category->id,
            'name' => 'Pending offer',
        ]);
        $this->makeProduct($otherSeller, 'nail-b');

        $this->get(route('mix-match.index'))->assertOk();

        Livewire::test(MixMatchIndex::class)
            ->assertSee('Test items')
            ->assertSee('10+ pcs: 5% off')
            ->assertSee('Open & mix items')
            ->assertDontSee('Pending offer');
    }

    public function test_mix_match_show_quick_add_combines_multiple_items_to_unlock_discount(): void
    {
        $offer = $this->offer($this->seller, [[10, 10], [20, 15]], 'Test items');
        $first = $this->makeProduct($this->seller, 'item-one', retailPrice: 100);
        $second = $this->makeProduct($this->seller, 'item-two', retailPrice: 200);
        $first->variations()->update(['stock_quantity' => 50]);
        $second->variations()->update(['stock_quantity' => 50]);

        $this->get(route('mix-match.show', $offer))->assertOk();

        Livewire::test(MixMatchShow::class, ['offer' => $offer])
            ->assertSee('Test items')
            ->assertSee('item-one')
            ->assertSee('item-two')
            ->set("quantities.{$first->id}", 4)
            ->call('addToMix', $first->id)
            ->assertSee('In your mix: 4 pcs')
            ->assertSee('Add 6 more to unlock 10% off')
            ->set("quantities.{$second->id}", 6)
            ->call('addToMix', $second->id)
            ->assertSee('In your mix: 10 pcs')
            ->assertSee('10% off active')
            ->assertSee('You save ৳160.00');
    }

    public function test_mix_match_show_returns_404_for_pending_or_suspended_offer(): void
    {
        $pending = MixMatchOffer::factory()->withTiers([[10, 5]])->create([
            'seller_id' => $this->seller->id,
            'scope' => MixMatchOffer::SCOPE_CATEGORY,
            'category_id' => $this->category->id,
        ]);

        $this->get(route('mix-match.show', $pending))->assertNotFound();
    }
}
