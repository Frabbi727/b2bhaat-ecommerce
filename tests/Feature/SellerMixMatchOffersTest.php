<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MixMatchApprovalStatus;
use App\Filament\Seller\Resources\MixMatchOffers\MixMatchOfferResource;
use App\Filament\Seller\Resources\MixMatchOffers\Pages\CreateMixMatchOffer;
use App\Filament\Seller\Resources\MixMatchOffers\Pages\EditMixMatchOffer;
use App\Filament\Seller\Resources\MixMatchOffers\Pages\ListMixMatchOffers;
use App\Filament\Seller\Resources\MixMatchOffers\Pages\ViewMixMatchOffer;
use App\Models\Category;
use App\Models\FulfillmentStatus;
use App\Models\MixMatchOffer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SellerProfile;
use App\Models\SubOrder;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Catalog\MixMatchOfferSubmitted;
use App\Services\Promotions\MixMatchPerformance;
use Database\Seeders\SystemLookupSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class SellerMixMatchOffersTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $otherSeller;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);

        $this->seller = $this->makeSeller('one');
        $this->otherSeller = $this->makeSeller('two');
        $this->category = Category::create(['name' => 'Shirts', 'slug' => 'shirts', 'is_active' => true]);

        Filament::setCurrentPanel(Filament::getPanel('seller'));
        $this->actingAs($this->seller);
    }

    private function makeSeller(string $suffix): User
    {
        $seller = User::factory()->create([
            'role_id' => Role::where('slug', 'seller')->firstOrFail()->id,
            'is_active' => true,
        ]);
        SellerProfile::create([
            'user_id' => $seller->id,
            'store_name' => 'Store '.$suffix,
            'store_slug' => 'store-'.$suffix,
            'is_approved' => true,
        ]);

        return $seller;
    }

    private function makeProduct(User $seller, string $slug): Product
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

    private function makeOrderItem(MixMatchOffer $offer, Product $product, string $fulfillmentSlug, int $quantity): OrderItem
    {
        $buyer = User::factory()->create();
        $order = Order::create([
            'order_number' => 'ORD-'.fake()->unique()->numerify('######'),
            'customer_id' => $buyer->id,
            'order_status_id' => OrderStatus::query()->value('id'),
            'payment_status_id' => PaymentStatus::query()->value('id'),
            'payment_method_id' => PaymentMethod::query()->value('id'),
            'shipping_address' => 'Dhaka',
            'total_amount' => 0,
            'tax_amount' => 0,
            'shipping_amount' => 0,
        ]);
        $subOrder = SubOrder::create([
            'parent_order_id' => $order->id,
            'seller_id' => $offer->seller_id,
            'sub_order_number' => $order->order_number.'-A',
            'fulfillment_status_id' => FulfillmentStatus::where('slug', $fulfillmentSlug)->firstOrFail()->id,
            'subtotal' => 0,
            'commission_amount' => 0,
            'shipping_amount' => 0,
        ]);

        return OrderItem::create([
            'sub_order_id' => $subOrder->id,
            'product_id' => $product->id,
            'sales_channel_id' => $product->sales_channel_id,
            'unit_price' => 90,
            'original_unit_price' => 100,
            'quantity' => $quantity,
            'total_price' => 90 * $quantity,
            'mix_match_offer_id' => $offer->id,
            'mix_match_percent' => 10,
        ]);
    }

    public function test_seller_lists_only_own_offers(): void
    {
        $mine = MixMatchOffer::factory()->withTiers([[10, 5], [20, 10]])->create(['seller_id' => $this->seller->id, 'category_id' => $this->category->id, 'name' => 'My shirt offer']);
        $theirs = MixMatchOffer::factory()->create(['seller_id' => $this->otherSeller->id, 'category_id' => $this->category->id, 'name' => 'Their shirt offer']);

        Livewire::test(ListMixMatchOffers::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs])
            ->assertSee('10+ 5% · 20+ 10%')
            ->assertSee('Pending');
    }

    public function test_status_labels_cover_every_state(): void
    {
        $approved = MixMatchOffer::factory()->approved()->make();
        $this->assertSame('Live', MixMatchOfferResource::statusLabel($approved));

        $scheduled = MixMatchOffer::factory()->approved()->make(['starts_at' => now()->addDay()]);
        $this->assertSame('Scheduled', MixMatchOfferResource::statusLabel($scheduled));

        $ended = MixMatchOffer::factory()->approved()->make(['ends_at' => now()->subHour()]);
        $this->assertSame('Ended', MixMatchOfferResource::statusLabel($ended));

        $suspended = MixMatchOffer::factory()->approved()->make();
        $suspended->suspended_at = now();
        $this->assertSame('Suspended', MixMatchOfferResource::statusLabel($suspended));

        $rejected = MixMatchOffer::factory()->make(['approval_status' => MixMatchApprovalStatus::Rejected]);
        $this->assertSame('Rejected', MixMatchOfferResource::statusLabel($rejected));
        $this->assertSame('Pending', MixMatchOfferResource::statusLabel(MixMatchOffer::factory()->make()));
    }

    public function test_seller_creates_offer_via_form_as_pending(): void
    {
        $this->makeProduct($this->seller, 'shirt-a');

        Livewire::test(CreateMixMatchOffer::class)
            ->fillForm([
                'name' => 'Shirt mix',
                'scope' => MixMatchOffer::SCOPE_CATEGORY,
                'category_id' => $this->category->id,
                'tiers' => [
                    ['min_quantity' => 10, 'discount_percent' => 5],
                    ['min_quantity' => 20, 'discount_percent' => 10],
                ],
                'starts_at' => now()->subHour()->toDateTimeString(),
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Offer sent for review');

        $offer = MixMatchOffer::where('seller_id', $this->seller->id)->firstOrFail();
        $this->assertSame('Shirt mix', $offer->name);
        $this->assertSame(MixMatchApprovalStatus::Pending, $offer->approval_status);
        $this->assertSame([10, 20], $offer->tiers->pluck('min_quantity')->all());
    }

    public function test_invalid_tiers_show_error_and_save_nothing(): void
    {
        $this->makeProduct($this->seller, 'shirt-a');

        Livewire::test(CreateMixMatchOffer::class)
            ->fillForm([
                'name' => 'Bad tiers',
                'scope' => MixMatchOffer::SCOPE_CATEGORY,
                'category_id' => $this->category->id,
                'tiers' => [
                    ['min_quantity' => 10, 'discount_percent' => 20],
                    ['min_quantity' => 20, 'discount_percent' => 10],
                ],
                'starts_at' => now()->subHour()->toDateTimeString(),
                'is_active' => true,
            ])
            ->call('create')
            ->assertNotified('The offer was not saved');

        $this->assertSame(0, MixMatchOffer::count());
    }

    public function test_seller_cannot_open_other_sellers_offer(): void
    {
        $theirs = MixMatchOffer::factory()->create(['seller_id' => $this->otherSeller->id, 'category_id' => $this->category->id]);

        $this->get(MixMatchOfferResource::getUrl('view', ['record' => $theirs]))->assertNotFound();
        $this->get(MixMatchOfferResource::getUrl('edit', ['record' => $theirs]))->assertNotFound();
    }

    public function test_view_page_shows_performance_numbers(): void
    {
        $product = $this->makeProduct($this->seller, 'shirt-a');
        $offer = MixMatchOffer::factory()->approved()->withTiers([[5, 10]])->create(['seller_id' => $this->seller->id, 'category_id' => $this->category->id]);
        $kept = $this->makeOrderItem($offer, $product, 'delivered', 5);
        $this->makeOrderItem($offer, $product, 'cancelled', 50);
        foreach ([['approved', 2], ['rejected', 1], ['pending', 1]] as [$status, $quantity]) {
            $returnRequestId = DB::table('return_requests')->insertGetId([
                'sub_order_id' => $kept->sub_order_id,
                'customer_id' => $kept->subOrder->order->customer_id,
                'reason' => 'damaged',
                'description' => 'Torn',
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('return_request_items')->insert([
                'return_request_id' => $returnRequestId,
                'order_item_id' => $kept->id,
                'quantity' => $quantity,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame(
            ['orders' => 1, 'units' => 5, 'discount' => 50.0, 'net_sales' => 450.0, 'returned_units' => 2],
            app(MixMatchPerformance::class)->for($offer),
        );

        Livewire::test(ViewMixMatchOffer::class, ['record' => $offer->getKey()])
            ->assertSee('Units sold')
            ->assertSee('৳450')
            ->assertSee('৳50');
    }

    public function test_view_page_shows_rejection_reason(): void
    {
        $offer = MixMatchOffer::factory()->create(['seller_id' => $this->seller->id, 'category_id' => $this->category->id]);
        $offer->forceFill(['approval_status' => MixMatchApprovalStatus::Rejected, 'rejection_reason' => 'Discount too low to matter'])->save();

        Livewire::test(ViewMixMatchOffer::class, ['record' => $offer->getKey()])
            ->assertSee('Discount too low to matter');
    }

    public function test_seller_can_switch_off_an_approved_offer_from_the_edit_page(): void
    {
        $product = $this->makeProduct($this->seller, 'shirt-a');
        $offer = MixMatchOffer::factory()->approved()->withTiers([[5, 10]])->create(['seller_id' => $this->seller->id, 'category_id' => $this->category->id]);
        $product->forceFill(['is_active' => false])->save();

        Livewire::test(EditMixMatchOffer::class, ['record' => $offer->getKey()])
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $offer->refresh();
        $this->assertFalse($offer->is_active);
        $this->assertSame(MixMatchApprovalStatus::Approved, $offer->approval_status);
    }

    public function test_editing_tiers_of_approved_offer_sends_it_back_for_review_and_notifies_admins(): void
    {
        $this->makeProduct($this->seller, 'shirt-a');
        $admin = User::factory()->create(['role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id, 'is_active' => true]);
        $offer = MixMatchOffer::factory()->approved()->withTiers([[10, 5], [20, 10]])->create(['seller_id' => $this->seller->id, 'category_id' => $this->category->id]);
        Notification::fake();

        Livewire::test(EditMixMatchOffer::class, ['record' => $offer->getKey()])
            ->fillForm(['tiers' => [
                ['min_quantity' => 10, 'discount_percent' => 5],
                ['min_quantity' => 30, 'discount_percent' => 15],
            ]])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Offer sent for review');

        $offer->refresh();
        $this->assertSame(MixMatchApprovalStatus::Pending, $offer->approval_status);
        $this->assertSame([10, 30], $offer->tiers->pluck('min_quantity')->all());
        Notification::assertSentTo($admin, MixMatchOfferSubmitted::class);
    }

    public function test_seller_creates_offer_for_picked_products_and_preview_lists_them(): void
    {
        $mine = $this->makeProduct($this->seller, 'shirt-a');
        $foreign = $this->makeProduct($this->otherSeller, 'shirt-b');

        Livewire::test(CreateMixMatchOffer::class)
            ->fillForm([
                'name' => 'Picked',
                'scope' => MixMatchOffer::SCOPE_PRODUCTS,
                'included_product_ids' => [$mine->id, $foreign->id],
                'tiers' => [['min_quantity' => 3, 'discount_percent' => 10]],
                'starts_at' => now()->subHour()->toDateTimeString(),
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['included_product_ids.1']);

        $this->assertSame(0, MixMatchOffer::count());

        Livewire::test(CreateMixMatchOffer::class)
            ->fillForm([
                'name' => 'Picked',
                'scope' => MixMatchOffer::SCOPE_PRODUCTS,
                'included_product_ids' => [$mine->id],
                'tiers' => [['min_quantity' => 3, 'discount_percent' => 10]],
                'starts_at' => now()->subHour()->toDateTimeString(),
                'is_active' => true,
            ])
            ->assertSee('shirt-a')
            ->call('create')
            ->assertHasNoFormErrors();

        $offer = MixMatchOffer::firstOrFail();
        $this->assertSame(MixMatchOffer::SCOPE_PRODUCTS, $offer->scope);
        $this->assertSame([$mine->id], $offer->productRules->pluck('product_id')->all());
    }

    public function test_preview_uses_the_lowest_wholesale_bracket_for_a_wholesale_only_product(): void
    {
        $product = $this->makeProduct($this->seller, 'bulk-shirt');
        $product->update(['sales_channel_id' => SalesChannel::where('slug', SalesChannel::WHOLESALE)->firstOrFail()->id]);
        foreach ([[50, 110], [100, 95]] as [$minimum, $price]) {
            ProductPrice::create([
                'product_id' => $product->id,
                'sales_channel_id' => SalesChannel::where('slug', SalesChannel::WHOLESALE)->firstOrFail()->id,
                'min_quantity' => $minimum,
                'unit_price' => $price,
            ]);
        }

        Livewire::test(CreateMixMatchOffer::class)
            ->fillForm([
                'name' => 'Bulk',
                'scope' => MixMatchOffer::SCOPE_PRODUCTS,
                'included_product_ids' => [$product->id],
                'tiers' => [['min_quantity' => 3, 'discount_percent' => 10]],
            ])
            ->assertSee('bulk-shirt')
            ->assertSee('৳110.00')
            ->assertSee('৳99.00');
    }

    public function test_edit_and_view_pages_show_status_banner_and_taka_savings_breakdown(): void
    {
        $product = $this->makeProduct($this->seller, 'cotton-shirt');
        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->firstOrFail()->id,
            'min_quantity' => 1,
            'unit_price' => 100,
        ]);

        $offer = MixMatchOffer::factory()
            ->approved()
            ->withTiers([[10, 5], [20, 10]])
            ->create([
                'seller_id' => $this->seller->id,
                'category_id' => $this->category->id,
                'name' => 'Shirt Bundle Deal',
            ]);

        Livewire::test(EditMixMatchOffer::class, ['record' => $offer->getKey()])
            ->assertSee('Live on B2B Haat')
            ->assertSee('10–19 pcs')
            ->assertSee('20+ pcs')
            ->assertSee('৳95.00')
            ->assertSee('৳950.00')
            ->assertSee('saves ৳50.00');

        Livewire::test(ViewMixMatchOffer::class, ['record' => $offer->getKey()])
            ->assertSee('Live on B2B Haat')
            ->assertSee('cotton-shirt')
            ->assertSee('৳90.00')
            ->assertSee('৳1,800.00')
            ->assertSee('saves ৳200.00');
    }
}
