<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\FulfillmentStatus;
use App\Models\MixMatchOffer;
use App\Models\MixMatchOfferProduct;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\Product;
use App\Models\SalesChannel;
use App\Models\SellerProfile;
use App\Models\SubOrder;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\SystemLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MixMatchOfferModelTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);

        $this->seller = $this->makeSeller('one');
        $this->category = Category::create(['name' => 'Shirts', 'slug' => 'shirts', 'is_active' => true]);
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

    public function test_live_scope_requires_approved_active_unsuspended_and_in_dates(): void
    {
        $base = ['seller_id' => $this->seller->id, 'category_id' => $this->category->id];

        $pending = MixMatchOffer::factory()->create($base);
        $inactive = MixMatchOffer::factory()->approved()->create($base + ['is_active' => false]);
        $suspended = MixMatchOffer::factory()->approved()->create($base);
        $suspended->forceFill(['suspended_at' => now()])->save();
        $future = MixMatchOffer::factory()->approved()->create($base + ['starts_at' => now()->addDay()]);
        $ended = MixMatchOffer::factory()->approved()->create($base + ['ends_at' => now()->subMinute()]);

        $this->assertSame(0, MixMatchOffer::query()->live()->count());
        foreach ([$pending, $inactive, $suspended, $future, $ended] as $offer) {
            $this->assertFalse($offer->fresh()->isLive());
        }

        $live = MixMatchOffer::factory()->approved()->withTiers([[2, 5], [5, 10]])->create($base);

        $this->assertSame([$live->id], MixMatchOffer::query()->live()->pluck('id')->all());
        $this->assertTrue($live->isLive());
        $this->assertSame(10.0, $live->maxPercent());

        $unordered = MixMatchOffer::factory()->approved()->withTiers([[10, 15], [2, 5], [5, 8]])->create($base);
        $this->assertSame(15.0, $unordered->maxPercent());
        $this->assertSame([2, 5, 10], $unordered->tiers->pluck('min_quantity')->all());
    }

    public function test_category_scope_eligible_products_exclude_rules_and_other_sellers(): void
    {
        $a = $this->makeProduct($this->seller, 'a');
        $b = $this->makeProduct($this->seller, 'b');
        $excluded = $this->makeProduct($this->seller, 'c');
        $this->makeProduct($this->makeSeller('two'), 'other');

        $offer = MixMatchOffer::factory()->approved()->create([
            'seller_id' => $this->seller->id,
            'scope' => MixMatchOffer::SCOPE_CATEGORY,
            'category_id' => $this->category->id,
        ]);
        MixMatchOfferProduct::create(['offer_id' => $offer->id, 'product_id' => $excluded->id, 'mode' => 'exclude']);

        $this->assertEqualsCanonicalizing(
            [$a->id, $b->id],
            $offer->eligibleProductQuery()->pluck('id')->all(),
        );
    }

    public function test_products_scope_ignores_products_of_another_seller(): void
    {
        $own = $this->makeProduct($this->seller, 'own');
        $foreign = $this->makeProduct($this->makeSeller('two'), 'foreign');

        $offer = MixMatchOffer::factory()->approved()->create([
            'seller_id' => $this->seller->id,
            'scope' => MixMatchOffer::SCOPE_PRODUCTS,
            'category_id' => null,
        ]);
        MixMatchOfferProduct::create(['offer_id' => $offer->id, 'product_id' => $own->id, 'mode' => 'include']);
        MixMatchOfferProduct::create(['offer_id' => $offer->id, 'product_id' => $foreign->id, 'mode' => 'include']);

        $this->assertSame([$own->id], $offer->eligibleProductQuery()->pluck('id')->all());
    }

    public function test_order_item_stores_offer_snapshot_columns(): void
    {
        $product = $this->makeProduct($this->seller, 'snap');
        $offer = MixMatchOffer::factory()->approved()->create(['seller_id' => $this->seller->id]);
        $buyer = User::factory()->create();
        $order = Order::create([
            'order_number' => 'ORD-'.fake()->unique()->numerify('######'),
            'customer_id' => $buyer->id,
            'order_status_id' => OrderStatus::query()->value('id'),
            'payment_status_id' => PaymentStatus::query()->value('id'),
            'payment_method_id' => PaymentMethod::query()->value('id'),
            'shipping_address' => 'Dhaka',
            'total_amount' => 180,
            'tax_amount' => 0,
            'shipping_amount' => 0,
        ]);
        $subOrder = SubOrder::create([
            'parent_order_id' => $order->id,
            'seller_id' => $this->seller->id,
            'sub_order_number' => $order->order_number.'-A',
            'fulfillment_status_id' => FulfillmentStatus::query()->value('id'),
            'subtotal' => 180,
            'commission_amount' => 0,
            'shipping_amount' => 0,
        ]);

        $item = OrderItem::create([
            'sub_order_id' => $subOrder->id,
            'product_id' => $product->id,
            'sales_channel_id' => $product->sales_channel_id,
            'unit_price' => 90,
            'original_unit_price' => 100,
            'quantity' => 2,
            'total_price' => 180,
            'mix_match_offer_id' => $offer->id,
            'mix_match_percent' => 10,
        ]);

        $item = $item->fresh();
        $this->assertSame('10.00', $item->mix_match_percent);
        $this->assertTrue($item->mixMatchOffer->is($offer));
    }
}
