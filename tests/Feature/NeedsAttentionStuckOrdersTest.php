<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\Refund;
use App\Models\Role;
use App\Models\SubOrder;
use App\Models\User;
use App\Services\Escrow\EscrowLedgerService;
use App\Services\Orders\OrderStatusReconciler;
use App\Services\Orders\ParcelRecallService;
use App\Services\Support\NeedsAttentionService;
use Carbon\Carbon;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Support\MixedOrderFixture;
use Tests\TestCase;

/**
 * Needs Attention, stuck orders: each check lists what the cron command or admin should have handled by now, and
 * nothing that is still inside its time limit.
 */
class NeedsAttentionStuckOrdersTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);
        Queue::fake();

        $this->start = Carbon::parse('2026-12-01 10:00:00');
        Carbon::setTestNow($this->start);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): NeedsAttentionService
    {
        return app(NeedsAttentionService::class);
    }

    private function setParcelStatus(SubOrder $parcel, string $slug): void
    {
        $parcel->update(['fulfillment_status_id' => FulfillmentStatus::where('slug', $slug)->value('id')]);
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyItem(string $action, string $reasonPrefix): array
    {
        $items = $this->service()->stuckItems();

        $this->assertCount(1, $items, 'Expected exactly one stuck item, got: '.json_encode($items->pluck('reason')));
        $this->assertSame(1, $this->service()->count());

        $item = $items->first();
        $this->assertSame($action, $item['action']);
        $this->assertStringStartsWith($reasonPrefix, $item['reason']);

        return $item;
    }

    private function assertNothingStuck(): void
    {
        $this->assertCount(0, $this->service()->stuckItems());
        $this->assertSame(0, $this->service()->count());
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public static function recallParcels(): array
    {
        return [
            'courier parcel' => [false, 'open_courier'],
            'self-delivered parcel' => [true, 'open_self_delivery'],
        ];
    }

    #[DataProvider('recallParcels')]
    public function test_lists_stale_recall(bool $selfDelivered, string $action): void
    {
        $order = MixedOrderFixture::create('cod', 'unpaid');
        $parcel = $order->subOrders->firstWhere('is_self_delivered', $selfDelivered);
        $admin = User::factory()->create(['role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id, 'is_active' => true]);
        app(ParcelRecallService::class)->request($parcel, $admin, 'Buyer refused on the phone');

        Carbon::setTestNow($this->start->copy()->addDays(NeedsAttentionService::STALE_DAYS));
        $item = $this->onlyItem($action, 'Recall requested 5 days ago, not back yet');
        $this->assertSame("recall:{$parcel->id}", $item['key']);
        $this->assertSame("{$order->order_number} #{$parcel->sub_order_number}", $item['reference']);
        $this->assertSame($order->id, $item['order_id']);
        $this->assertTrue($item['since']->equalTo($this->start));

        Carbon::setTestNow($this->start->copy()->addDays(NeedsAttentionService::STALE_DAYS - 1));
        $this->assertNothingStuck();
    }

    public function test_lists_order_status_mismatch_with_fix_status_action(): void
    {
        $order = MixedOrderFixture::create('cod', 'unpaid');
        $order->update(['order_status_id' => OrderStatus::where('slug', 'completed')->value('id')]);

        $item = $this->onlyItem('fix_status', 'Order says Completed, parcels say Processing');
        $this->assertSame("mismatch:{$order->id}", $item['key']);
        $this->assertSame($order->order_number, $item['reference']);

        // Orders nobody touched in 180 days are not scanned
        Carbon::setTestNow($this->start->copy()->addDays(181));
        $this->assertNothingStuck();

        // Fix status clears it
        Carbon::setTestNow($this->start);
        app(OrderStatusReconciler::class)->reconcile($order);
        $this->assertNothingStuck();
    }

    public function test_skips_order_without_parcels(): void
    {
        Order::create([
            'order_number' => 'ORD-EMPTY-1',
            'customer_id' => User::where('email', 'customer@retail.com')->value('id'),
            'order_status_id' => OrderStatus::where('slug', 'completed')->value('id'),
            'payment_status_id' => PaymentStatus::where('slug', 'unpaid')->value('id'),
            'payment_method_id' => PaymentMethod::where('slug', 'cod')->value('id'),
            'shipping_address' => ['city' => 'Dhaka'],
            'total_amount' => 100.00,
        ]);

        $this->assertNothingStuck();
    }

    public function test_lists_escrow_held_past_window(): void
    {
        $order = MixedOrderFixture::create('mock_gateway', 'paid');
        $parcel = $order->subOrders->firstWhere('is_self_delivered', true);
        $this->setParcelStatus($parcel, 'delivered');
        app(EscrowLedgerService::class)->holdInEscrow($parcel);

        // Default release window is 48 h, so the parcel is listed once 72 h have passed
        Carbon::setTestNow($this->start->copy()->addHours(72));
        $item = $this->onlyItem('open_order', 'Delivered 3 days ago, escrow still held');
        $this->assertSame("escrow:{$parcel->id}", $item['key']);
        $this->assertSame("{$order->order_number} #{$parcel->sub_order_number}", $item['reference']);
        $this->assertTrue($item['since']->equalTo($this->start));

        // Past the release window but inside the extra day: the next cron run should still release it
        Carbon::setTestNow($this->start->copy()->addHours(71));
        $this->assertNothingStuck();
    }

    public function test_lists_old_pending_refund(): void
    {
        $order = MixedOrderFixture::create('mock_gateway', 'paid');
        $parcel = $order->subOrders->first();
        $refund = Refund::create([
            'order_id' => $order->id,
            'sub_order_id' => $parcel->id,
            'amount' => 500.00,
            'reason' => 'Parcel cancelled',
            'status' => Refund::STATUS_PENDING,
        ]);

        Carbon::setTestNow($this->start->copy()->addDays(NeedsAttentionService::STALE_DAYS));
        $item = $this->onlyItem('open_refunds', 'Refund owed for 5 days, not paid');
        $this->assertSame("refund:{$refund->id}", $item['key']);
        $this->assertSame("{$order->order_number} #{$parcel->sub_order_number}", $item['reference']);

        Carbon::setTestNow($this->start->copy()->addDays(NeedsAttentionService::STALE_DAYS - 1));
        $this->assertNothingStuck();
    }

    public function test_lists_overdue_payment_verification(): void
    {
        $order = MixedOrderFixture::create('bkash', 'awaiting_verification');

        // Default timeout is 72 h
        Carbon::setTestNow($this->start->copy()->addHours(72));
        $item = $this->onlyItem('open_order', 'Payment waiting for verification for 3 days');
        $this->assertSame("payment:{$order->id}", $item['key']);
        $this->assertSame($order->order_number, $item['reference']);

        Carbon::setTestNow($this->start->copy()->addHours(71));
        $this->assertNothingStuck();
    }

    public function test_lists_unshipped_parcel_even_after_alert_sent(): void
    {
        $order = MixedOrderFixture::create('cod', 'unpaid');
        $parcel = $order->subOrders->firstWhere('is_self_delivered', false);
        $this->setParcelStatus($parcel, 'unfulfilled');
        $parcel->forceFill(['unshipped_alerted_at' => $this->start])->save();

        // Default alert threshold is 3 days
        Carbon::setTestNow($this->start->copy()->addDays(3));
        $item = $this->onlyItem('open_order', 'Not shipped 3 days after the order');
        $this->assertSame("unshipped:{$parcel->id}", $item['key']);
        $this->assertSame("{$order->order_number} #{$parcel->sub_order_number}", $item['reference']);

        Carbon::setTestNow($this->start->copy()->addDays(2));
        $this->assertNothingStuck();
    }
}
