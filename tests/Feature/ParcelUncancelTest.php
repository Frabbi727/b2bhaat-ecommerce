<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\FlashSaleUnavailableException;
use App\Exceptions\InsufficientStockException;
use App\Jobs\SendSmsJob;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\FlashSale;
use App\Models\FlashSaleProduct;
use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderTrackingLog;
use App\Models\ProductVariation;
use App\Models\Refund;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SellerWallet;
use App\Models\SubOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Orders\ParcelCancellationService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Support\MixedOrderFixture;
use Tests\TestCase;

/**
 * An admin can take back a cancellation made by mistake. The undo puts the parcel back to processing and reserves the
 * stock again, and never moves money.
 */
class ParcelUncancelTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    private SubOrder $parcel;

    private SubOrder $otherParcel;

    private User $admin;

    private ProductVariation $variation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);
        Queue::fake();

        $this->order = MixedOrderFixture::create('cod', 'unpaid');
        $this->parcel = $this->order->subOrders->firstWhere('subtotal', 500);
        $this->otherParcel = $this->order->subOrders->firstWhere('subtotal', 1000);
        $processingId = FulfillmentStatus::where('slug', 'processing')->value('id');
        $this->parcel->update(['fulfillment_status_id' => $processingId, 'tracking_number' => null]);
        $this->otherParcel->update(['fulfillment_status_id' => FulfillmentStatus::where('slug', 'unfulfilled')->value('id')]);

        $this->variation = ProductVariation::query()->orderBy('id')->firstOrFail();
        $this->variation->update(['stock_quantity' => 8]);
        OrderItem::create([
            'sub_order_id' => $this->parcel->id,
            'product_id' => $this->variation->product_id,
            'variation_id' => $this->variation->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->value('id'),
            'unit_price' => 250.00,
            'quantity' => 2,
            'total_price' => 500.00,
            'commission_rate' => 10,
        ]);

        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id, 'is_active' => true]);
    }

    private function service(): ParcelCancellationService
    {
        return app(ParcelCancellationService::class);
    }

    private function cancelParcel(): SubOrder
    {
        $this->service()->cancelByAdmin($this->parcel, $this->admin, 'Cancelled by mistake');
        Queue::fake();

        return $this->parcel->fresh();
    }

    private function stock(): int
    {
        return (int) $this->variation->fresh()->stock_quantity;
    }

    public function test_undo_cancel_restores_parcel_and_stock(): void
    {
        $stockBefore = $this->stock();
        $this->service()->cancelByAdmin($this->parcel, $this->admin, 'Cancelled by mistake');
        $this->service()->cancelByAdmin($this->otherParcel, $this->admin, 'Cancelled too');
        $this->assertSame('cancelled', $this->order->fresh()->orderStatus?->slug);
        Queue::fake();

        $walletCount = WalletTransaction::count();
        $refundCount = Refund::count();
        $parcel = $this->parcel->fresh();
        $this->assertTrue(ParcelCancellationService::canUndoCancel($parcel));

        $this->service()->undoCancelByAdmin($parcel, $this->admin, 'Seller can still fill it');

        $parcel = $this->parcel->fresh();
        $this->assertSame('processing', $parcel->fulfillmentStatus->slug);
        $this->assertNull($parcel->cancelled_at);
        $this->assertNull($parcel->cancel_reason);
        $this->assertNull($parcel->cancelled_by);
        $this->assertNull($parcel->cancelled_by_user_id);
        $this->assertSame($stockBefore, $this->stock());
        $this->assertNotSame('cancelled', $this->order->fresh()->orderStatus?->slug);
        $this->assertSame($walletCount, WalletTransaction::count());
        $this->assertSame($refundCount, Refund::count());

        $log = OrderTrackingLog::where('sub_order_id', $parcel->id)->where('title', 'Corrected by admin: cancellation undone')->first();
        $this->assertNotNull($log);
        $this->assertSame('Seller can still fill it', $log->description);
        $this->assertSame('Admin review', $log->hub_location);
        Queue::assertNotPushed(SendSmsJob::class);
    }

    public function test_undo_cancel_needs_a_reason_of_at_most_255_characters(): void
    {
        $parcel = $this->cancelParcel();

        foreach (['   ', str_repeat('x', 256)] as $reason) {
            try {
                $this->service()->undoCancelByAdmin($parcel, $this->admin, $reason);
                $this->fail('Expected DomainException');
            } catch (DomainException) {
                $this->assertSame('cancelled', $this->parcel->fresh()->fulfillmentStatus->slug);
            }
        }
    }

    public function test_undo_cancel_refused_when_money_recorded(): void
    {
        $parcel = $this->cancelParcel();
        $wallet = SellerWallet::firstOrCreate(['seller_id' => $parcel->seller_id], ['available_balance' => 0, 'escrow_held_balance' => 0]);
        WalletTransaction::create([
            'seller_wallet_id' => $wallet->id,
            'sub_order_id' => $parcel->id,
            'transaction_type' => WalletTransaction::TYPE_ESCROW_HOLD,
            'status' => WalletTransaction::STATUS_DISBURSED,
            'amount' => 500.00,
            'running_balance' => 500.00,
        ]);
        $this->assertFalse(ParcelCancellationService::canUndoCancel($parcel));
        $stock = $this->stock();

        try {
            $this->service()->undoCancelByAdmin($parcel, $this->admin, 'Try');
            $this->fail('Expected DomainException');
        } catch (DomainException) {
            $this->assertSame('cancelled', $this->parcel->fresh()->fulfillmentStatus->slug);
            $this->assertSame($stock, $this->stock());
        }
    }

    public function test_undo_cancel_refused_when_stock_gone(): void
    {
        $parcel = $this->cancelParcel();
        $this->variation->update(['stock_quantity' => 1]);

        try {
            $this->service()->undoCancelByAdmin($parcel, $this->admin, 'Try');
            $this->fail('Expected InsufficientStockException');
        } catch (InsufficientStockException) {
            $parcel = $this->parcel->fresh();
            $this->assertSame('cancelled', $parcel->fulfillmentStatus->slug);
            $this->assertNotNull($parcel->cancelled_at);
            $this->assertSame(1, $this->stock());
            $this->assertFalse(OrderTrackingLog::where('sub_order_id', $parcel->id)->where('title', 'Corrected by admin: cancellation undone')->exists());
        }
    }

    public function test_undo_cancel_refused_when_flash_sale_sold_out(): void
    {
        $item = $this->parcel->items()->whereNotNull('variation_id')->firstOrFail();
        $offer = FlashSaleProduct::factory()->for(FlashSale::factory()->live()->create())->create([
            'product_id' => $item->product_id, 'stock_limit' => 10, 'units_sold' => 2,
        ]);
        $item->update(['flash_sale_product_id' => $offer->id]);
        $parcel = $this->cancelParcel();
        $this->service()->cancelByAdmin($this->otherParcel, $this->admin, 'Cancelled too');
        $this->assertSame(0, (int) $offer->fresh()->units_sold);

        // Other buyers took every unit while the parcel was cancelled
        $offer->update(['units_sold' => 10]);
        $stock = $this->stock();

        try {
            $this->service()->undoCancelByAdmin($parcel, $this->admin, 'Try');
            $this->fail('Expected FlashSaleUnavailableException');
        } catch (FlashSaleUnavailableException) {
            $this->assertSame('cancelled', $this->parcel->fresh()->fulfillmentStatus->slug);
            $this->assertSame($stock, $this->stock());
            $this->assertSame(10, (int) $offer->fresh()->units_sold);
            $this->assertSame('cancelled', $this->order->fresh()->orderStatus?->slug);
            $this->assertFalse(OrderTrackingLog::where('sub_order_id', $this->parcel->id)->where('title', 'Corrected by admin: cancellation undone')->exists());
        }
    }

    public function test_undo_cancel_rolls_back_flash_units_when_stock_runs_short(): void
    {
        $item = $this->parcel->items()->whereNotNull('variation_id')->firstOrFail();
        $offer = FlashSaleProduct::factory()->for(FlashSale::factory()->live()->create())->create([
            'product_id' => $item->product_id, 'stock_limit' => 10, 'units_sold' => 2,
        ]);
        $item->update(['flash_sale_product_id' => $offer->id]);
        $this->service()->cancelByAdmin($this->parcel, $this->admin, 'Cancelled by mistake');
        $this->service()->cancelByAdmin($this->otherParcel, $this->admin, 'Cancelled too');
        $parcel = $this->parcel->fresh();
        $this->variation->update(['stock_quantity' => 1]);
        $unitsSold = (int) $offer->fresh()->units_sold;

        try {
            $this->service()->undoCancelByAdmin($parcel, $this->admin, 'Try');
            $this->fail('Expected InsufficientStockException');
        } catch (InsufficientStockException) {
            $this->assertSame($unitsSold, (int) $offer->fresh()->units_sold, 'the reclaimed flash units are rolled back');
            $this->assertSame('cancelled', $this->parcel->fresh()->fulfillmentStatus->slug);
            $this->assertSame('cancelled', $this->order->fresh()->orderStatus?->slug);
            $this->assertFalse(OrderTrackingLog::where('sub_order_id', $this->parcel->id)->where('title', 'Corrected by admin: cancellation undone')->exists());
        }
    }

    public function test_undo_cancel_refused_for_buyer_and_system_cancellations(): void
    {
        foreach ([ParcelCancellationService::BY_BUYER, ParcelCancellationService::BY_SYSTEM] as $by) {
            $this->parcel->update(['fulfillment_status_id' => FulfillmentStatus::where('slug', 'processing')->value('id'), 'cancelled_by' => null]);
            $this->service()->cancel($this->parcel, $by, 'Not an admin cancellation');
            $parcel = $this->parcel->fresh();
            $stock = $this->stock();

            $this->assertFalse(ParcelCancellationService::canUndoCancel($parcel), $by);
            try {
                $this->service()->undoCancelByAdmin($parcel, $this->admin, 'Try');
                $this->fail('Expected DomainException for '.$by);
            } catch (DomainException) {
                $this->assertSame('cancelled', $this->parcel->fresh()->fulfillmentStatus->slug);
                $this->assertSame($stock, $this->stock());
            }
        }
    }

    public function test_undo_cancel_refused_when_a_refund_exists(): void
    {
        $parcel = $this->cancelParcel();
        Refund::create(['order_id' => $this->order->id, 'sub_order_id' => $parcel->id, 'amount' => 500, 'reason' => 'Cancelled', 'status' => Refund::STATUS_PENDING]);

        $this->assertFalse(ParcelCancellationService::canUndoCancel($parcel));
        $this->expectException(DomainException::class);
        $this->service()->undoCancelByAdmin($parcel, $this->admin, 'Try');
    }

    public function test_undo_cancel_takes_flash_sale_units_back(): void
    {
        $item = $this->parcel->items()->whereNotNull('variation_id')->firstOrFail();
        $offer = FlashSaleProduct::factory()->for(FlashSale::factory()->live()->create())->create([
            'product_id' => $item->product_id, 'stock_limit' => 10, 'units_sold' => 2,
        ]);
        $item->update(['flash_sale_product_id' => $offer->id]);
        $parcel = $this->cancelParcel();

        $this->service()->undoCancelByAdmin($parcel, $this->admin, 'Seller can still fill it');

        $this->assertSame(2, (int) $offer->fresh()->units_sold);
    }

    public function test_undo_cancel_does_not_reapply_coupon(): void
    {
        $coupon = Coupon::create(['code' => 'UNDO50', 'name' => 'Undo', 'discount_type' => Coupon::TYPE_FIXED, 'discount_value' => 50, 'min_order_amount' => 0, 'is_active' => true, 'used_count' => 1]);
        CouponUsage::create(['coupon_id' => $coupon->id, 'user_id' => $this->order->customer_id, 'order_id' => $this->order->id, 'discount_amount' => 50]);

        $this->service()->cancelByAdmin($this->parcel, $this->admin, 'Cancelled by mistake');
        $this->service()->cancelByAdmin($this->otherParcel, $this->admin, 'Cancelled too');
        $this->assertSame(0, (int) $coupon->fresh()->used_count, 'a fully cancelled order gives the coupon back');
        $parcel = $this->parcel->fresh();

        $this->service()->undoCancelByAdmin($parcel, $this->admin, 'Seller can still fill it');

        $this->assertSame(0, (int) $coupon->fresh()->used_count);
        $this->assertNotNull(CouponUsage::where('order_id', $this->order->id)->value('reversed_at'));
    }
}
