<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\FlashSaleDiscountType;
use App\Models\Category;
use App\Models\FlashSale;
use App\Models\FlashSaleProduct;
use App\Models\MixMatchOffer;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\SalesChannel;
use App\Models\SellerProfile;
use App\Models\Unit;
use App\Models\User;
use App\Services\Cart\CartSessionService;
use Database\Seeders\SystemLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class MixMatchCartPricingTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected Category $category;

    protected CartSessionService $cart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);

        $this->seller = $this->makeSeller('one');
        $this->category = Category::create(['name' => 'Hardware', 'slug' => 'hardware', 'is_active' => true]);
        $this->cart = app(CartSessionService::class);
        $this->cart->clear();
    }

    public function test_spec_example_four_products_twenty_units_get_ten_percent(): void
    {
        $this->offer($this->seller, [[11, 10], [21, 15], [51, 20], [101, 25]], 'Nails offer');
        $concrete = $this->makeProduct($this->seller, 'concrete', retailPrice: 100);
        $iron = $this->makeProduct($this->seller, 'iron', retailPrice: 120);
        $roofing = $this->makeProduct($this->seller, 'roofing', retailPrice: 80);
        $wire = $this->makeProduct($this->seller, 'wire', retailPrice: 150);

        $this->add($concrete, 5);
        $this->add($iron, 5);
        $this->add($roofing, 4);
        $this->add($wire, 6);

        $this->assertLinePrice($concrete, 90.00, 10.0);
        $this->assertLinePrice($iron, 108.00, 10.0);
        $this->assertLinePrice($roofing, 72.00, 10.0);
        $this->assertLinePrice($wire, 135.00, 10.0);
        $this->assertSame(100.00, (float) $this->line($concrete)['original_unit_price']);

        $groups = $this->cart->offerGroups();
        $this->assertCount(1, $groups);
        $this->assertSame('Nails offer', $groups[0]['name']);
        $this->assertSame('Store one', $groups[0]['seller_name']);
        $this->assertSame(SalesChannel::RETAIL, $groups[0]['channel']);
        $this->assertSame(20, $groups[0]['quantity']);
        $this->assertSame(10.0, $groups[0]['percent']);
        $this->assertSame(21, $groups[0]['next_min_quantity']);
        $this->assertSame(15.0, $groups[0]['next_percent']);
        $this->assertSame(1, $groups[0]['units_to_next']);
        $this->assertEqualsWithDelta(232.00, $groups[0]['saving'], 0.001);
        $this->assertEqualsWithDelta(232.00, $this->cart->cartSaving(), 0.001);
    }

    public function test_dropping_below_tier_reprices_all_lines(): void
    {
        $this->offer($this->seller, $this->ladder());
        $first = $this->makeProduct($this->seller, 'first', retailPrice: 100);
        $second = $this->makeProduct($this->seller, 'second', retailPrice: 100);

        $this->add($first, 10);
        $this->add($second, 10);
        $this->assertLinePrice($first, 90.00, 10.0);

        $this->cart->removeItem($this->key($second));

        $this->assertLinePrice($first, 95.00, 5.0);
        $this->assertSame(10, $this->cart->offerGroups()[0]['quantity']);
    }

    public function test_two_sellers_never_combine(): void
    {
        $otherSeller = $this->makeSeller('two');
        $this->offer($this->seller, $this->ladder());
        $this->offer($otherSeller, $this->ladder());
        $mine = $this->makeProduct($this->seller, 'mine', retailPrice: 100);
        $theirs = $this->makeProduct($otherSeller, 'theirs', retailPrice: 100);

        $this->add($mine, 10);
        $this->add($theirs, 10);

        $this->assertLinePrice($mine, 95.00, 5.0);
        $this->assertLinePrice($theirs, 95.00, 5.0);
        $groups = $this->cart->offerGroups();
        $this->assertCount(2, $groups);
        $this->assertSame([10, 10], array_column($groups, 'quantity'));
    }

    public function test_non_eligible_line_not_discounted_or_counted(): void
    {
        $this->offer($this->seller, $this->ladder());
        $eligible = $this->makeProduct($this->seller, 'eligible', retailPrice: 100);
        $otherCategory = Category::create(['name' => 'Paint', 'slug' => 'paint', 'is_active' => true]);
        $outside = $this->makeProduct($this->seller, 'outside', retailPrice: 100, category: $otherCategory);

        $this->add($eligible, 5);
        $this->add($outside, 15);

        $this->assertLinePrice($eligible, 100.00, null);
        $this->assertSame($this->offerId(), $this->line($eligible)['mix_match_offer_id']);
        $this->assertLinePrice($outside, 100.00, null);
        $this->assertNull($this->line($outside)['mix_match_offer_id']);
        $this->assertSame(5, $this->cart->offerGroups()[0]['quantity']);
        $this->assertSame(0.0, $this->cart->offerGroups()[0]['percent']);
        $this->assertSame(5, $this->cart->offerGroups()[0]['units_to_next']);
    }

    public function test_retail_and_wholesale_lines_of_same_offer_are_counted_separately(): void
    {
        $this->offer($this->seller, $this->ladder());
        $product = $this->makeProduct($this->seller, 'both', retailPrice: 100, wholesaleBrackets: [[10, null, 80]]);

        $this->add($product, 10);
        $this->add($product, 10, SalesChannel::WHOLESALE);

        $this->assertLinePrice($product, 95.00, 5.0);
        $this->assertLinePrice($product, 76.00, 5.0, SalesChannel::WHOLESALE);
        $groups = $this->cart->offerGroups();
        $this->assertCount(2, $groups);
        $this->assertSame([10, 10], array_column($groups, 'quantity'));
        $this->assertEqualsCanonicalizing([SalesChannel::RETAIL, SalesChannel::WHOLESALE], array_column($groups, 'channel'));
    }

    public function test_wholesale_base_is_own_lot_bracket(): void
    {
        $this->offer($this->seller, [[100, 20]]);
        $small = $this->makeProduct($this->seller, 'small', wholesaleBrackets: [[50, 99, 110], [100, 249, 95]]);
        $large = $this->makeProduct($this->seller, 'large', wholesaleBrackets: [[1, null, 100]]);

        $this->add($large, 115, SalesChannel::WHOLESALE);
        $this->add($small, 5, SalesChannel::WHOLESALE);

        $this->assertLinePrice($small, 88.00, 20.0, SalesChannel::WHOLESALE);
        $this->assertSame(110.00, (float) $this->line($small, SalesChannel::WHOLESALE)['original_unit_price']);
        $this->assertSame(5, $this->line($small, SalesChannel::WHOLESALE)['lot_quantity']);
        $this->assertLinePrice($large, 80.00, 20.0, SalesChannel::WHOLESALE);
    }

    public function test_wholesale_add_below_own_moq_allowed_when_in_offer_and_group_meets_moq_at_checkout(): void
    {
        $this->offer($this->seller, $this->ladder());
        $small = $this->makeProduct($this->seller, 'small', wholesaleBrackets: [[50, 99, 110], [100, 249, 95]]);
        $other = $this->makeProduct($this->seller, 'other', wholesaleBrackets: [[50, null, 100]]);

        $this->add($small, 5, SalesChannel::WHOLESALE);
        $this->add($other, 50, SalesChannel::WHOLESALE);
        $this->assertSame([], $this->cart->wholesaleMoqViolations());

        $this->cart->updateQuantity($this->key($other, SalesChannel::WHOLESALE), 40);

        $violations = $this->cart->wholesaleMoqViolations();
        $this->assertEqualsCanonicalizing([$small->id, $other->id], array_column($violations, 'product_id'));
    }

    public function test_flash_price_lower_wins_and_line_still_counts(): void
    {
        $this->offer($this->seller, $this->ladder());
        $flashWins = $this->makeProduct($this->seller, 'flash-wins', retailPrice: 100);
        $offerWins = $this->makeProduct($this->seller, 'offer-wins', retailPrice: 100);
        $this->flashSale($flashWins, 20);
        $this->flashSale($offerWins, 5);

        $this->add($flashWins, 10);
        $this->add($offerWins, 10);

        $flashLine = $this->line($flashWins);
        $this->assertSame(80.00, (float) $flashLine['unit_price']);
        $this->assertNotNull($flashLine['flash_sale_product_id']);
        $this->assertNull($flashLine['mix_match_percent']);
        $this->assertSame($this->offerId(), $flashLine['mix_match_offer_id']);

        $this->assertLinePrice($offerWins, 90.00, 10.0);
        $this->assertNull($this->line($offerWins)['flash_sale_product_id']);
        $this->assertSame(20, $this->cart->offerGroups()[0]['quantity']);
    }

    public function test_quoted_line_neither_counts_nor_discounts(): void
    {
        $this->offer($this->seller, $this->ladder());
        $quoted = $this->makeProduct($this->seller, 'quoted', wholesaleBrackets: [[1, null, 100]]);
        $normal = $this->makeProduct($this->seller, 'normal', wholesaleBrackets: [[1, null, 100]]);

        $this->cart->addItem($quoted->id, null, SalesChannel::WHOLESALE, 50, overrideUnitPrice: 70, rfqId: 7);
        $this->add($normal, 10, SalesChannel::WHOLESALE);

        $quotedLine = collect($this->cart->getItems())->firstWhere('is_quoted', true);
        $this->assertSame(70.0, (float) $quotedLine['unit_price']);
        $this->assertNull($quotedLine['mix_match_offer_id']);
        $this->assertNull($quotedLine['mix_match_percent']);
        $this->assertLinePrice($normal, 95.00, 5.0, SalesChannel::WHOLESALE);
        $this->assertSame(10, $this->cart->offerGroups()[0]['quantity']);
    }

    public function test_suspended_seller_lines_do_not_count(): void
    {
        $this->offer($this->seller, $this->ladder());
        $first = $this->makeProduct($this->seller, 'first', retailPrice: 100);
        $second = $this->makeProduct($this->seller, 'second', retailPrice: 100);
        $this->add($first, 10);
        $this->add($second, 10);
        $this->assertLinePrice($first, 90.00, 10.0);

        $this->seller->sellerProfile()->update(['monetization_status' => 'suspended']);
        $this->cart->refreshPrices();

        $this->assertLinePrice($first, 100.00, null);
        $this->assertNull($this->line($first)['mix_match_offer_id']);
        $this->assertSame([], $this->cart->offerGroups());
    }

    public function test_legacy_session_lines_reprice_without_offer_keys(): void
    {
        $this->offer($this->seller, $this->ladder());
        $first = $this->makeProduct($this->seller, 'first', retailPrice: 100);
        $second = $this->makeProduct($this->seller, 'second', retailPrice: 100);
        Session::put('b2bhaat_cart_items', [
            $this->key($first) => $this->legacyLine($first, 10),
            $this->key($second) => $this->legacyLine($second, 10),
        ]);

        $titles = $this->cart->refreshPrices();

        $this->assertEqualsCanonicalizing(['first', 'second'], $titles);
        $line = $this->line($first);
        $this->assertArrayHasKey('mix_match_offer_id', $line);
        $this->assertArrayHasKey('mix_match_percent', $line);
        $this->assertLinePrice($first, 90.00, 10.0);
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function ladder(): array
    {
        return [[10, 5], [20, 10], [50, 15], [100, 20]];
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

    private function offerId(): int
    {
        return (int) MixMatchOffer::query()->value('id');
    }

    private function flashSale(Product $product, float $percent): void
    {
        FlashSaleProduct::factory()->create([
            'flash_sale_id' => FlashSale::factory()->live()->create()->id,
            'product_id' => $product->id,
            'discount_type' => FlashSaleDiscountType::Percentage,
            'discount_value' => $percent,
        ]);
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
    private function makeProduct(User $seller, string $slug, ?float $retailPrice = null, array $wholesaleBrackets = [], ?Category $category = null): Product
    {
        $product = Product::create([
            'seller_id' => $seller->id,
            'category_id' => ($category ?? $this->category)->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->firstOrFail()->id,
            'unit_id' => Unit::where('symbol', 'pc')->firstOrFail()->id,
            'title' => $slug,
            'slug' => $slug,
            'description' => 'x',
            'is_active' => true,
            'is_approved' => true,
        ]);
        $this->approveProducts($product);

        if ($retailPrice !== null) {
            ProductPrice::create([
                'product_id' => $product->id,
                'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->value('id'),
                'min_quantity' => 1,
                'unit_price' => $retailPrice,
            ]);
        }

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

    private function add(Product $product, int $quantity, string $channel = SalesChannel::RETAIL): void
    {
        $this->cart->addItem($product->id, null, $channel, $quantity);
    }

    private function key(Product $product, string $channel = SalesChannel::RETAIL): string
    {
        return "{$product->id}_{$product->variations()->value('id')}_{$channel}";
    }

    /**
     * @return array<string, mixed>
     */
    private function line(Product $product, string $channel = SalesChannel::RETAIL): array
    {
        return $this->cart->getItems()[$this->key($product, $channel)];
    }

    private function assertLinePrice(Product $product, float $unitPrice, ?float $percent, string $channel = SalesChannel::RETAIL): void
    {
        $line = $this->line($product, $channel);
        $this->assertEqualsWithDelta($unitPrice, (float) $line['unit_price'], 0.001, "{$product->title} {$channel} unit price");
        $this->assertSame($percent, $line['mix_match_percent'], "{$product->title} {$channel} offer percent");
    }

    /**
     * A cart line as stored before Mix & Match existed (no offer keys), at a stale price.
     *
     * @return array<string, mixed>
     */
    private function legacyLine(Product $product, int $quantity): array
    {
        $variationId = $product->variations()->value('id');

        return [
            'key' => $this->key($product),
            'product_id' => $product->id,
            'product_title' => $product->title,
            'product_slug' => $product->slug,
            'variation_id' => $variationId,
            'variation_sku' => 'SKU-'.$product->id,
            'attributes_summary' => '',
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->value('id'),
            'sales_channel_slug' => SalesChannel::RETAIL,
            'unit_price' => 100.0,
            'flash_sale_product_id' => null,
            'original_unit_price' => null,
            'min_quantity' => 1,
            'quantity' => $quantity,
            'is_quoted' => false,
            'rfq_id' => null,
            'seller_id' => $product->seller_id,
            'seller_name' => 'Store one',
        ];
    }
}
