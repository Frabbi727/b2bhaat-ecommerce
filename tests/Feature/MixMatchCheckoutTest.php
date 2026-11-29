<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Storefront\CheckoutComponent;
use App\Models\Category;
use App\Models\MixMatchOffer;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SellerProfile;
use App\Models\Unit;
use App\Models\User;
use App\Services\Cart\CartSessionService;
use App\Services\Promotions\MixMatchOfferService;
use Database\Seeders\SystemLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Mix & Match prices travel from the cart into the order, and an offer that stops before checkout never charges silently.
 */
class MixMatchCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private MixMatchOffer $offer;

    private CartSessionService $cart;

    /** @var array<string, Product> */
    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);

        $this->seller = User::factory()->create();
        SellerProfile::create([
            'user_id' => $this->seller->id,
            'store_name' => 'Store one',
            'store_slug' => 'store-one',
            'commission_rate_percentage' => 12.00,
            'is_approved' => true,
        ]);
        $category = Category::create(['name' => 'Hardware', 'slug' => 'hardware', 'is_active' => true]);

        $this->offer = MixMatchOffer::factory()->approved()->withTiers([[11, 10], [21, 15]])->create([
            'seller_id' => $this->seller->id,
            'scope' => MixMatchOffer::SCOPE_CATEGORY,
            'category_id' => $category->id,
            'ends_at' => now()->addDay(),
        ]);

        foreach (['concrete' => [100, 5], 'iron' => [120, 5], 'roofing' => [80, 4], 'wire' => [150, 6]] as $slug => [$price, $quantity]) {
            $this->products[$slug] = $this->makeProduct($category, $slug, $price);
        }

        $this->cart = app(CartSessionService::class);
        $this->cart->clear();
        foreach (['concrete' => 5, 'iron' => 5, 'roofing' => 4, 'wire' => 6] as $slug => $quantity) {
            $this->cart->addItem($this->products[$slug]->id, null, SalesChannel::RETAIL, $quantity);
        }
    }

    public function test_order_items_snapshot_offer_and_original_price(): void
    {
        $this->checkout('01899002201')->assertSet('errorMessage', '');

        $subOrder = Order::query()->with('subOrders.items')->sole()->subOrders->sole();
        $this->assertEqualsWithDelta(2088.00, (float) $subOrder->subtotal, 0.001);

        $expected = ['concrete' => [90.0, 100.0], 'iron' => [108.0, 120.0], 'roofing' => [72.0, 80.0], 'wire' => [135.0, 150.0]];
        $this->assertCount(4, $subOrder->items);
        foreach ($subOrder->items as $item) {
            [$unit, $regular] = $expected[$item->product->slug];
            $this->assertSame($this->offer->id, $item->mix_match_offer_id);
            $this->assertEqualsWithDelta(10.0, (float) $item->mix_match_percent, 0.001);
            $this->assertEqualsWithDelta($unit, (float) $item->unit_price, 0.001);
            $this->assertEqualsWithDelta($regular, (float) $item->original_unit_price, 0.001);
            $this->assertSame([
                ['min_quantity' => 11, 'discount_percent' => 10],
                ['min_quantity' => 21, 'discount_percent' => 15],
            ], $item->mix_match_tiers);
        }
    }

    public function test_commission_is_on_discounted_amount(): void
    {
        $this->checkout('01899002202')->assertSet('errorMessage', '');

        $subOrder = Order::query()->with('subOrders.items')->sole()->subOrders->sole();
        foreach ($subOrder->items as $item) {
            $this->assertEqualsWithDelta(12.00, (float) $item->commission_rate, 0.001);
        }
        $this->assertEqualsWithDelta(250.56, (float) $subOrder->commission_amount, 0.001);
    }

    public function test_offer_expiring_before_checkout_shows_price_change_stop(): void
    {
        $this->travelTo($this->offer->ends_at->copy()->addMinute());

        $this->assertPriceChangeStop($this->checkout('01899002203'));
    }

    public function test_suspended_offer_reprices_at_checkout(): void
    {
        $admin = User::factory()->create(['role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id]);
        app(MixMatchOfferService::class)->suspend($this->offer, $admin, 'Pricing error');

        $this->assertPriceChangeStop($this->checkout('01899002204'));
    }

    private function assertPriceChangeStop(Testable $checkout): void
    {
        $message = (string) $checkout->get('errorMessage');
        foreach (['concrete' => [90, 100], 'iron' => [108, 120], 'roofing' => [72, 80], 'wire' => [135, 150]] as $slug => [$old, $new]) {
            $this->assertStringContainsString(
                $slug.' ৳'.number_format($old, 2).' → ৳'.number_format($new, 2),
                $message,
            );
        }
        $this->assertSame(0, Order::count());
        foreach ($this->cart->getItems() as $line) {
            $this->assertNull($line['mix_match_offer_id']);
            $this->assertNull($line['mix_match_percent']);
        }
    }

    private function makeProduct(Category $category, string $slug, float $price): Product
    {
        $product = Product::create([
            'seller_id' => $this->seller->id,
            'category_id' => $category->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->firstOrFail()->id,
            'unit_id' => Unit::where('symbol', 'pc')->firstOrFail()->id,
            'title' => $slug,
            'slug' => $slug,
            'description' => 'x',
            'is_active' => true,
            'is_approved' => true,
        ]);
        $this->approveProducts($product);
        $product->variations()->update(['stock_quantity' => 100]);
        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->value('id'),
            'min_quantity' => 1,
            'unit_price' => $price,
        ]);

        return $product;
    }

    private function checkout(string $phone): Testable
    {
        return $this->placeOrderConfirmingPhone(Livewire::test(CheckoutComponent::class)
            ->set('recipientName', 'Mix Buyer')
            ->set('recipientPhone', $phone)
            ->set('streetAddress', 'Road 3, CDA Avenue')
            ->set('city', 'Chittagong')
            ->set('postalCode', '4100')
            ->set('deliveryZone', 'outside_dhaka')
            ->set('selectedPaymentMethodId', PaymentMethod::where('slug', 'cod')->value('id')));
    }
}
