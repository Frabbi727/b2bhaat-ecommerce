<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Admin\Resources\Orders\Pages\ViewOrder;
use App\Filament\Admin\Resources\SelfDeliveries\Pages\ListSelfDeliveries;
use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use App\Models\ProductVariation;
use App\Models\ReturnRequest;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SubOrder;
use App\Models\User;
use App\Services\Logistics\SelfDeliveryResolutionService;
use App\Services\Logistics\SelfDeliveryService;
use App\Services\Orders\ParcelCancellationService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Support\MixedOrderFixture;
use Tests\TestCase;

/**
 * The admin buttons that take back a self-delivery status mistake or a parcel cancelled by mistake.
 */
class SelfDeliveryMistakeUndoAdminUiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);
        Queue::fake();

        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id, 'is_active' => true]);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function selfDeliveredParcel(): SubOrder
    {
        $seller = User::where('email', 'seller@nailsfactory.com')->firstOrFail();
        $parcel = SubOrder::where('seller_id', $seller->id)->firstOrFail();
        $parcel->order->update(['payment_method_id' => PaymentMethod::where('slug', 'cod')->value('id')]);
        $parcel->update(['commission_amount' => 50]);

        return $parcel->fresh();
    }

    private function deliveredParcel(): SubOrder
    {
        $parcel = $this->selfDeliveredParcel();
        app(SelfDeliveryService::class)->dispatchSelfDelivery($parcel->fresh());
        app(SelfDeliveryResolutionService::class)->markDeliveredByAdmin($parcel->fresh(), $this->admin, 'Buyer got it');

        return $parcel->fresh();
    }

    private function returnedParcel(): SubOrder
    {
        $parcel = $this->selfDeliveredParcel();
        app(SelfDeliveryService::class)->dispatchSelfDelivery($parcel->fresh());
        app(SelfDeliveryResolutionService::class)->markReturnedByAdmin($parcel->fresh(), $this->admin, 'Came back');

        return $parcel->fresh();
    }

    private function statusOf(SubOrder $parcel): string
    {
        return $parcel->fresh()->fulfillmentStatus->slug;
    }

    public function test_not_delivered_yet_reopens_a_delivered_parcel(): void
    {
        $parcel = $this->deliveredParcel();

        Livewire::test(ListSelfDeliveries::class)->set('activeTab', 'all')
            ->assertActionVisible(TestAction::make('reopenDelivered')->table($parcel))
            ->assertActionHidden(TestAction::make('reopenReturned')->table($parcel))
            ->callAction(TestAction::make('reopenDelivered')->table($parcel), ['note' => 'Seller tapped delivered by mistake'])
            ->assertHasNoActionErrors()
            ->assertNotified('Parcel reopened');

        $this->assertSame('out_for_delivery', $this->statusOf($parcel));
    }

    public function test_not_delivered_yet_needs_a_reason(): void
    {
        $parcel = $this->deliveredParcel();

        Livewire::test(ListSelfDeliveries::class)->set('activeTab', 'all')
            ->callAction(TestAction::make('reopenDelivered')->table($parcel), ['note' => ''])
            ->assertHasActionErrors(['note' => 'required']);

        $this->assertSame('delivered', $this->statusOf($parcel));
    }

    public function test_not_delivered_yet_hidden_on_a_parcel_that_is_not_delivered(): void
    {
        $parcel = $this->selfDeliveredParcel();
        app(SelfDeliveryService::class)->dispatchSelfDelivery($parcel->fresh());

        Livewire::test(ListSelfDeliveries::class)->set('activeTab', 'all')
            ->assertActionHidden(TestAction::make('reopenDelivered')->table($parcel->fresh()))
            ->assertActionHidden(TestAction::make('reopenReturned')->table($parcel->fresh()));
    }

    public function test_never_came_back_reopens_a_returned_parcel(): void
    {
        $parcel = $this->returnedParcel();

        Livewire::test(ListSelfDeliveries::class)->set('activeTab', 'all')
            ->assertActionVisible(TestAction::make('reopenReturned')->table($parcel))
            ->assertActionHidden(TestAction::make('reopenDelivered')->table($parcel))
            ->callAction(TestAction::make('reopenReturned')->table($parcel), ['note' => 'The parcel never came back'])
            ->assertHasNoActionErrors()
            ->assertNotified('Parcel reopened');

        $this->assertSame('out_for_delivery', $this->statusOf($parcel));
    }

    public function test_never_came_back_refused_when_stock_was_sold_meanwhile(): void
    {
        $parcel = $this->returnedParcel();
        ProductVariation::whereIn('id', $parcel->items()->whereNotNull('variation_id')->pluck('variation_id'))->update(['stock_quantity' => 0]);

        Livewire::test(ListSelfDeliveries::class)->set('activeTab', 'all')
            ->callAction(TestAction::make('reopenReturned')->table($parcel), ['note' => 'The parcel never came back'])
            ->assertNotified('Not possible');

        $this->assertSame('returned', $this->statusOf($parcel));
    }

    /**
     * @return array{0: Order, 1: SubOrder, 2: ProductVariation}
     */
    private function cancelledParcelOrder(): array
    {
        $order = MixedOrderFixture::create('cod', 'unpaid');
        $parcel = $order->subOrders->firstWhere('subtotal', 500);
        $other = $order->subOrders->firstWhere('subtotal', 1000);
        $parcel->update(['fulfillment_status_id' => FulfillmentStatus::where('slug', 'processing')->value('id'), 'tracking_number' => null]);
        $other->update(['fulfillment_status_id' => FulfillmentStatus::where('slug', 'unfulfilled')->value('id')]);

        $variation = ProductVariation::query()->orderBy('id')->firstOrFail();
        $variation->update(['stock_quantity' => 8]);
        OrderItem::create([
            'sub_order_id' => $parcel->id,
            'product_id' => $variation->product_id,
            'variation_id' => $variation->id,
            'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->value('id'),
            'unit_price' => 250.00,
            'quantity' => 2,
            'total_price' => 500.00,
            'commission_rate' => 10,
        ]);

        app(ParcelCancellationService::class)->cancelByAdmin($parcel, $this->admin, 'Cancelled by mistake');

        return [$order, $parcel->fresh(), $variation];
    }

    public function test_undo_cancellation_puts_the_parcel_back_to_processing(): void
    {
        [$order, $parcel] = $this->cancelledParcelOrder();

        $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('undoCancelParcel')
            ->mountAction('undoCancelParcel');

        $this->assertSame(
            'Puts the parcel back to processing and reserves its stock again. The coupon is not re-applied; the order keeps its discount.',
            (string) $page->instance()->getMountedAction()->getModalDescription(),
        );

        $page->unmountAction()
            ->callAction('undoCancelParcel', ['sub_order_id' => $parcel->id, 'reason' => 'Cancelled the wrong parcel'])
            ->assertHasNoActionErrors();

        $this->assertSame('processing', $this->statusOf($parcel));
    }

    public function test_undo_cancellation_hidden_without_a_cancelled_parcel(): void
    {
        $order = MixedOrderFixture::create('cod', 'unpaid');

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('undoCancelParcel');
    }

    public function test_undo_cancellation_refused_when_stock_was_sold_meanwhile(): void
    {
        [$order, $parcel, $variation] = $this->cancelledParcelOrder();
        $variation->update(['stock_quantity' => 1]);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('undoCancelParcel', ['sub_order_id' => $parcel->id, 'reason' => 'Cancelled the wrong parcel'])
            ->assertNotified('Cancellation not undone');

        $this->assertSame('cancelled', $this->statusOf($parcel));
    }

    public function test_not_delivered_yet_is_visible_but_disabled_with_a_reason_when_blocked(): void
    {
        $parcel = $this->deliveredParcel();
        $parcel->update(['delivery_confirmed_by' => SubOrder::CONFIRMED_BY_BUYER]);

        Livewire::test(ListSelfDeliveries::class)->set('activeTab', 'all')
            ->assertActionVisible(TestAction::make('reopenDelivered')->table($parcel))
            ->assertActionDisabled(TestAction::make('reopenDelivered')->table($parcel))
            ->assertActionExists(TestAction::make('reopenDelivered')->table($parcel), fn (Action $action): bool => $action->getTooltip() === 'The buyer confirmed receipt, so this delivery stands.');
    }

    public function test_never_came_back_is_visible_but_disabled_with_a_reason_when_blocked(): void
    {
        $parcel = $this->returnedParcel();
        ReturnRequest::create([
            'sub_order_id' => $parcel->id, 'customer_id' => $this->admin->id, 'reason' => 'damaged',
            'requested_action' => 'refund', 'description' => 'test', 'status' => ReturnRequest::STATUS_PENDING,
        ]);

        Livewire::test(ListSelfDeliveries::class)->set('activeTab', 'all')
            ->assertActionVisible(TestAction::make('reopenReturned')->table($parcel))
            ->assertActionDisabled(TestAction::make('reopenReturned')->table($parcel))
            ->assertActionExists(TestAction::make('reopenReturned')->table($parcel), fn (Action $action): bool => $action->getTooltip() === 'This parcel has a return request.');
    }

    public function test_undo_cancellation_is_visible_but_disabled_with_a_reason_when_blocked(): void
    {
        [$order, $parcel] = $this->cancelledParcelOrder();
        $parcel->update(['cancelled_by' => ParcelCancellationService::BY_BUYER]);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('undoCancelParcel')
            ->assertActionDisabled('undoCancelParcel')
            ->assertActionExists('undoCancelParcel', fn (Action $action): bool => $action->getTooltip() === 'Only cancellations by an admin or the seller can be undone.');
    }

    public function test_note_for_the_new_actions_stops_at_255_characters(): void
    {
        $parcel = $this->deliveredParcel();

        Livewire::test(ListSelfDeliveries::class)->set('activeTab', 'all')
            ->callAction(TestAction::make('reopenDelivered')->table($parcel), ['note' => str_repeat('a', 256)])
            ->assertHasActionErrors(['note' => 'max']);
    }
}
