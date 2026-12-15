<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Admin\Resources\CourierParcels\Pages\ListCourierParcels;
use App\Filament\Admin\Resources\Orders\Pages\ViewOrder;
use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\Role;
use App\Models\SubOrder;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Support\MixedOrderFixture;
use Tests\TestCase;

/**
 * The admin buttons, badge and filter for parcel recalls.
 */
class ParcelRecallAdminUiTest extends TestCase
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
        $this->parcel = $this->order->subOrders->firstWhere('subtotal', 500);
        $this->parcel->update(['is_self_delivered' => false, 'courier_name' => 'Steadfast']);
        $this->setStatus('in_transit');

        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id, 'is_active' => true]);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function setStatus(string $slug): void
    {
        $this->parcel->update(['fulfillment_status_id' => FulfillmentStatus::where('slug', $slug)->value('id')]);
    }

    private function openRecall(): void
    {
        $this->parcel->update([
            'recall_requested_at' => now(),
            'recall_requested_by_user_id' => $this->admin->id,
            'recall_reason' => 'Buyer unreachable',
        ]);
    }

    private function viewOrder(): Testable
    {
        return Livewire::test(ViewOrder::class, ['record' => $this->order->getRouteKey()]);
    }

    public function test_recall_action_visible_only_for_dispatched_parcels(): void
    {
        $this->viewOrder()->assertActionVisible('recallParcel');

        $this->setStatus('unfulfilled');
        $this->order->subOrders->firstWhere('subtotal', 1000)?->update(['fulfillment_status_id' => FulfillmentStatus::where('slug', 'unfulfilled')->value('id')]);
        $this->viewOrder()->assertActionHidden('recallParcel');

        $this->setStatus('in_transit');
        $this->openRecall();
        $this->viewOrder()->assertActionHidden('recallParcel');
    }

    public function test_recall_action_records_recall(): void
    {
        $this->viewOrder()
            ->callAction('recallParcel', ['sub_order_id' => $this->parcel->id, 'reason' => 'Buyer unreachable'])
            ->assertHasNoActionErrors();

        $parcel = $this->parcel->fresh();
        $this->assertTrue($parcel->hasOpenRecall());
        $this->assertSame('Buyer unreachable', $parcel->recall_reason);
        $this->assertSame($this->admin->id, $parcel->recall_requested_by_user_id);
    }

    public function test_order_page_explains_why_a_dispatched_parcel_is_recalled_not_cancelled(): void
    {
        $this->viewOrder()->assertSee("#{$this->parcel->sub_order_number} is with Steadfast: it can't be cancelled, recall it instead.");

        $this->openRecall();
        $this->viewOrder()->assertDontSee("#{$this->parcel->sub_order_number} is with");
    }

    public function test_courier_updates_filter_shows_recalled_parcels(): void
    {
        $other = $this->order->subOrders->firstWhere('subtotal', 1000);
        $other->update(['is_self_delivered' => false, 'fulfillment_status_id' => FulfillmentStatus::where('slug', 'in_transit')->value('id')]);
        $this->openRecall();

        Livewire::test(ListCourierParcels::class)
            ->assertCanSeeTableRecords([$this->parcel, $other])
            ->filterTable('recall_requested')
            ->assertCanSeeTableRecords([$this->parcel])
            ->assertCanNotSeeTableRecords([$other])
            ->assertSee('Recall requested');
    }

    public function test_withdraw_action_closes_recall(): void
    {
        $this->openRecall();

        Livewire::test(ListCourierParcels::class)
            ->callAction(TestAction::make('withdrawRecall')->table($this->parcel), ['reason' => 'Courier will deliver after all'])
            ->assertHasNoActionErrors();

        $parcel = $this->parcel->fresh();
        $this->assertFalse($parcel->hasOpenRecall());
        $this->assertSame(SubOrder::RECALL_WITHDRAWN, $parcel->recall_outcome);
    }

    public function test_withdraw_action_hidden_without_an_open_recall(): void
    {
        Livewire::test(ListCourierParcels::class)
            ->assertActionHidden(TestAction::make('withdrawRecall')->table($this->parcel));
    }
}
