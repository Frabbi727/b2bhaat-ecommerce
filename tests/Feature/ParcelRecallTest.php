<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendSmsJob;
use App\Models\Accounting\AccountingJournalEntry;
use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderTrackingLog;
use App\Models\ProductVariation;
use App\Models\Refund;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SubOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Logistics\CourierStatusService;
use App\Services\Logistics\SelfDeliveryResolutionService;
use App\Services\Orders\ParcelRecallService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Support\MixedOrderFixture;
use Tests\TestCase;

/**
 * Parcel recall: an admin flags a dispatched parcel as recalled and settlement waits until it comes back.
 */
class ParcelRecallTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    private SubOrder $parcel;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);
        Queue::fake();

        $this->order = MixedOrderFixture::create('cod', 'unpaid');
        $this->order->update(['tracking_token' => 'tok-'.str_repeat('r', 30)]);
        $this->parcel = $this->order->subOrders->firstWhere('subtotal', 500);
        $this->setStatus('in_transit');
        $this->parcel->update(['tracking_number' => 'TRK-RECALL-1']);
        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id, 'is_active' => true]);
    }

    private function setStatus(string $slug): void
    {
        $this->parcel->update(['fulfillment_status_id' => FulfillmentStatus::where('slug', $slug)->value('id')]);
    }

    private function service(): ParcelRecallService
    {
        return app(ParcelRecallService::class);
    }

    /**
     * @return list<string>
     */
    private function smsPurposes(): array
    {
        $purposes = [];
        Queue::assertPushed(SendSmsJob::class, function (SendSmsJob $job) use (&$purposes): bool {
            $purposes[] = (new \ReflectionProperty($job, 'purpose'))->getValue($job);

            return true;
        });

        return $purposes;
    }

    public function test_open_recall_is_detected_from_columns(): void
    {
        $order = MixedOrderFixture::create('cod', 'unpaid');
        $parcel = $order->subOrders->first();

        $this->assertFalse($parcel->hasOpenRecall());
        $this->assertSame(0, SubOrder::withOpenRecall()->count());

        $parcel->update(['recall_requested_at' => now()]);

        $this->assertTrue($parcel->fresh()->hasOpenRecall());
        $this->assertSame(1, SubOrder::withOpenRecall()->count());

        $parcel->update(['recall_closed_at' => now()]);

        $this->assertFalse($parcel->fresh()->hasOpenRecall());
        $this->assertSame(0, SubOrder::withOpenRecall()->count());
    }

    public function test_admin_recalls_in_transit_parcel(): void
    {
        $this->service()->request($this->parcel, $this->admin, 'Buyer refused at the door');

        $parcel = $this->parcel->fresh();
        $this->assertTrue($parcel->hasOpenRecall());
        $this->assertSame($this->admin->id, $parcel->recall_requested_by_user_id);
        $this->assertSame('Buyer refused at the door', $parcel->recall_reason);

        $logs = OrderTrackingLog::where('sub_order_id', $parcel->id)->where('title', 'Recall requested by B2Bhaat')->get();
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('Buyer refused at the door', $logs->first()->description);

        Queue::assertPushed(SendSmsJob::class, 2);
        $this->assertEqualsCanonicalizing(['order_status_update', 'seller_parcel_recalled'], $this->smsPurposes());
    }

    public function test_recall_moves_no_stock_money_or_status(): void
    {
        $variation = ProductVariation::query()->orderBy('id')->firstOrFail();
        $variation->update(['stock_quantity' => 8]);
        $orderStatusId = $this->order->fresh()->fulfillment_status_id;
        $refunds = Refund::count();
        $wallets = WalletTransaction::count();
        $journals = AccountingJournalEntry::count();

        $this->service()->request($this->parcel, $this->admin, 'Wrong address');

        $this->assertSame(8, $variation->fresh()->stock_quantity);
        $this->assertSame($refunds, Refund::count());
        $this->assertSame($wallets, WalletTransaction::count());
        $this->assertSame($journals, AccountingJournalEntry::count());
        $this->assertSame('in_transit', $this->parcel->fresh()->fulfillmentStatus->slug);
        $this->assertSame($orderStatusId, $this->order->fresh()->fulfillment_status_id);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notDispatchedStatuses(): array
    {
        return [
            'unfulfilled' => ['unfulfilled'],
            'processing' => ['processing'],
            'delivered' => ['delivered'],
            'returned' => ['returned'],
            'cancelled' => ['cancelled'],
        ];
    }

    #[DataProvider('notDispatchedStatuses')]
    public function test_recall_refused_for_parcel_not_dispatched(string $slug): void
    {
        $this->setStatus($slug);
        // Changing the status in the fixture texts the buyer; only the recall's own SMS matters here
        Queue::fake();

        try {
            $this->service()->request($this->parcel, $this->admin, 'Too late');
            $this->fail('Expected a DomainException');
        } catch (DomainException) {
            $this->assertFalse($this->parcel->fresh()->hasOpenRecall());
            Queue::assertNotPushed(SendSmsJob::class);
        }
    }

    public function test_second_request_on_open_recall_is_refused(): void
    {
        $this->service()->request($this->parcel, $this->admin, 'First');

        // The second admin holds a stale copy loaded before the first recall
        $stale = SubOrder::findOrFail($this->parcel->id);
        $stale->setRelation('fulfillmentStatus', $this->parcel->fulfillmentStatus);

        $this->expectException(DomainException::class);
        try {
            $this->service()->request($stale, $this->admin, 'Second');
        } finally {
            $this->assertSame(1, OrderTrackingLog::where('sub_order_id', $this->parcel->id)->where('title', 'Recall requested by B2Bhaat')->count());
        }
    }

    public function test_withdraw_closes_recall_without_sms(): void
    {
        $this->service()->request($this->parcel, $this->admin, 'Mistake');
        Queue::assertPushed(SendSmsJob::class, 2);

        $this->service()->withdraw($this->parcel, $this->admin, 'Courier found the buyer');

        $parcel = $this->parcel->fresh();
        $this->assertFalse($parcel->hasOpenRecall());
        $this->assertSame(SubOrder::RECALL_WITHDRAWN, $parcel->recall_outcome);
        $this->assertNotNull($parcel->recall_closed_at);
        $log = OrderTrackingLog::where('sub_order_id', $parcel->id)->where('title', 'Recall withdrawn by B2Bhaat')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('Courier found the buyer', $log->description);
        Queue::assertPushed(SendSmsJob::class, 2);
    }

    public function test_withdraw_without_open_recall_is_refused(): void
    {
        $this->expectException(DomainException::class);

        $this->service()->withdraw($this->parcel, $this->admin, 'Nothing to withdraw');
    }

    public function test_close_if_open_does_nothing_without_an_open_recall(): void
    {
        $this->service()->closeIfOpen($this->parcel, SubOrder::RECALL_RETURNED);

        $this->assertNull($this->parcel->fresh()->recall_outcome);
    }

    /**
     * The courier parcel carries one line of $quantity units, taken from stock as checkout would.
     */
    private function addLine(SubOrder $parcel, int $quantity): ProductVariation
    {
        $variation = ProductVariation::query()->orderBy('id')->firstOrFail();
        $variation->update(['stock_quantity' => 8]);
        OrderItem::create([
            'sub_order_id' => $parcel->id,
            'product_id' => $variation->product_id,
            'variation_id' => $variation->id,
            'sales_channel_id' => SalesChannel::where('slug', 'retail')->value('id'),
            'unit_price' => 100.00,
            'original_unit_price' => 100.00,
            'quantity' => $quantity,
            'total_price' => 100.00 * $quantity,
            'commission_rate' => 10.00,
        ]);

        return $variation;
    }

    private function selfDeliveredParcel(): SubOrder
    {
        $parcel = $this->order->subOrders->firstWhere('is_self_delivered', true);
        $parcel->update(['fulfillment_status_id' => FulfillmentStatus::where('slug', 'in_transit')->value('id')]);

        return $parcel->fresh();
    }

    public function test_courier_returned_closes_recall_and_settles_as_today(): void
    {
        $variation = $this->addLine($this->parcel, 3);
        $this->service()->request($this->parcel, $this->admin, 'Buyer refused');

        app(CourierStatusService::class)->updateStatus($this->parcel, 'returned');

        $parcel = $this->parcel->fresh();
        $this->assertFalse($parcel->hasOpenRecall());
        $this->assertSame(SubOrder::RECALL_RETURNED, $parcel->recall_outcome);
        $this->assertNotNull($parcel->recall_closed_at);
        $this->assertSame('returned', $parcel->fulfillmentStatus->slug);
        $this->assertSame(11, $variation->fresh()->stock_quantity);
        $this->assertSame(0, Refund::count(), 'cash on delivery: nothing was paid');
    }

    public function test_prepaid_recalled_courier_parcel_records_refund_on_return(): void
    {
        $this->order = MixedOrderFixture::create('bkash', 'paid');
        $this->parcel = $this->order->subOrders->firstWhere('subtotal', 500);
        $this->setStatus('in_transit');
        $this->service()->request($this->parcel, $this->admin, 'Buyer refused');

        app(CourierStatusService::class)->updateStatus($this->parcel, 'returned');

        $refund = Refund::sole();
        $this->assertSame(Refund::STATUS_PENDING, $refund->status);
        $this->assertSame($this->parcel->fresh()->paidAmount(), (float) $refund->amount);
        $this->assertSame(SubOrder::RECALL_RETURNED, $this->parcel->fresh()->recall_outcome);
    }

    public function test_webhook_delivered_closes_recall_as_delivered(): void
    {
        $this->service()->request($this->parcel, $this->admin, 'Wrong address');

        $this->signedCourierPost(['tracking_number' => 'TRK-RECALL-1', 'status' => 'delivered'])->assertOk();

        $parcel = $this->parcel->fresh();
        $this->assertSame('delivered', $parcel->fulfillmentStatus->slug);
        $this->assertSame(SubOrder::RECALL_DELIVERED, $parcel->recall_outcome);
        $this->assertFalse($parcel->hasOpenRecall());
        $this->assertTrue(WalletTransaction::where('sub_order_id', $parcel->id)->where('transaction_type', WalletTransaction::TYPE_ESCROW_HOLD)->exists());
    }

    public function test_replacement_parcel_recall_closes_on_return(): void
    {
        $original = $this->selfDeliveredParcel();
        $this->parcel->update(['replaces_sub_order_id' => $original->id]);
        $this->assertTrue($this->parcel->fresh()->isReplacement());
        $this->service()->request($this->parcel, $this->admin, 'Courier lost it');

        app(CourierStatusService::class)->updateStatus($this->parcel, 'returned');

        $parcel = $this->parcel->fresh();
        $this->assertSame('returned', $parcel->fulfillmentStatus->slug);
        $this->assertSame(SubOrder::RECALL_RETURNED, $parcel->recall_outcome);
        $this->assertFalse($parcel->hasOpenRecall());
    }

    public function test_silent_self_delivery_close_skips_recalled_parcel(): void
    {
        $parcel = $this->selfDeliveredParcel();
        $parcel->update(['self_delivery_reminded_at' => now()->subDays(5), 'auto_confirm_after' => now()->subDay()]);
        $this->service()->request($parcel, $this->admin, 'Seller cannot reach buyer');

        $this->artisan('orders:close-silent-self-deliveries')->assertSuccessful();

        $parcel = $parcel->fresh();
        $this->assertSame('in_transit', $parcel->fulfillmentStatus->slug);
        $this->assertTrue($parcel->hasOpenRecall());

        // Without the recall the same parcel is closed, so the skip above is the recall's doing
        $this->service()->withdraw($parcel, $this->admin, 'False alarm');
        $this->artisan('orders:close-silent-self-deliveries')->assertSuccessful();
        $this->assertSame('delivered', $parcel->fresh()->fulfillmentStatus->slug);
    }

    public function test_recalled_cod_self_delivery_returned_by_admin_has_no_refund_or_seller_debit(): void
    {
        $parcel = $this->selfDeliveredParcel();
        $this->service()->request($parcel, $this->admin, 'Buyer unreachable');
        $wallets = WalletTransaction::count();

        app(SelfDeliveryResolutionService::class)->markReturnedByAdmin($parcel, $this->admin, 'Seller brought it back');

        $parcel = $parcel->fresh();
        $this->assertSame('returned', $parcel->fulfillmentStatus->slug);
        $this->assertSame(SubOrder::RECALL_RETURNED, $parcel->recall_outcome);
        $this->assertSame(0, Refund::count());
        $this->assertSame($wallets, WalletTransaction::count());
        $this->assertFalse(WalletTransaction::where('sub_order_id', $parcel->id)->where('transaction_type', WalletTransaction::TYPE_COD_SELF_COLLECTED)->exists());
    }

    public function test_buyer_confirm_closes_recall_as_delivered(): void
    {
        $parcel = $this->selfDeliveredParcel();
        $this->service()->request($parcel, $this->admin, 'Seller cannot reach buyer');

        app(SelfDeliveryResolutionService::class)->confirmByBuyer($parcel);

        $parcel = $parcel->fresh();
        $this->assertSame('delivered', $parcel->fulfillmentStatus->slug);
        $this->assertSame(SubOrder::RECALL_DELIVERED, $parcel->recall_outcome);
        $this->assertFalse($parcel->hasOpenRecall());
    }
}
