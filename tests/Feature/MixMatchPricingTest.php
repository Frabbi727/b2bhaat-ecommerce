<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MixMatchOffer;
use App\Models\MixMatchOfferProduct;
use App\Models\Product;
use App\Models\SalesChannel;
use App\Models\SellerProfile;
use App\Models\Unit;
use App\Models\User;
use App\Services\Promotions\MixMatchPricing;
use Database\Seeders\SystemLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MixMatchPricingTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected Category $category;

    protected MixMatchPricing $pricing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seller = $this->makeSeller('one');
        $this->category = Category::create(['name' => 'Shirts', 'slug' => 'shirts', 'is_active' => true]);
        $this->pricing = app(MixMatchPricing::class);
    }

    protected function makeSeller(string $suffix): User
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

    protected function makeProduct(User $seller, string $slug): Product
    {
        $product = Product::create([
            'seller_id' => $seller->id,
            'category_id' => $this->category->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->firstOrFail()->id,
            'unit_id' => Unit::where('symbol', 'pc')->firstOrFail()->id,
            'title' => $slug,
            'slug' => $slug,
            'description' => 'x',
            'is_active' => true,
            'is_approved' => true,
        ]);
        $this->approveProducts($product);

        return $product;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeOffer(array $attributes = [], bool $approved = true): MixMatchOffer
    {
        $factory = MixMatchOffer::factory();
        if ($approved) {
            $factory = $factory->approved();
        }

        return $factory->withTiers([[10, 5], [20, 10]])->create($attributes + [
            'seller_id' => $this->seller->id,
            'category_id' => $this->category->id,
        ]);
    }

    public function test_tier_for_picks_highest_reached_tier(): void
    {
        $offer = MixMatchOffer::factory()->approved()->withTiers([[10, 5], [20, 10], [50, 15], [100, 20]])
            ->create(['seller_id' => $this->seller->id, 'category_id' => $this->category->id]);

        $this->assertNull($this->pricing->tierFor($offer, 9));
        $this->assertSame(5.0, (float) $this->pricing->tierFor($offer, 10)->discount_percent);
        $this->assertSame(10.0, (float) $this->pricing->tierFor($offer, 35)->discount_percent);
        $this->assertSame(20.0, (float) $this->pricing->tierFor($offer, 100)->discount_percent);
    }

    public function test_next_tier_for(): void
    {
        $offer = MixMatchOffer::factory()->approved()->withTiers([[10, 5], [20, 10], [50, 15], [100, 20]])
            ->create(['seller_id' => $this->seller->id, 'category_id' => $this->category->id]);

        $next = $this->pricing->nextTierFor($offer, 16);
        $this->assertSame(20, (int) $next->min_quantity);
        $this->assertSame(10.0, (float) $next->discount_percent);
        $this->assertNull($this->pricing->nextTierFor($offer, 120));
    }

    public function test_discounted_price_rounds_to_paisa(): void
    {
        $this->assertSame(90.0, $this->pricing->discountedPrice(100, 10));
        $this->assertSame(108.0, $this->pricing->discountedPrice(120, 10));
        $this->assertSame(28.33, $this->pricing->discountedPrice(33.33, 15));
    }

    public function test_offer_for_returns_null_for_non_live_or_other_seller_offer(): void
    {
        $product = $this->makeProduct($this->seller, 'a');
        $otherSeller = $this->makeSeller('two');

        $this->makeOffer([], approved: false);
        $this->makeOffer(['is_active' => false]);
        $this->makeOffer(['seller_id' => $otherSeller->id]);
        $this->assertNull($this->pricing->offerFor($product));

        $live = $this->makeOffer();
        $this->pricing->flush();
        $this->assertSame($live->id, $this->pricing->offerFor($product)?->id);
    }

    public function test_excluded_product_and_products_scope_membership(): void
    {
        $in = $this->makeProduct($this->seller, 'in');
        $out = $this->makeProduct($this->seller, 'out');

        $category = $this->makeOffer();
        MixMatchOfferProduct::create(['offer_id' => $category->id, 'product_id' => $out->id, 'mode' => 'exclude']);
        $this->assertSame($category->id, $this->pricing->offerFor($in)?->id);
        $this->assertNull($this->pricing->offerFor($out));

        $category->forceFill(['is_active' => false])->save();
        $picked = $this->makeOffer(['scope' => MixMatchOffer::SCOPE_PRODUCTS, 'category_id' => null]);
        MixMatchOfferProduct::create(['offer_id' => $picked->id, 'product_id' => $out->id, 'mode' => 'include']);
        $this->pricing->flush();
        $this->assertNull($this->pricing->offerFor($in));
        $this->assertSame($picked->id, $this->pricing->offerFor($out)?->id);
    }

    public function test_overlapping_live_offers_earliest_approved_wins(): void
    {
        $product = $this->makeProduct($this->seller, 'a');

        $later = $this->makeOffer();
        $later->forceFill(['reviewed_at' => now()->subHour()])->save();
        $earlier = $this->makeOffer();
        $earlier->forceFill(['reviewed_at' => now()->subDay()])->save();

        $this->assertSame($earlier->id, $this->pricing->offerFor($product)?->id);

        $tieA = $this->makeOffer();
        $tieB = $this->makeOffer();
        $same = now()->subYear();
        $earlier->forceFill(['is_active' => false])->save();
        $later->forceFill(['is_active' => false])->save();
        $tieA->forceFill(['reviewed_at' => $same])->save();
        $tieB->forceFill(['reviewed_at' => $same])->save();
        $this->pricing->flush();

        $this->assertSame($tieA->id, $this->pricing->offerFor($product)?->id);
    }

    public function test_prime_for_avoids_per_product_queries(): void
    {
        $this->makeOffer();
        $products = [];
        for ($i = 0; $i < 10; $i++) {
            $products[] = $this->makeProduct($this->seller, 'p'.$i);
        }

        $this->pricing->primeFor($products);

        DB::enableQueryLog();
        foreach ($products as $product) {
            $this->assertNotNull($this->pricing->offerFor($product));
            $this->pricing->badgeFor($product);
        }
        $this->assertCount(0, DB::getQueryLog());
    }

    public function test_badge_text(): void
    {
        $product = $this->makeProduct($this->seller, 'a');
        $offer = $this->makeOffer();

        $this->assertSame('Mix & Match · up to 10% off', $this->pricing->badgeFor($product));

        $offer->tiers()->create(['min_quantity' => 30, 'discount_percent' => 12.5]);
        $this->pricing->flush();
        $this->assertSame('Mix & Match · up to 12.5% off', $this->pricing->badgeFor($product));

        $this->assertNull($this->pricing->badgeFor($this->makeProduct($this->makeSeller('two'), 'b')));
    }
}
