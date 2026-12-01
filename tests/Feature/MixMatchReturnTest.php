<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Admin\Resources\ReturnRequests\Pages\ListReturnRequests;
use App\Filament\Seller\Resources\ReturnRequests\Pages\ViewReturnRequest;
use App\Livewire\Storefront\OrderTracking;
use App\Models\Accounting\AccountingJournalLine;
use App\Models\Category;
use App\Models\FulfillmentStatus;
use App\Models\MixMatchOffer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\OrderTrackingLog;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\ProductVariation;
use App\Models\Refund;
use App\Models\ReturnRequest;
use App\Models\SalesChannel;
use App\Models\SellerWallet;
use App\Models\SubOrder;
use App\Models\User;
use App\Services\Accounting\EventPipeline\OrderPaymentJournalHandler;
use App\Services\Escrow\EscrowLedgerService;
use App\Services\Logistics\CourierStatusService;
use App\Services\Orders\OrderDisputeService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * R4 / §7 option A: returning part of a Mix & Match parcel re-tiers the units the buyer keeps; the discount those
 * units lose comes out of the refund, never below ৳0.
 */
class MixMatchReturnTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $customer;

    private OrderDisputeService $disputes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);

        $this->seller = User::where('email', 'seller@nailsfactory.com')->firstOrFail();
        $this->customer = User::where('email', 'customer@retail.com')->firstOrFail();
        $this->disputes = app(OrderDisputeService::class);
    }

    /**
     * @param  list<array{0: int, 1: float}>  $tiers  [[min_quantity, discount_percent], ...]
     */
    private function offer(array $tiers): MixMatchOffer
    {
        $categoryId = ProductVariation::query()->orderBy('id')->firstOrFail()->product->category_id;

        return MixMatchOffer::factory()->approved()->withTiers($tiers)->create([
            'seller_id' => $this->seller->id,
            'category_id' => $categoryId,
        ]);
    }

    /**
     * A delivered, prepaid parcel (no delivery fee, optional coupon) with commission at 10% on every line.
     *
     * @param  list<array{quantity: int, paid: float, original: float, percent: float|null}>  $lines
     * @param  list<array{min_quantity: int, discount_percent: float}>|null  $tierSnapshot  tiers kept on the order items (null = order placed before the snapshot existed)
     * @return array{0: SubOrder, 1: list<OrderItem>}
     */
    private function deliveredParcel(MixMatchOffer $offer, array $lines, float $coupon = 0.0, ?array $tierSnapshot = null): array
    {
        $subtotal = round(array_sum(array_map(fn (array $line): float => $line['paid'] * $line['quantity'], $lines)), 2);
        $number = 'ORD-MM-'.uniqid();
        $order = Order::create([
            'order_number' => $number,
            'customer_id' => $this->customer->id,
            'order_status_id' => OrderStatus::where('slug', 'confirmed')->value('id'),
            'payment_status_id' => PaymentStatus::where('slug', 'paid')->value('id'),
            'payment_method_id' => PaymentMethod::where('slug', 'bkash')->value('id'),
            'shipping_address' => ['city' => 'Dhaka', 'recipient_phone' => '8801711000000'],
            'shipping_amount' => 0,
            'discount_amount' => $coupon,
            'coupon_code' => $coupon > 0 ? 'SAVE' : null,
            'total_amount' => round($subtotal - $coupon, 2),
        ]);

        $subOrder = SubOrder::create([
            'parent_order_id' => $order->id,
            'seller_id' => $this->seller->id,
            'sub_order_number' => $number.'-A',
            'fulfillment_status_id' => FulfillmentStatus::where('slug', 'out_for_delivery')->value('id'),
            'courier_name' => 'Steadfast Courier',
            'tracking_number' => 'TRK-'.$number,
            'subtotal' => $subtotal,
            'commission_amount' => round($subtotal * 0.10, 2),
            'shipping_amount' => 0,
            'is_self_delivered' => false,
            'handover_code' => '4321',
        ]);

        $variations = ProductVariation::query()->orderBy('id')->take(count($lines))->get();
        $items = [];
        foreach (array_values($lines) as $index => $line) {
            $items[] = OrderItem::create([
                'sub_order_id' => $subOrder->id,
                'product_id' => $variations[$index % $variations->count()]->product_id,
                'variation_id' => $variations[$index % $variations->count()]->id,
                'sales_channel_id' => SalesChannel::where('slug', 'retail')->value('id'),
                'unit_price' => $line['paid'],
                'original_unit_price' => $line['original'],
                'quantity' => $line['quantity'],
                'total_price' => $line['paid'] * $line['quantity'],
                'commission_rate' => 10,
                'mix_match_offer_id' => $offer->id,
                'mix_match_percent' => $line['percent'],
                'mix_match_tiers' => $tierSnapshot,
            ]);
        }

        app(OrderPaymentJournalHandler::class)->recordPrepaidPayment($order);
        app(EscrowLedgerService::class)->holdInEscrow($subOrder);
        app(CourierStatusService::class)->updateStatus($subOrder, 'delivered');

        return [$subOrder->fresh(), $items];
    }

    /**
     * 20 units at ৳100 bought at 10% off (two products, 10 each): tiers 10 → 5%, 20 → 10%; paid ৳1,800.
     *
     * @return array{0: SubOrder, 1: list<OrderItem>}
     */
    private function twentyUnitParcel(): array
    {
        $offer = $this->offer([[10, 5], [20, 10]]);

        return $this->deliveredParcel($offer, [
            ['quantity' => 10, 'paid' => 90.00, 'original' => 100.00, 'percent' => 10.00],
            ['quantity' => 10, 'paid' => 90.00, 'original' => 100.00, 'percent' => 10.00],
        ]);
    }

    /**
     * @param  array<int, int>  $quantities  order item id => units coming back
     */
    private function returnItems(SubOrder $subOrder, array $quantities): ReturnRequest
    {
        $request = $this->disputes->submitReturnRequest($subOrder->fresh(), $this->customer, [
            'reason' => 'damaged_goods',
            'requested_action' => 'refund',
            'description' => 'Some pieces arrived cracked.',
            'items' => $quantities,
        ]);

        $this->disputes->resolveReturnRequest($request, ReturnRequest::STATUS_APPROVED, 'Accepted');

        return $request->fresh();
    }

    private function refundFor(ReturnRequest $request): float
    {
        return round((float) $request->items()->sum('refund_amount'), 2);
    }

    private function heldBalance(): float
    {
        return (float) SellerWallet::where('seller_id', $this->seller->id)->value('escrow_held_balance');
    }

    private function assertBooksBalance(): void
    {
        $this->assertSame(
            round((float) AccountingJournalLine::query()->sum('debit'), 2),
            round((float) AccountingJournalLine::query()->sum('credit'), 2),
        );
    }

    public function test_partial_return_deducts_lost_discount(): void
    {
        [$parcel, [$first]] = $this->twentyUnitParcel();
        $heldBefore = $this->heldBalance();

        $request = $this->returnItems($parcel, [$first->id => 5]);

        // 15 kept units drop from 10% to 5%: 15 × ৳5 = ৳75 off the ৳450 paid for the 5 returned
        $this->assertEqualsWithDelta(375.00, $this->refundFor($request), 0.001);
        $this->assertEqualsWithDelta(375.00, (float) Refund::where('return_request_id', $request->id)->value('amount'), 0.001);
        $this->assertEqualsWithDelta(75.00, (float) $request->items()->sum('offer_adjustment'), 0.001);

        // Seller gives back ৳375 of goods less its 10% commission
        $line = $request->items()->firstOrFail();
        $this->assertEqualsWithDelta(37.50, (float) $line->commission_amount, 0.001);
        $this->assertEqualsWithDelta(337.50, (float) $line->seller_amount, 0.001);
        $this->assertEqualsWithDelta($heldBefore - 337.50, $this->heldBalance(), 0.001);
        $this->assertBooksBalance();
    }

    public function test_second_return_uses_cumulative_adjustment(): void
    {
        [$parcel, [$first, $second]] = $this->twentyUnitParcel();
        $this->returnItems($parcel, [$first->id => 5]);

        // 9 kept units fall below every tier: 9 × ৳10 = ৳90 owed, ৳75 already deducted → ৳15 more
        $request = $this->returnItems($parcel, [$second->id => 6]);

        $this->assertEqualsWithDelta(525.00, $this->refundFor($request), 0.001);
        $this->assertEqualsWithDelta(15.00, (float) $request->items()->sum('offer_adjustment'), 0.001);
        $this->assertEqualsWithDelta(900.00, (float) Refund::where('sub_order_id', $parcel->id)->sum('amount'), 0.001);
    }

    public function test_later_return_at_the_same_tier_gives_back_part_of_the_earlier_deduction(): void
    {
        [$parcel, [$first, $second]] = $this->twentyUnitParcel();
        $this->returnItems($parcel, [$first->id => 5]);

        // 14 kept units still at 5%: 14 × ৳5 = ৳70 owed, ৳75 already deducted → ৳5 comes back
        $request = $this->returnItems($parcel, [$second->id => 1]);

        $this->assertEqualsWithDelta(-5.00, (float) $request->items()->sum('offer_adjustment'), 0.001);
        $this->assertEqualsWithDelta(95.00, $this->refundFor($request), 0.001);
    }

    public function test_returning_rest_after_adjusted_return_refunds_total_paid(): void
    {
        [$parcel, [$first, $second]] = $this->twentyUnitParcel();
        $heldBefore = $this->heldBalance();
        $this->returnItems($parcel, [$first->id => 5]);

        $rest = $this->returnItems($parcel, [$first->id => 5, $second->id => 10]);

        $this->assertEqualsWithDelta(1425.00, $this->refundFor($rest), 0.001, 'The ৳75 deducted earlier comes back');
        $this->assertEqualsWithDelta(0.00, (float) $rest->items()->sum('offer_adjustment'), 0.001);
        $this->assertEqualsWithDelta(1800.00, (float) Refund::where('sub_order_id', $parcel->id)->sum('amount'), 0.001);
        $this->assertEqualsWithDelta($heldBefore - 1620.00, $this->heldBalance(), 0.001, 'Seller gives back everything less commission');
        $this->assertEqualsWithDelta(0.00, app(EscrowLedgerService::class)->heldAmountFor($parcel), 0.001);
        $this->assertBooksBalance();
    }

    public function test_completing_return_explains_earlier_deductions_given_back(): void
    {
        [$parcel, [$first, $second]] = $this->twentyUnitParcel();
        $this->returnItems($parcel, [$first->id => 5]);
        $this->assertStringNotContainsString('Earlier bulk discount', (string) OrderTrackingLog::where('sub_order_id', $parcel->id)->latest('id')->value('description'));

        $this->returnItems($parcel, [$first->id => 5, $second->id => 10]);

        $this->assertStringEndsWith(' Earlier bulk discount deductions returned +৳75.00.', (string) OrderTrackingLog::where('sub_order_id', $parcel->id)->latest('id')->value('description'));
    }

    public function test_admin_returns_table_shows_the_offer_adjustment(): void
    {
        [$parcel, [$first]] = $this->twentyUnitParcel();
        $request = $this->returnItems($parcel, [$first->id => 5]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::where('email', 'admin@b2bhaat.com')->firstOrFail());

        Livewire::test(ListReturnRequests::class)
            ->assertCanSeeTableRecords([$request])
            ->assertTableColumnStateSet('offer_adjustment', '−৳75.00', $request);
    }

    public function test_refund_floored_at_zero_when_lost_discount_exceeds_refund(): void
    {
        $offer = $this->offer([[10, 5], [50, 10]]);
        [$parcel, [$line]] = $this->deliveredParcel($offer, [
            ['quantity' => 50, 'paid' => 90.00, 'original' => 100.00, 'percent' => 10.00],
        ]);

        // 49 kept units lose 5%: ৳245 owed, but only the ৳90 refund can be kept back
        $request = $this->returnItems($parcel, [$line->id => 1]);

        $this->assertEqualsWithDelta(0.00, $this->refundFor($request), 0.001);
        $this->assertEqualsWithDelta(90.00, (float) $request->items()->sum('offer_adjustment'), 0.001);
        $this->assertSame(0, Refund::where('return_request_id', $request->id)->count());
        $this->assertEqualsWithDelta(0.00, (float) $request->items()->sum('seller_amount'), 0.001);
        $this->assertBooksBalance();
    }

    public function test_flash_priced_line_counts_but_is_never_adjusted(): void
    {
        $offer = $this->offer([[10, 5], [20, 10]]);
        [$parcel, [$offerLine, $flashLine]] = $this->deliveredParcel($offer, [
            ['quantity' => 10, 'paid' => 90.00, 'original' => 100.00, 'percent' => 10.00],
            ['quantity' => 10, 'paid' => 80.00, 'original' => 80.00, 'percent' => null],
        ]);

        // 14 kept units → 5%; only the 9 kept offer-priced units lose 5%: 9 × ৳5 = ৳45, all on the offer line
        $request = $this->returnItems($parcel, [$offerLine->id => 1, $flashLine->id => 5]);

        $lines = $request->items()->get()->keyBy('order_item_id');
        $this->assertEqualsWithDelta(0.00, (float) $lines[$flashLine->id]->offer_adjustment, 0.001);
        $this->assertEqualsWithDelta(400.00, (float) $lines[$flashLine->id]->refund_amount, 0.001);
        $this->assertEqualsWithDelta(45.00, (float) $lines[$offerLine->id]->offer_adjustment, 0.001);
        $this->assertEqualsWithDelta(45.00, (float) $lines[$offerLine->id]->refund_amount, 0.001);
        $this->assertEqualsWithDelta(445.00, $this->refundFor($request), 0.001);
    }

    /**
     * Review fix: proportional rounding must never push a line's adjustment past its own refund (goods − coupon
     * share). Spread by goods, the last line would take ৳5.60 against a ৳5.59 refund.
     */
    public function test_no_line_refund_goes_below_zero_when_adjustment_is_just_under_the_refund(): void
    {
        $offer = $this->offer([[4, 10]]);
        [$parcel, [$a, $b, $c]] = $this->deliveredParcel($offer, [
            ['quantity' => 1, 'paid' => 52.79, 'original' => 58.66, 'percent' => 10.00],
            ['quantity' => 1, 'paid' => 90.07, 'original' => 100.08, 'percent' => 10.00],
            ['quantity' => 1, 'paid' => 5.77, 'original' => 6.41, 'percent' => 10.00],
            ['quantity' => 1, 'paid' => 1296.72, 'original' => 1440.80, 'percent' => 10.00],
        ], coupon: 43.99);

        // The kept unit falls below 4 → 0%: loses ৳144.08 against ৳144.10 the three lines would refund
        $request = $this->returnItems($parcel, [$a->id => 1, $b->id => 1, $c->id => 1]);

        $lines = $request->items()->get();
        $this->assertEqualsWithDelta(144.08, (float) $lines->sum('offer_adjustment'), 0.001);
        $this->assertEqualsWithDelta(0.02, $this->refundFor($request), 0.001);
        foreach ($lines as $line) {
            $this->assertGreaterThanOrEqual(0.0, (float) $line->refund_amount, "Line {$line->order_item_id} refund");
        }
        $this->assertBooksBalance();
    }

    public function test_return_uses_order_snapshot_after_offer_changes(): void
    {
        [$parcel, [$first]] = $this->twentyUnitParcel();
        $offer = MixMatchOffer::findOrFail($first->mix_match_offer_id);

        $offer->update(['name' => 'Renamed after the order']);
        $offer->forceFill(['suspended_at' => now()])->save();
        $offer->delete();
        $first->product->update(['category_id' => Category::create(['name' => 'Elsewhere', 'slug' => 'elsewhere', 'is_active' => true])->id]);

        $request = $this->returnItems($parcel, [$first->id => 5]);

        $this->assertEqualsWithDelta(375.00, $this->refundFor($request), 0.001);
        $this->assertEqualsWithDelta(75.00, (float) $request->items()->sum('offer_adjustment'), 0.001);
    }

    public function test_return_re_tiers_against_tiers_bought_under_after_seller_edits_them(): void
    {
        $offer = $this->offer([[10, 5], [20, 10]]);
        [$parcel, [$first]] = $this->deliveredParcel($offer, [
            ['quantity' => 10, 'paid' => 90.00, 'original' => 100.00, 'percent' => 10.00],
            ['quantity' => 10, 'paid' => 90.00, 'original' => 100.00, 'percent' => 10.00],
        ], tierSnapshot: [['min_quantity' => 10, 'discount_percent' => 5.0], ['min_quantity' => 20, 'discount_percent' => 10.0]]);

        // The seller replaces the ladder after the order: with these tiers the 15 kept units would lose all 10%
        $offer->tiers()->delete();
        $offer->tiers()->create(['min_quantity' => 1000, 'discount_percent' => 5]);

        $request = $this->returnItems($parcel, [$first->id => 5]);

        $this->assertEqualsWithDelta(375.00, $this->refundFor($request), 0.001);
        $this->assertEqualsWithDelta(75.00, (float) $request->items()->sum('offer_adjustment'), 0.001);
    }

    public function test_settled_return_shows_offer_adjustment_to_buyer_and_in_tracking_log(): void
    {
        [$parcel, [$first, $second]] = $this->twentyUnitParcel();
        $adjusted = $this->returnItems($parcel, [$first->id => 5]);

        $this->assertStringEndsWith(' Bulk discount adjusted −৳75.00.', (string) OrderTrackingLog::where('sub_order_id', $parcel->id)->latest('id')->value('description'));

        // 14 kept units still at 5%: ৳5 of the earlier deduction comes back
        $this->returnItems($parcel, [$second->id => 1]);
        $this->assertStringEndsWith(' Bulk discount adjusted +৳5.00.', (string) OrderTrackingLog::where('sub_order_id', $parcel->id)->latest('id')->value('description'));

        $this->actingAs($this->customer);
        Livewire::test(OrderTracking::class, ['orderNumber' => $parcel->order->order_number])
            ->assertSee('Bulk discount adjusted: −৳75.00')
            ->assertSee('Bulk discount adjusted: +৳5.00');

        Filament::setCurrentPanel(Filament::getPanel('seller'));
        $this->actingAs($this->seller);
        Livewire::test(ViewReturnRequest::class, ['record' => $adjusted->getRouteKey()])
            ->assertSee('Offer adjustment')
            ->assertSee('−৳75.00');
    }

    public function test_order_tracking_return_form_shows_adjustment_preview(): void
    {
        $offer = $this->offer([[10, 5], [50, 10]]);
        [$parcel, [$line]] = $this->deliveredParcel($offer, [
            ['quantity' => 50, 'paid' => 90.00, 'original' => 100.00, 'percent' => 10.00],
        ]);
        [$twenty, [$first, $second]] = $this->twentyUnitParcel();
        $this->actingAs($this->customer);

        Livewire::test(OrderTracking::class, ['orderNumber' => $twenty->order->order_number])
            ->call('openReturnModal', $twenty->id)
            ->assertDontSee('Bulk discount adjusted')
            ->set("returnQuantities.{$first->id}", 5)
            ->set("returnQuantities.{$second->id}", 0)
            ->assertSee('Bulk discount adjusted: −৳75.00')
            ->assertDontSee('Refund ৳0 — your bulk discount changed');

        Livewire::test(OrderTracking::class, ['orderNumber' => $parcel->order->order_number])
            ->call('openReturnModal', $parcel->id)
            ->set("returnQuantities.{$line->id}", 1)
            ->assertSee('Bulk discount adjusted: −৳90.00')
            ->assertSee('Refund ৳0 — your bulk discount changed');
    }
}
