<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ReleaseDeliveredEscrowCommand;
use App\Jobs\LogAuditJob;
use App\Jobs\SendSmsJob;
use App\Models\Accounting\AccountingJournalEntry;
use App\Models\FulfillmentStatus;
use App\Models\OrderTrackingLog;
use App\Models\PaymentMethod;
use App\Models\ReturnRequest;
use App\Models\SellerAccounting\SellerJournalEntry;
use App\Models\SubOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Logistics\SelfDeliveryResolutionService;
use App\Services\Logistics\SelfDeliveryService;
use App\Services\Settings\StoreConfigurationService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An admin can take back a status mistake on a self-delivered parcel, and the undo never moves money.
 */
class SelfDeliveryMistakeUndoTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected User $admin;

    protected SubOrder $subOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);
        Queue::fake();

        $this->seller = User::where('email', 'seller@nailsfactory.com')->firstOrFail();
        $this->admin = User::where('email', 'admin@b2bhaat.com')->firstOrFail();
        $this->subOrder = SubOrder::where('seller_id', $this->seller->id)->firstOrFail();

        $this->subOrder->order->update(['payment_method_id' => PaymentMethod::where('slug', 'cod')->value('id')]);
        $this->subOrder->update(['commission_amount' => 50]);
    }

    private function service(): SelfDeliveryResolutionService
    {
        return app(SelfDeliveryResolutionService::class);
    }

    /** Dispatches the parcel, then lets the daily job close it as delivered past its deadline. */
    private function autoClosedParcel(): SubOrder
    {
        $this->travel(-3)->days();
        app(SelfDeliveryService::class)->dispatchSelfDelivery($this->subOrder->fresh());
        $this->travelBack();

        $this->service()->run();
        $this->travel(5)->days();
        $this->service()->run();

        $parcel = $this->subOrder->fresh();
        $this->assertSame('delivered', $parcel->fulfillmentStatus->slug);

        return $parcel;
    }

    private function chargeCount(string $type): int
    {
        return WalletTransaction::where('sub_order_id', $this->subOrder->id)->where('transaction_type', $type)->count();
    }

    public function test_reopen_delivered_moves_parcel_back_without_touching_money(): void
    {
        $parcel = $this->autoClosedParcel();
        $walletRows = WalletTransaction::orderBy('id')->get()->toArray();
        $journalCount = AccountingJournalEntry::count() + SellerJournalEntry::count();
        Queue::fake();

        $this->assertTrue(SelfDeliveryResolutionService::canReopenDelivered($parcel));
        $this->service()->reopenDelivered($parcel, $this->admin, 'Seller marked it by mistake');

        $parcel = $this->subOrder->fresh();
        $this->assertSame('out_for_delivery', $parcel->fulfillmentStatus->slug);
        $this->assertNull($parcel->delivery_confirmed_by);
        $this->assertNull($parcel->handover_confirmed_at);
        $this->assertNull($parcel->self_delivery_reminded_at);
        $this->assertEqualsWithDelta(
            now()->addDays(app(StoreConfigurationService::class)->getSelfDeliveryAutoConfirmDays())->getTimestamp(),
            $parcel->auto_confirm_after->getTimestamp(),
            5,
        );

        $this->assertEquals($walletRows, WalletTransaction::orderBy('id')->get()->toArray());
        $this->assertSame($journalCount, AccountingJournalEntry::count() + SellerJournalEntry::count());

        $log = OrderTrackingLog::where('sub_order_id', $parcel->id)->where('title', 'Corrected by admin: not delivered yet')->first();
        $this->assertNotNull($log);
        $this->assertSame('Seller marked it by mistake', $log->description);
        $this->assertSame('Admin review', $log->hub_location);

        Queue::assertNotPushed(SendSmsJob::class);
    }

    public function test_reopened_then_buyer_confirms_settles_once(): void
    {
        $this->service()->reopenDelivered($this->autoClosedParcel(), $this->admin, 'Not delivered yet');
        $this->assertSame(1, $this->chargeCount(WalletTransaction::TYPE_COD_SELF_COLLECTED));

        $this->service()->confirmByBuyer($this->subOrder->fresh());

        $this->assertSame('delivered', $this->subOrder->fresh()->fulfillmentStatus->slug);
        $this->assertSame(1, $this->chargeCount(WalletTransaction::TYPE_COD_SELF_COLLECTED));
    }

    public function test_reopened_then_returned_reverses_original_charge(): void
    {
        $this->service()->reopenDelivered($this->autoClosedParcel(), $this->admin, 'Not delivered yet');

        $this->service()->markReturnedByAdmin($this->subOrder->fresh(), $this->admin, 'Came back');

        $this->assertSame('returned', $this->subOrder->fresh()->fulfillmentStatus->slug);
        $this->assertSame(1, $this->chargeCount(WalletTransaction::TYPE_COD_SELF_COLLECTED_REVERSAL));
    }

    /** @return array<string, array{string}> */
    public static function confirmedByAnyoneButAutoOrAdmin(): array
    {
        return [
            'buyer confirmed' => [SubOrder::CONFIRMED_BY_BUYER],
            'handover code' => [SubOrder::CONFIRMED_BY_CODE],
        ];
    }

    #[DataProvider('confirmedByAnyoneButAutoOrAdmin')]
    public function test_reopen_refused_when_buyer_confirmed_or_handover_code(string $confirmedBy): void
    {
        $parcel = $this->autoClosedParcel();
        $parcel->update(['delivery_confirmed_by' => $confirmedBy]);

        $this->assertFalse(SelfDeliveryResolutionService::canReopenDelivered($parcel->fresh()));
        $this->expectException(DomainException::class);

        try {
            $this->service()->reopenDelivered($parcel->fresh(), $this->admin, 'Try');
        } finally {
            $this->assertSame('delivered', $this->subOrder->fresh()->fulfillmentStatus->slug);
        }
    }

    public function test_reopen_refused_with_return_request(): void
    {
        $parcel = $this->autoClosedParcel();
        ReturnRequest::create([
            'sub_order_id' => $parcel->id, 'customer_id' => $this->admin->id, 'reason' => 'damaged',
            'requested_action' => 'refund', 'description' => 'test', 'status' => ReturnRequest::STATUS_PENDING,
        ]);

        $this->expectException(DomainException::class);

        try {
            $this->service()->reopenDelivered($parcel->fresh(), $this->admin, 'Try');
        } finally {
            $this->assertSame('delivered', $this->subOrder->fresh()->fulfillmentStatus->slug);
        }
    }

    public function test_reopen_refused_with_released_escrow(): void
    {
        $parcel = $this->autoClosedParcel();
        WalletTransaction::where('sub_order_id', $parcel->id)->firstOrFail()->replicate()->forceFill([
            'transaction_type' => WalletTransaction::TYPE_ESCROW_RELEASE,
        ])->save();

        $this->assertFalse(SelfDeliveryResolutionService::canReopenDelivered($parcel->fresh()));
        $this->expectException(DomainException::class);
        $this->service()->reopenDelivered($parcel->fresh(), $this->admin, 'Try');
    }

    public function test_reopen_refused_on_stale_model_already_reopened(): void
    {
        $stale = $this->autoClosedParcel();

        $this->service()->reopenDelivered($stale->fresh(), $this->admin, 'First admin');

        $this->expectException(DomainException::class);
        $this->service()->reopenDelivered($stale, $this->admin, 'Second admin');
    }

    public function test_reopen_audit_row_records_old_and_new_status_and_handover_time(): void
    {
        $parcel = $this->autoClosedParcel();
        $deliveredId = $parcel->fulfillment_status_id;
        $handoverAt = $parcel->handover_confirmed_at->toDateTimeString();

        $this->service()->reopenDelivered($parcel, $this->admin, 'Seller marked it by mistake');

        $outForDeliveryId = FulfillmentStatus::where('slug', 'out_for_delivery')->value('id');
        $payloads = Queue::pushed(LogAuditJob::class)->map(fn (LogAuditJob $job): array => $job->payload)
            ->filter(fn (array $payload): bool => ($payload['auditable_id'] ?? null) === $parcel->id
                && ($payload['new_values']['fulfillment_status_id'] ?? null) === $outForDeliveryId);

        $this->assertCount(1, $payloads, 'The reopen is audited once');
        $entry = $payloads->first();
        $this->assertSame($deliveredId, $entry['old_values']['fulfillment_status_id']);
        $this->assertSame($handoverAt, $entry['old_values']['handover_confirmed_at']);
        $this->assertNull($entry['new_values']['handover_confirmed_at']);
    }

    public function test_escrow_clock_restarts_from_the_second_delivery_after_a_reopen(): void
    {
        $parcel = $this->autoClosedParcel();
        WalletTransaction::where('sub_order_id', $parcel->id)->firstOrFail()->replicate()->forceFill([
            'transaction_type' => WalletTransaction::TYPE_ESCROW_HOLD,
        ])->save();
        $deliveredStatusId = (int) FulfillmentStatus::where('slug', 'delivered')->value('id');
        $due = fn (): bool => ReleaseDeliveredEscrowCommand::isDueForRelease(
            ReleaseDeliveredEscrowCommand::releasableParcels($deliveredStatusId)->whereKey($parcel->id)->firstOrFail(),
            now()->subHours(app(StoreConfigurationService::class)->getEscrowHoldingPeriodHours()),
        );

        $this->travel(3)->days();
        $this->assertTrue($due(), 'Original delivery is long past the holding period');

        $this->service()->reopenDelivered($this->subOrder->fresh(), $this->admin, 'Not delivered yet');
        $this->travel(1)->days();
        $this->service()->confirmByBuyer($this->subOrder->fresh());
        $this->assertSame('delivered', $this->subOrder->fresh()->fulfillmentStatus->slug);

        $this->travel(40)->hours();
        $this->assertFalse($due(), 'Only 40 hours after the second delivery');
        $this->assertEqualsWithDelta(now()->subHours(40)->getTimestamp(), $this->subOrder->fresh()->deliveredAt()->getTimestamp(), 5);

        $this->travel(10)->hours();
        $this->assertTrue($due(), '50 hours after the second delivery');
    }
}
