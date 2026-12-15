<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendSmsJob;
use App\Models\Accounting\AccountingJournalEntry;
use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\OrderTrackingLog;
use App\Models\ProductVariation;
use App\Models\Refund;
use App\Models\Role;
use App\Models\SubOrder;
use App\Models\User;
use App\Models\WalletTransaction;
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
}
