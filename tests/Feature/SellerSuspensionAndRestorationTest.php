<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SellerAdminNote;
use App\Models\SellerPlan;
use App\Models\SellerProfile;
use App\Models\SellerSubscription;
use App\Models\SellerSuspensionEvent;
use App\Models\Unit;
use App\Models\User;
use App\Services\Monetization\MonetizationSuspensionService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SellerSuspensionAndRestorationTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected SellerProfile $profile;

    protected Category $category;

    protected Unit $unit;

    protected SalesChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $sellerRole = Role::firstOrCreate(['slug' => 'seller'], ['name' => 'Seller']);
        $this->seller = User::factory()->create([
            'role_id' => $sellerRole->id,
            'is_active' => true,
        ]);

        $this->profile = SellerProfile::create([
            'user_id' => $this->seller->id,
            'store_name' => 'Bengal Leather Crafts',
            'store_slug' => 'bengal-leather',
            'monetization_status' => 'active',
            'is_approved' => true,
        ]);

        $this->category = Category::create(['name' => 'Bags', 'slug' => 'bags']);
        $this->unit = Unit::firstOrCreate(['symbol' => 'pcs'], ['name' => 'Pieces']);
        $this->channel = SalesChannel::firstOrCreate(['slug' => SalesChannel::RETAIL], ['name' => 'Retail', 'is_active' => true]);

        $plan = SellerPlan::create([
            'name' => 'Growth Plan',
            'slug' => 'growth',
            'max_active_products' => 100,
            'is_listing_limit_enabled' => true,
        ]);

        SellerSubscription::create([
            'seller_id' => $this->seller->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
        ]);
    }

    public function test_suspend_seller_snapshots_active_products_and_hides_storefront_catalog(): void
    {
        // Create 3 active products and 2 inactive products
        $activeProducts = [];
        for ($i = 1; $i <= 3; $i++) {
            $activeProducts[] = Product::create([
                'seller_id' => $this->seller->id,
                'category_id' => $this->category->id,
                'sales_channel_id' => $this->channel->id,
                'unit_id' => $this->unit->id,
                'title' => "Active Bag {$i}",
                'slug' => "active-bag-{$i}",
                'regular_price' => 1200.00,
                'is_active' => true,
            ]);
            $this->approveProducts(end($activeProducts));
        }

        $inactiveProduct = Product::create([
            'seller_id' => $this->seller->id,
            'category_id' => $this->category->id,
            'sales_channel_id' => $this->channel->id,
            'unit_id' => $this->unit->id,
            'title' => 'Draft Inactive Bag',
            'slug' => 'draft-inactive-bag',
            'regular_price' => 1500.00,
            'is_active' => false,
        ]);
        $this->approveProducts($inactiveProduct);

        $this->assertEquals(3, Product::sellable()->where('seller_id', $this->seller->id)->count());

        $suspensionService = app(MonetizationSuspensionService::class);
        $event = $suspensionService->suspendSeller($this->seller, 'Delinquent subscription payment', null);

        // Storefront isolation: zero sellable products
        $this->assertEquals(0, Product::sellable()->where('seller_id', $this->seller->id)->count());
        $this->assertEquals('suspended', $this->profile->fresh()->monetization_status);

        // Suspension event tracks exact snapshot of previously active IDs
        $expectedActiveIds = collect($activeProducts)->pluck('id')->sort()->values()->toArray();
        $this->assertEquals($expectedActiveIds, collect($event->snapshot_active_product_ids)->sort()->values()->toArray());

        // Products table state
        foreach ($activeProducts as $p) {
            $this->assertTrue((bool) $p->fresh()->was_active_before_suspension);
            $this->assertFalse((bool) $p->fresh()->is_active);
        }
        $this->assertFalse((bool) $inactiveProduct->fresh()->was_active_before_suspension);
        $this->assertFalse((bool) $inactiveProduct->fresh()->is_active);
    }

    public function test_safe_selective_restoration_only_reactivates_previously_active_unmoderated_products(): void
    {
        // Product 1: Active before suspension
        $p1 = Product::create([
            'seller_id' => $this->seller->id,
            'category_id' => $this->category->id,
            'sales_channel_id' => $this->channel->id,
            'unit_id' => $this->unit->id,
            'title' => 'Leather Wallet',
            'slug' => 'leather-wallet',
            'regular_price' => 500.00,
            'is_active' => true,
        ]);
        $this->approveProducts($p1);

        // Product 2: Active before suspension, but blocked by admin moderation
        $p2 = Product::create([
            'seller_id' => $this->seller->id,
            'category_id' => $this->category->id,
            'sales_channel_id' => $this->channel->id,
            'unit_id' => $this->unit->id,
            'title' => 'Counterfeit Branded Wallet',
            'slug' => 'counterfeit-wallet',
            'regular_price' => 500.00,
            'is_active' => true,
        ]);
        $p2->forceFill(['blocked_at' => now()->subDay(), 'blocked_reason' => 'Trademark violation'])->save();
        $this->approveProducts($p2);

        // Product 3: Inactive before suspension (seller turned it off)
        $p3 = Product::create([
            'seller_id' => $this->seller->id,
            'category_id' => $this->category->id,
            'sales_channel_id' => $this->channel->id,
            'unit_id' => $this->unit->id,
            'title' => 'Out of Season Belt',
            'slug' => 'out-of-season-belt',
            'regular_price' => 300.00,
            'is_active' => false,
        ]);
        $this->approveProducts($p3);

        $suspensionService = app(MonetizationSuspensionService::class);
        $suspensionService->suspendSeller($this->seller, 'Overdue payment', null);

        // Later, seller pays invoice and admin triggers restoration
        $restoredIds = $suspensionService->restoreSeller($this->seller);

        // P1 should be restored
        $this->assertTrue((bool) $p1->fresh()->is_active);
        $this->assertContains($p1->id, $restoredIds);

        // P2 had blocked_at set by admin -> MUST NOT be active
        $this->assertFalse((bool) $p2->fresh()->is_active);
        $this->assertNotContains($p2->id, $restoredIds);

        // P3 was inactive before suspension -> MUST remain inactive
        $this->assertFalse((bool) $p3->fresh()->is_active);
        $this->assertNotContains($p3->id, $restoredIds);

        $this->assertEquals('active', $this->profile->fresh()->monetization_status);
        $this->assertEquals(1, Product::sellable()->where('seller_id', $this->seller->id)->count());
    }

    public function test_suspending_a_seller_already_suspended_is_refused(): void
    {
        $service = app(MonetizationSuspensionService::class);
        $service->suspendSeller($this->seller, 'First suspension');

        try {
            $service->suspendSeller($this->seller->fresh(), 'Second suspension');
            $this->fail('A second suspension should be refused.');
        } catch (DomainException $exception) {
            $this->assertSame('This seller is already suspended.', $exception->getMessage());
        }

        $this->assertSame(1, SellerSuspensionEvent::where('seller_id', $this->seller->id)->count());
        $this->assertSame(1, SellerAdminNote::where('seller_id', $this->seller->id)->where('kind', SellerAdminNote::KIND_SUSPENDED)->count());
    }

    public function test_an_expired_grace_is_extended_from_today(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'UTC'));
        $subscription = SellerSubscription::where('seller_id', $this->seller->id)->sole();
        $subscription->update(['status' => SellerSubscription::STATUS_GRACE_PERIOD, 'grace_period_ends_at' => now()->subDays(5)]);

        $endsAt = app(MonetizationSuspensionService::class)->extendGrace($this->seller, 3);

        $this->assertSame('2026-12-18 12:00:00', $endsAt->copy()->utc()->toDateTimeString());
        $this->assertSame('2026-12-18 12:00:00', $subscription->fresh()->grace_period_ends_at->copy()->utc()->toDateTimeString());
    }

    public function test_a_running_grace_is_extended_from_its_end(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'UTC'));
        $subscription = SellerSubscription::where('seller_id', $this->seller->id)->sole();
        $subscription->update(['status' => SellerSubscription::STATUS_GRACE_PERIOD, 'grace_period_ends_at' => now()->addDays(2)]);

        $endsAt = app(MonetizationSuspensionService::class)->extendGrace($this->seller, 3);

        $this->assertSame('2026-12-20 12:00:00', $endsAt->copy()->utc()->toDateTimeString());
    }
}
