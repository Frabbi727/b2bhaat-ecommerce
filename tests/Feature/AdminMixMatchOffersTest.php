<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MixMatchApprovalStatus;
use App\Filament\Admin\Resources\MixMatchOffers\MixMatchOfferResource;
use App\Filament\Admin\Resources\MixMatchOffers\Pages\ListMixMatchOffers;
use App\Filament\Admin\Resources\MixMatchOffers\Pages\ViewMixMatchOffer;
use App\Models\Category;
use App\Models\MixMatchOffer;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SellerProfile;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Catalog\MixMatchOfferDecided;
use Database\Seeders\SystemLookupSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class AdminMixMatchOffersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private User $otherSeller;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);

        $this->admin = User::factory()->create(['role_id' => Role::where('slug', 'super_admin')->firstOrFail()->id, 'is_active' => true]);
        $this->seller = $this->makeSeller('one');
        $this->otherSeller = $this->makeSeller('two');
        $this->category = Category::create(['name' => 'Shirts', 'slug' => 'shirts', 'is_active' => true]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);
    }

    private function makeSeller(string $suffix): User
    {
        $seller = User::factory()->create(['role_id' => Role::where('slug', 'seller')->firstOrFail()->id, 'is_active' => true]);
        SellerProfile::create(['user_id' => $seller->id, 'store_name' => 'Store '.$suffix, 'store_slug' => 'store-'.$suffix, 'is_approved' => true]);

        return $seller;
    }

    private function makeOffer(User $seller, string $name, bool $approved = false): MixMatchOffer
    {
        $factory = MixMatchOffer::factory()->withTiers([[10, 5], [20, 10]]);

        return ($approved ? $factory->approved() : $factory)
            ->create(['seller_id' => $seller->id, 'category_id' => $this->category->id, 'name' => $name]);
    }

    public function test_admin_sees_all_sellers_offers_and_filters_by_status(): void
    {
        $pending = $this->makeOffer($this->seller, 'Pending one');
        $approved = $this->makeOffer($this->otherSeller, 'Approved two', approved: true);

        Livewire::test(ListMixMatchOffers::class)
            ->assertCanSeeTableRecords([$pending, $approved])
            ->filterTable('status', 'pending')
            ->assertCanSeeTableRecords([$pending])
            ->assertCanNotSeeTableRecords([$approved])
            ->removeTableFilters()
            ->filterTable('seller_id', $this->otherSeller->id)
            ->assertCanSeeTableRecords([$approved])
            ->assertCanNotSeeTableRecords([$pending]);
    }

    public function test_actions_are_visible_only_in_their_state(): void
    {
        $pending = $this->makeOffer($this->seller, 'Pending one');
        $live = $this->makeOffer($this->otherSeller, 'Live two', approved: true);
        $suspended = $this->makeOffer($this->makeSeller('three'), 'Suspended three', approved: true);
        $suspended->forceFill(['suspended_at' => now(), 'suspension_reason' => 'x'])->save();

        Livewire::test(ListMixMatchOffers::class)
            ->assertActionVisible(TestAction::make('approve')->table($pending))
            ->assertActionVisible(TestAction::make('reject')->table($pending))
            ->assertActionHidden(TestAction::make('suspend')->table($pending))
            ->assertActionHidden(TestAction::make('approve')->table($live))
            ->assertActionVisible(TestAction::make('suspend')->table($live))
            ->assertActionHidden(TestAction::make('unsuspend')->table($live))
            ->assertActionHidden(TestAction::make('suspend')->table($suspended))
            ->assertActionVisible(TestAction::make('unsuspend')->table($suspended));
    }

    public function test_admin_approves_pending_offer(): void
    {
        Notification::fake();
        $offer = $this->makeOffer($this->seller, 'Pending one');

        Livewire::test(ListMixMatchOffers::class)
            ->callAction(TestAction::make('approve')->table($offer))
            ->assertNotified('Offer approved');

        $offer->refresh();
        $this->assertSame(MixMatchApprovalStatus::Approved, $offer->approval_status);
        $this->assertSame($this->admin->id, (int) $offer->reviewed_by);
        Notification::assertSentTo($this->seller, MixMatchOfferDecided::class, fn ($n): bool => $n->decision === 'approved');
    }

    public function test_reject_requires_reason(): void
    {
        $offer = $this->makeOffer($this->seller, 'Pending one');

        Livewire::test(ListMixMatchOffers::class)
            ->callAction(TestAction::make('reject')->table($offer), ['reason' => ''])
            ->assertHasFormErrors(['reason' => 'required']);

        $this->assertSame(MixMatchApprovalStatus::Pending, $offer->fresh()->approval_status);

        Livewire::test(ListMixMatchOffers::class)
            ->callAction(TestAction::make('reject')->table($offer), ['reason' => 'Discount too deep'])
            ->assertNotified('Offer not approved');

        $this->assertSame(MixMatchApprovalStatus::Rejected, $offer->fresh()->approval_status);
        $this->assertSame('Discount too deep', $offer->fresh()->rejection_reason);
    }

    public function test_suspend_action_suspends_and_notifies(): void
    {
        Notification::fake();
        $offer = $this->makeOffer($this->seller, 'Live one', approved: true);

        Livewire::test(ViewMixMatchOffer::class, ['record' => $offer->id])
            ->callAction('suspend', ['reason' => 'Buyer complaints'])
            ->assertNotified('Offer suspended');

        $this->assertNotNull($offer->fresh()->suspended_at);
        $this->assertSame('Buyer complaints', $offer->fresh()->suspension_reason);
        Notification::assertSentTo($this->seller, MixMatchOfferDecided::class, fn ($n): bool => $n->decision === 'suspended');

        Livewire::test(ViewMixMatchOffer::class, ['record' => $offer->id])
            ->callAction('unsuspend')
            ->assertNotified('Offer unsuspended');

        $this->assertNull($offer->fresh()->suspended_at);
    }

    public function test_service_refusal_is_shown_instead_of_crashing(): void
    {
        $first = $this->makeOffer($this->seller, 'First', approved: true);
        $second = $this->makeOffer($this->seller, 'Second');
        $product = Product::create([
            'seller_id' => $this->seller->id,
            'category_id' => $this->category->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->firstOrFail()->id,
            'unit_id' => Unit::where('symbol', 'pc')->firstOrFail()->id,
            'title' => 'a', 'slug' => 'a', 'description' => 'x', 'is_active' => true, 'is_approved' => true,
        ]);
        $this->approveProducts($product);

        Livewire::test(ListMixMatchOffers::class)
            ->callAction(TestAction::make('approve')->table($second))
            ->assertNotified('Could not complete this');

        $this->assertSame(MixMatchApprovalStatus::Pending, $second->fresh()->approval_status);
        $this->assertNotNull($first->fresh()->reviewed_at);
    }

    public function test_view_page_shows_performance_and_audit_link(): void
    {
        $offer = $this->makeOffer($this->seller, 'Live one', approved: true);

        Livewire::test(ViewMixMatchOffer::class, ['record' => $offer->id])
            ->assertSee('Units returned')
            ->assertSee('Store one')
            ->assertSee('10+ 5% · 20+ 10%');

        $url = MixMatchOfferResource::auditLogUrl($offer);
        $this->assertStringContainsString('/admin/', $url);
        $this->assertStringContainsString(rawurlencode(MixMatchOffer::class), $url);
        $this->assertStringContainsString(rawurlencode('MixMatchOffer #'.$offer->id), $url);
    }

    public function test_seller_cannot_access_admin_resource(): void
    {
        $offer = $this->makeOffer($this->seller, 'Pending one');
        $this->actingAs($this->seller);

        $this->assertFalse(MixMatchOfferResource::canAccess());
        $this->get(MixMatchOfferResource::getUrl('index'))->assertForbidden();
        $this->get(MixMatchOfferResource::getUrl('view', ['record' => $offer]))->assertForbidden();
    }

    public function test_admin_view_page_shows_detailed_taka_price_impact(): void
    {
        $product = Product::create([
            'seller_id' => $this->seller->id,
            'category_id' => $this->category->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->firstOrFail()->id,
            'unit_id' => Unit::where('symbol', 'pc')->firstOrFail()->id,
            'title' => 'Linen Shirt',
            'slug' => 'linen-shirt',
            'description' => 'x',
            'is_active' => true,
            'is_approved' => true,
        ]);
        $this->approveProducts($product);
        ProductPrice::create([
            'product_id' => $product->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->firstOrFail()->id,
            'min_quantity' => 1,
            'unit_price' => 200,
        ]);

        $offer = $this->makeOffer($this->seller, 'Linen Deal');

        Livewire::test(ViewMixMatchOffer::class, ['record' => $offer->id])
            ->assertSee('Linen Shirt')
            ->assertSee('৳200.00')
            ->assertSee('৳190.00')
            ->assertSee('৳1,900.00')
            ->assertSee('saves ৳100.00');
    }
}
