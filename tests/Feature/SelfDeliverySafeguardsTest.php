<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\MoneyOverviewPage;
use App\Filament\Admin\Resources\SelfDeliveries\Pages\ListSelfDeliveries;
use App\Filament\Admin\Resources\SellerProfiles\Pages\ViewSellerProfile;
use App\Jobs\SendSmsJob;
use App\Livewire\Storefront\OrderTracking;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Models\SellerInvoice;
use App\Models\SellerWallet;
use App\Models\SubOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Logistics\SelfDeliveryResolutionService;
use App\Services\Logistics\SelfDeliveryService;
use App\Services\Settings\StoreConfigurationService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Self-delivered parcels always get closed, the seller can't run up debt, and admin has the last call.
 */
class SelfDeliverySafeguardsTest extends TestCase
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

        // A cash-on-delivery order with a commission, so self-collection charges the seller
        $this->subOrder->order->update(['payment_method_id' => PaymentMethod::where('slug', 'cod')->value('id')]);
        $this->subOrder->update(['commission_amount' => 50]);
        $this->subOrder->order->update(['tracking_token' => 'tok-'.str_repeat('c', 30)]);
    }

    private function dispatchAndAge(int $days): SubOrder
    {
        $this->travel(-$days)->days();
        app(SelfDeliveryService::class)->dispatchSelfDelivery($this->subOrder->fresh());
        $this->travelBack();

        return $this->subOrder->fresh();
    }

    private function selfCollectedCharge(): ?WalletTransaction
    {
        return WalletTransaction::where('sub_order_id', $this->subOrder->id)->where('transaction_type', WalletTransaction::TYPE_COD_SELF_COLLECTED)->first();
    }

    public function test_silent_parcel_gets_a_reminder_then_counts_as_delivered_and_charges_commission(): void
    {
        $this->dispatchAndAge(3);
        $resolution = app(SelfDeliveryResolutionService::class);

        $this->assertSame(['reminded' => 1, 'closed' => 0, 'failed' => 0], $resolution->run());
        Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job): bool => $job->purpose === 'self_delivery_arrival_check');
        $this->assertNull($this->selfCollectedCharge());

        // Reminded but not yet past the deadline: still open
        $this->assertSame(0, $resolution->run()['closed']);

        $this->travel(5)->days();
        $this->assertSame(1, $resolution->run()['closed']);

        $parcel = $this->subOrder->fresh();
        $this->assertSame('delivered', $parcel->fulfillmentStatus->slug);
        $this->assertSame(SubOrder::CONFIRMED_BY_AUTO, $parcel->delivery_confirmed_by);
        $this->assertNotNull($this->selfCollectedCharge(), 'The seller is charged the commission');

        // Running again changes nothing
        $this->assertSame(['reminded' => 0, 'closed' => 0, 'failed' => 0], $resolution->run());
        $this->assertSame(1, WalletTransaction::where('sub_order_id', $this->subOrder->id)->where('transaction_type', WalletTransaction::TYPE_COD_SELF_COLLECTED)->count());
    }

    public function test_parcel_stuck_before_launch_gets_the_full_wait_after_its_reminder(): void
    {
        $this->dispatchAndAge(30);
        $resolution = app(SelfDeliveryResolutionService::class);

        $this->assertSame(['reminded' => 1, 'closed' => 0, 'failed' => 0], $resolution->run());
        $this->assertSame('in_transit', $this->subOrder->fresh()->fulfillmentStatus->slug, 'Not closed the same night it was reminded');
    }

    public function test_buyer_confirms_on_the_tracking_link_but_not_after_a_phone_lookup(): void
    {
        $parcel = $this->dispatchAndAge(1);
        $order = $parcel->order;

        Livewire::test(OrderTracking::class)
            ->set('orderNumber', $order->order_number)
            ->set('phone', $order->shipping_address['recipient_phone'])
            ->call('searchOrder')
            ->assertDontSee('I received it')
            ->call('confirmSelfDeliveryReceived', $parcel->id);
        $this->assertSame('in_transit', $parcel->fresh()->fulfillmentStatus->slug, 'The seller knows the phone; a lookup must not close it');

        Livewire::test(OrderTracking::class, ['token' => $order->tracking_token])
            ->assertSee('I received it')
            ->call('confirmSelfDeliveryReceived', $parcel->id)
            ->assertSet('actionError', '');

        $this->assertSame('delivered', $parcel->fresh()->fulfillmentStatus->slug);
        $this->assertSame(SubOrder::CONFIRMED_BY_BUYER, $parcel->fresh()->delivery_confirmed_by);
        $this->assertNotNull($this->selfCollectedCharge());
    }

    public function test_buyer_report_pauses_auto_close_until_admin_rejects_it(): void
    {
        $parcel = $this->dispatchAndAge(1);
        Livewire::test(OrderTracking::class, ['token' => $parcel->order->tracking_token])
            ->call('reportSelfDeliveryNotReceived', $parcel->id);
        $this->assertTrue($parcel->fresh()->hasWaitingDeliveryRequest());

        $this->travel(30)->days();
        $this->assertSame(['reminded' => 0, 'closed' => 0, 'failed' => 0], app(SelfDeliveryResolutionService::class)->run());

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListSelfDeliveries::class)
            ->assertCanSeeTableRecords([$parcel])
            ->callTableAction('rejectRequest', $parcel, ['note' => 'Called the buyer, they have it'])
            ->assertHasNoTableActionErrors();

        $parcel = $parcel->fresh();
        $this->assertSame('delivered', $parcel->fulfillmentStatus->slug);
        $this->assertSame(SubOrder::DECISION_REJECTED, $parcel->delivery_request_decision);
        $this->assertSame($this->admin->id, $parcel->delivery_request_decided_by);
        $this->assertNotNull($this->selfCollectedCharge());
        Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job): bool => $job->purpose === 'self_delivery_decision_seller');
    }

    public function test_approved_refusal_returns_the_parcel_without_charging_or_refunding_anyone(): void
    {
        $parcel = $this->dispatchAndAge(1);
        app(SelfDeliveryResolutionService::class)->reportRefusedBySeller($parcel, 'Refused at the door');
        Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job): bool => $job->purpose === 'self_delivery_refusal_reported');

        app(SelfDeliveryResolutionService::class)->approveRequest($parcel->fresh(), $this->admin, 'Buyer confirmed by phone');

        $parcel = $parcel->fresh();
        $this->assertSame('returned', $parcel->fulfillmentStatus->slug);
        $this->assertNull($this->selfCollectedCharge());
        $this->assertSame(0, Refund::where('sub_order_id', $parcel->id)->count(), 'The buyer paid nothing, so nothing is refunded');
        $this->assertNotSame('paid', $parcel->order->fresh()->paymentStatus->slug);
    }

    public function test_undo_after_an_automatic_close_reverses_the_charge_without_refunding_the_buyer(): void
    {
        $parcel = $this->dispatchAndAge(1);
        app(SelfDeliveryResolutionService::class)->markDeliveredByAdmin($parcel, $this->admin, 'Seller showed a photo');
        $this->assertSame('paid', $parcel->order->fresh()->paymentStatus->slug);
        $balanceAfterCharge = (float) SellerWallet::where('seller_id', $this->seller->id)->value('available_balance');

        app(SelfDeliveryResolutionService::class)->undoDelivered($parcel->fresh(), $this->admin, 'Buyer never got it');

        $parcel = $parcel->fresh();
        $this->assertSame('returned', $parcel->fulfillmentStatus->slug);
        $this->assertSame(0, Refund::where('sub_order_id', $parcel->id)->count());
        $this->assertSame(0, WalletTransaction::where('sub_order_id', $parcel->id)->where('transaction_type', WalletTransaction::TYPE_COD_RETURN_REFUND)->count());
        $this->assertSame('unpaid', $parcel->order->fresh()->paymentStatus->slug);
        $this->assertGreaterThan($balanceAfterCharge, (float) SellerWallet::where('seller_id', $this->seller->id)->value('available_balance'), 'The commission charge is given back');

        // Undo is final: the database allows one commission charge and one reversal per parcel
        $this->assertFalse(SelfDeliveryResolutionService::canReverseToDelivered($parcel));
        $this->artisan('accounting:reconcile')->assertSuccessful();
    }

    public function test_admin_can_reverse_a_refusal_that_turned_out_false(): void
    {
        $parcel = $this->dispatchAndAge(1);
        app(SelfDeliveryResolutionService::class)->markReturnedByAdmin($parcel, $this->admin, 'Seller says refused');
        $this->assertNull($this->selfCollectedCharge());

        app(SelfDeliveryResolutionService::class)->reverseToDelivered($parcel->fresh(), $this->admin, 'Buyer has it');

        $parcel = $parcel->fresh();
        $this->assertSame('delivered', $parcel->fulfillmentStatus->slug);
        $this->assertNotNull($this->selfCollectedCharge(), 'Charged once, now');
        $this->assertSame('paid', $parcel->order->fresh()->paymentStatus->slug);
        $this->artisan('accounting:reconcile')->assertSuccessful();
    }

    public function test_undo_is_not_offered_for_a_parcel_the_buyer_confirmed_with_the_code(): void
    {
        $code = app(SelfDeliveryService::class)->dispatchSelfDelivery($this->subOrder);
        app(SelfDeliveryService::class)->verifyAndConfirmHandover($this->subOrder->fresh(), $code);

        $this->expectException(DomainException::class);
        app(SelfDeliveryResolutionService::class)->undoDelivered($this->subOrder->fresh(), $this->admin, 'Try');
    }

    public function test_handover_code_does_not_work_on_a_returned_parcel(): void
    {
        $code = app(SelfDeliveryService::class)->dispatchSelfDelivery($this->subOrder);
        app(SelfDeliveryResolutionService::class)->markReturnedByAdmin($this->subOrder->fresh(), $this->admin, 'Came back');

        $this->expectExceptionMessage('no longer waiting for delivery');
        app(SelfDeliveryService::class)->verifyAndConfirmHandover($this->subOrder->fresh(), $code);
    }

    public function test_seller_owing_more_than_the_limit_or_with_an_unpaid_bill_cannot_self_deliver_cash_orders(): void
    {
        $service = app(SelfDeliveryService::class);
        app(StoreConfigurationService::class)->set('self_delivery_max_owed', 1000, 'logistics', 'float');

        $wallet = SellerWallet::firstOrCreate(['seller_id' => $this->seller->id]);
        $wallet->update(['available_balance' => -1500]);
        $this->assertStringContainsString('more than the BDT 1,000.00 limit', (string) $service->cashSelfDeliveryBlockReason($this->seller->id));

        $wallet->update(['available_balance' => -200]);
        $this->assertNull($service->cashSelfDeliveryBlockReason($this->seller->id));

        SellerInvoice::create([
            'seller_id' => $this->seller->id,
            'invoice_number' => 'INV-TEST-1',
            'invoice_type' => SellerInvoice::TYPE_COD_COMMISSION_DEFICIT,
            'subtotal' => 200,
            'total_amount' => 200,
            'status' => SellerInvoice::STATUS_UNPAID,
            'due_date' => now()->addDays(7),
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('unpaid commission bill');
        $service->dispatchSelfDelivery($this->subOrder);
    }

    public function test_admin_sees_the_sellers_self_delivery_record_and_waiting_requests(): void
    {
        $parcel = $this->dispatchAndAge(1);
        app(SelfDeliveryResolutionService::class)->reportRefusedBySeller($parcel, 'Refused at the door');

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ViewSellerProfile::class, ['record' => $this->seller->sellerProfile->getRouteKey()])
            ->assertSee('Delivers themselves')
            ->assertSee('Waiting for your decision');

        Livewire::test(MoneyOverviewPage::class)
            ->assertSee('1 self-delivered parcel waiting for your decision');
    }
}
