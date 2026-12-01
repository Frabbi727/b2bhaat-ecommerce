<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MixMatchApprovalStatus;
use App\Exceptions\MixMatchOfferException;
use App\Filament\Admin\Resources\MixMatchOffers\MixMatchOfferResource as AdminMixMatchOfferResource;
use App\Filament\Seller\Resources\MixMatchOffers\MixMatchOfferResource as SellerMixMatchOfferResource;
use App\Models\Category;
use App\Models\MixMatchOffer;
use App\Models\MixMatchOfferTier;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SellerProfile;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\Catalog\MixMatchOfferDecided;
use App\Notifications\Catalog\MixMatchOfferSubmitted;
use App\Services\Promotions\MixMatchOfferService;
use Database\Seeders\SystemLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MixMatchOfferLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected User $admin;

    protected Category $category;

    protected MixMatchOfferService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);

        $this->seller = $this->makeSeller('one');
        $this->category = Category::create(['name' => 'Shirts', 'slug' => 'shirts', 'is_active' => true]);
        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin'])->id]);
        $this->service = app(MixMatchOfferService::class);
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
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function data(array $overrides = []): array
    {
        return [
            'name' => 'Shirt mix',
            'description' => null,
            'scope' => MixMatchOffer::SCOPE_CATEGORY,
            'category_id' => $this->category->id,
            'product_ids' => [],
            'tiers' => [
                ['min_quantity' => 5, 'discount_percent' => 5.0],
                ['min_quantity' => 10, 'discount_percent' => 10.0],
            ],
            'starts_at' => now()->subDay()->toDateTimeString(),
            'ends_at' => null,
            'is_active' => true,
            ...$overrides,
        ];
    }

    /**
     * @return array<string, array{0: list<array{min_quantity: int, discount_percent: float}>}>
     */
    public static function badTiers(): array
    {
        return [
            'duplicate min' => [[['min_quantity' => 5, 'discount_percent' => 5.0], ['min_quantity' => 5, 'discount_percent' => 8.0]]],
            'decreasing percent' => [[['min_quantity' => 5, 'discount_percent' => 10.0], ['min_quantity' => 10, 'discount_percent' => 5.0]]],
            'zero percent' => [[['min_quantity' => 5, 'discount_percent' => 0.0]]],
            'ninety five percent' => [[['min_quantity' => 5, 'discount_percent' => 95.0]]],
            'min zero' => [[['min_quantity' => 0, 'discount_percent' => 5.0]]],
            'no tiers' => [[]],
        ];
    }

    /**
     * @param  list<array{min_quantity: int, discount_percent: float}>  $tiers
     */
    #[DataProvider('badTiers')]
    public function test_rejects_bad_tiers(array $tiers): void
    {
        $this->makeProduct($this->seller, 'a');

        try {
            $this->service->save($this->seller, $this->data(['tiers' => $tiers]));
            $this->fail('Expected a MixMatchOfferException.');
        } catch (MixMatchOfferException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        $this->assertSame(0, MixMatchOffer::count());
    }

    public function test_rejects_products_of_another_seller(): void
    {
        $this->makeProduct($this->seller, 'mine');
        $foreign = $this->makeProduct($this->makeSeller('two'), 'theirs');

        $this->expectException(MixMatchOfferException::class);
        $this->expectExceptionMessage('your own products');

        $this->service->save($this->seller, $this->data([
            'scope' => MixMatchOffer::SCOPE_PRODUCTS,
            'category_id' => null,
            'product_ids' => [$foreign->id],
        ]));
    }

    public function test_rejects_offer_with_no_sellable_product(): void
    {
        $this->expectException(MixMatchOfferException::class);
        $this->expectExceptionMessage('at least one product');

        $this->service->save($this->seller, $this->data());
    }

    public function test_rejects_end_before_start(): void
    {
        $this->makeProduct($this->seller, 'a');

        $this->expectException(MixMatchOfferException::class);
        $this->expectExceptionMessage('end date');

        $this->service->save($this->seller, $this->data([
            'starts_at' => now()->addDays(3)->toDateTimeString(),
            'ends_at' => now()->addDay()->toDateTimeString(),
        ]));
    }

    public function test_new_offer_is_pending_and_admins_notified(): void
    {
        Notification::fake();
        $this->makeProduct($this->seller, 'a');

        $offer = $this->service->save($this->seller, $this->data());

        $this->assertSame(MixMatchApprovalStatus::Pending, $offer->approval_status);
        $this->assertCount(2, $offer->tiers);
        Notification::assertSentTo($this->admin, MixMatchOfferSubmitted::class);
    }

    public function test_exclusions_are_saved_for_category_scope(): void
    {
        $this->makeProduct($this->seller, 'a');
        $excluded = $this->makeProduct($this->seller, 'b');

        $offer = $this->service->save($this->seller, $this->data(['product_ids' => [$excluded->id]]));

        $this->assertSame(['exclude'], $offer->productRules->pluck('mode')->all());
        $this->assertFalse($offer->eligibleProductQuery()->whereKey($excluded->id)->exists());
    }

    public function test_editing_tiers_sends_offer_back_to_pending(): void
    {
        $this->makeProduct($this->seller, 'a');
        $offer = $this->service->save($this->seller, $this->data());
        $this->service->approve($offer, $this->admin);
        Notification::fake();

        $offer = $this->service->save($this->seller, $this->data([
            'tiers' => [['min_quantity' => 3, 'discount_percent' => 7.0]],
        ]), $offer->fresh());

        $this->assertSame(MixMatchApprovalStatus::Pending, $offer->approval_status);
        $this->assertNull($offer->reviewed_at);
        $this->assertSame([3], $offer->tiers->pluck('min_quantity')->all());
        Notification::assertSentTo($this->admin, MixMatchOfferSubmitted::class);
    }

    public function test_replacing_tiers_writes_audit_rows_for_the_deleted_tiers(): void
    {
        $this->makeProduct($this->seller, 'a');
        $offer = $this->service->save($this->seller, $this->data());
        $this->service->approve($offer, $this->admin);
        $oldTierId = $offer->tiers()->firstOrFail()->id;

        $this->service->save($this->seller, $this->data([
            'tiers' => [['min_quantity' => 3, 'discount_percent' => 7.0]],
        ]), $offer->fresh());

        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => MixMatchOfferTier::class,
            'auditable_id' => $oldTierId,
            'action' => 'deleted',
        ]);
    }

    public function test_notifications_link_to_the_offer_view_pages(): void
    {
        $this->makeProduct($this->seller, 'a');
        $offer = $this->service->save($this->seller, $this->data());

        $submitted = (new MixMatchOfferSubmitted($offer))->toDatabase($this->admin);
        $this->assertSame(
            AdminMixMatchOfferResource::getUrl('view', ['record' => $offer], panel: 'admin'),
            $submitted['actions'][0]['url'],
        );

        $decided = (new MixMatchOfferDecided($offer, MixMatchOfferDecided::DECISION_APPROVED))->toDatabase($this->seller);
        $this->assertSame(
            SellerMixMatchOfferResource::getUrl('view', ['record' => $offer], panel: 'seller'),
            $decided['actions'][0]['url'],
        );
    }

    public function test_editing_name_keeps_approval(): void
    {
        $this->makeProduct($this->seller, 'a');
        $offer = $this->service->save($this->seller, $this->data());
        $this->service->approve($offer, $this->admin);
        Notification::fake();

        $offer = $this->service->save($this->seller, $this->data(['name' => 'Renamed', 'is_active' => false]), $offer->fresh());

        $this->assertSame(MixMatchApprovalStatus::Approved, $offer->approval_status);
        $this->assertNotNull($offer->reviewed_at);
        $this->assertSame('Renamed', $offer->name);
        $this->assertCount(2, $offer->tiers);
        Notification::assertNothingSent();
    }

    public function test_seller_can_deactivate_an_approved_offer_whose_products_became_unsellable(): void
    {
        $product = $this->makeProduct($this->seller, 'a');
        $startsAt = now()->subDay()->toDateTimeString();
        $offer = $this->service->save($this->seller, $this->data(['starts_at' => $startsAt]));
        $this->service->approve($offer, $this->admin);
        $product->forceFill(['is_active' => false])->save();

        $offer = $this->service->save($this->seller, $this->data(['starts_at' => $startsAt, 'is_active' => false]), $offer->fresh());

        $this->assertFalse($offer->is_active);
        $this->assertSame(MixMatchApprovalStatus::Approved, $offer->approval_status);
    }

    public function test_changing_terms_still_needs_a_sellable_product(): void
    {
        $product = $this->makeProduct($this->seller, 'a');
        $startsAt = now()->subDay()->toDateTimeString();
        $offer = $this->service->save($this->seller, $this->data(['starts_at' => $startsAt]));
        $this->service->approve($offer, $this->admin);
        $product->forceFill(['is_active' => false])->save();

        $this->expectException(MixMatchOfferException::class);
        $this->service->save($this->seller, $this->data([
            'starts_at' => $startsAt,
            'tiers' => [['min_quantity' => 3, 'discount_percent' => 7.0]],
        ]), $offer->fresh());
    }

    public function test_approve_refuses_overlap_with_live_offer(): void
    {
        $this->makeProduct($this->seller, 'a');
        $first = $this->service->save($this->seller, $this->data(['name' => 'First']));
        $this->service->approve($first, $this->admin);

        $second = MixMatchOffer::factory()->withTiers([[2, 5]])->create([
            'seller_id' => $this->seller->id,
            'category_id' => $this->category->id,
        ]);

        try {
            $this->service->approve($second, $this->admin);
            $this->fail('Expected a MixMatchOfferException.');
        } catch (MixMatchOfferException $e) {
            $this->assertStringContainsString('First', $e->getMessage());
        }

        $this->assertSame(MixMatchApprovalStatus::Pending, $second->fresh()->approval_status);
    }

    public function test_pending_offer_does_not_block_a_new_offer_and_dates_apart_do_not_overlap(): void
    {
        $this->makeProduct($this->seller, 'a');
        $first = $this->service->save($this->seller, $this->data(['ends_at' => now()->addDays(5)->toDateTimeString()]));

        $this->service->save($this->seller, $this->data(['name' => 'Other']));
        $this->service->approve($first, $this->admin);

        $later = $this->service->save($this->seller, $this->data([
            'name' => 'Later',
            'starts_at' => now()->addDays(6)->toDateTimeString(),
        ]));

        $this->assertSame(MixMatchApprovalStatus::Pending, $later->approval_status);
    }

    public function test_save_refuses_overlap_with_approved_offer(): void
    {
        $this->makeProduct($this->seller, 'a');
        $first = $this->service->save($this->seller, $this->data());
        $this->service->approve($first, $this->admin);

        $this->expectException(MixMatchOfferException::class);
        $this->expectExceptionMessage('already covers');

        $this->service->save($this->seller, $this->data(['name' => 'Second']));
    }

    public function test_seller_cannot_edit_another_sellers_offer(): void
    {
        $this->makeProduct($this->seller, 'a');
        $offer = $this->service->save($this->seller, $this->data());

        $this->expectException(MixMatchOfferException::class);

        $this->service->save($this->makeSeller('two'), $this->data(), $offer);
    }

    public function test_reject_records_reason_and_notifies_seller(): void
    {
        $this->makeProduct($this->seller, 'a');
        $offer = $this->service->save($this->seller, $this->data());
        Notification::fake();

        $this->service->reject($offer, $this->admin, 'Too generous');

        $offer->refresh();
        $this->assertSame(MixMatchApprovalStatus::Rejected, $offer->approval_status);
        $this->assertSame('Too generous', $offer->rejection_reason);
        $this->assertSame($this->admin->id, (int) $offer->reviewed_by);
        Notification::assertSentTo($this->seller, MixMatchOfferDecided::class, fn ($n): bool => $n->decision === 'rejected');
    }

    public function test_suspend_stops_offer_being_live_and_notifies_seller(): void
    {
        $this->makeProduct($this->seller, 'a');
        $offer = $this->service->save($this->seller, $this->data());
        $this->service->approve($offer, $this->admin);
        $this->assertTrue($offer->fresh()->isLive());
        Notification::fake();

        $this->service->suspend($offer, $this->admin, 'Complaint');

        $offer->refresh();
        $this->assertFalse($offer->isLive());
        $this->assertSame(MixMatchApprovalStatus::Approved, $offer->approval_status);
        $this->assertSame('Complaint', $offer->suspension_reason);
        $this->assertSame(0, MixMatchOffer::live()->count());
        Notification::assertSentTo($this->seller, MixMatchOfferDecided::class, fn ($n): bool => $n->decision === 'suspended');

        $this->service->unsuspend($offer, $this->admin);

        $this->assertTrue($offer->fresh()->isLive());
    }

    protected function pendingOffer(): MixMatchOffer
    {
        $this->makeProduct($this->seller, 'a');

        return $this->service->save($this->seller, $this->data());
    }

    public function test_approve_only_works_on_a_pending_offer(): void
    {
        $offer = $this->pendingOffer();
        $this->service->approve($offer, $this->admin);
        $reviewedAt = $offer->fresh()->reviewed_at;
        $this->travel(5)->minutes();

        try {
            $this->service->approve($offer->fresh(), $this->admin);
            $this->fail('Approving an approved offer should be refused.');
        } catch (MixMatchOfferException) {
            $this->assertTrue($offer->fresh()->reviewed_at->eq($reviewedAt));
        }

    }

    public function test_approve_refuses_a_rejected_offer(): void
    {
        $offer = $this->rejectedOffer();

        $this->expectException(MixMatchOfferException::class);

        $this->service->approve($offer, $this->admin);
    }

    public function test_reject_refuses_an_approved_offer(): void
    {
        $offer = $this->pendingOffer();
        $this->service->approve($offer, $this->admin);

        try {
            $this->service->reject($offer->fresh(), $this->admin, 'Changed my mind');
            $this->fail('Rejecting an approved offer should be refused.');
        } catch (MixMatchOfferException) {
            $this->assertSame(MixMatchApprovalStatus::Approved, $offer->fresh()->approval_status);
            $this->assertNull($offer->fresh()->rejection_reason);
        }
    }

    public function test_reject_refuses_an_already_rejected_offer(): void
    {
        $offer = $this->rejectedOffer();

        $this->expectException(MixMatchOfferException::class);

        $this->service->reject($offer, $this->admin, 'Again');
    }

    public function test_suspend_refuses_pending_and_already_suspended_offers(): void
    {
        $offer = $this->pendingOffer();

        try {
            $this->service->suspend($offer, $this->admin, 'Too early');
            $this->fail('Suspending a pending offer should be refused.');
        } catch (MixMatchOfferException) {
            $this->assertNull($offer->fresh()->suspended_at);
        }

        $this->service->approve($offer, $this->admin);
        $this->service->suspend($offer->fresh(), $this->admin, 'First');

        $this->expectException(MixMatchOfferException::class);

        $this->service->suspend($offer->fresh(), $this->admin, 'Second');
    }

    public function test_unsuspend_refuses_an_offer_that_is_not_suspended(): void
    {
        $offer = $this->pendingOffer();
        $this->service->approve($offer, $this->admin);

        $this->expectException(MixMatchOfferException::class);

        $this->service->unsuspend($offer->fresh(), $this->admin);
    }

    protected function rejectedOffer(): MixMatchOffer
    {
        $offer = MixMatchOffer::factory()->create(['seller_id' => $this->seller->id, 'category_id' => $this->category->id]);
        $this->service->reject($offer, $this->admin, 'No');

        return $offer->fresh();
    }
}
