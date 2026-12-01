<?php

declare(strict_types=1);

namespace Tests\Feature\Sellers;

use App\DTOs\Accounting\JournalEntryData;
use App\DTOs\Accounting\JournalLineData;
use App\Filament\Admin\Resources\SellerProfiles\Pages\ViewSellerProfile;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\CommissionRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\OrdersRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\SellerProfileResource;
use App\Models\Accounting\AccountingJournalEntry;
use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatus;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\ProductVariation;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SellerProfile;
use App\Models\SubOrder;
use App\Models\User;
use App\Services\Accounting\JournalPostingService;
use App\Services\Accounting\SellerMoneyService;
use Database\Seeders\AccountingChartOfAccountsSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Seller details tabs: the seller's sub-orders with status, channel and payment filters, and the commission the
 * journal booked for them, whose total for a range equals the journal.
 */
class SellerDetailsTabsTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private SellerProfile $profile;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);
        $this->seed(AccountingChartOfAccountsSeeder::class);

        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'Asia/Dhaka'));

        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id,
            'is_active' => true,
        ]);
        [$this->seller, $this->profile] = $this->makeSeller('Padma Textiles');

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * @return array{0: User, 1: SellerProfile}
     */
    private function makeSeller(string $storeName): array
    {
        $seller = User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'seller'], ['name' => 'Seller'])->id,
            'is_active' => true,
        ]);
        $profile = SellerProfile::create([
            'user_id' => $seller->id,
            'store_name' => $storeName,
            'store_slug' => str($storeName)->slug()->toString(),
            'monetization_status' => 'active',
            'commission_rate_percentage' => 10,
            'is_approved' => true,
            'approved_at' => now()->subMonths(2),
        ]);

        return [$seller, $profile];
    }

    /**
     * @param  list<string>  $channels
     */
    private function subOrder(
        string $number,
        string $createdAt,
        string $status = 'delivered',
        array $channels = [SalesChannel::RETAIL],
        string $payment = 'cod',
        bool $selfDelivered = false,
        ?User $seller = null,
    ): SubOrder {
        $created = Carbon::parse($createdAt, 'Asia/Dhaka');
        $order = Order::create([
            'order_number' => 'ORD-'.$number,
            'customer_id' => User::factory()->create()->id,
            'order_status_id' => OrderStatus::where('slug', 'pending')->value('id'),
            'payment_status_id' => PaymentStatus::where('slug', 'unpaid')->value('id'),
            'payment_method_id' => PaymentMethod::where('slug', $payment)->value('id'),
            'shipping_address' => ['address' => 'Dhaka'],
            'total_amount' => 1000,
            'shipping_amount' => 0,
            'discount_amount' => 0,
        ]);

        $subOrder = SubOrder::create([
            'parent_order_id' => $order->id,
            'seller_id' => ($seller ?? $this->seller)->id,
            'sub_order_number' => $number,
            'fulfillment_status_id' => FulfillmentStatus::where('slug', $status)->value('id'),
            'subtotal' => 1000,
            'commission_amount' => 100,
            'shipping_amount' => 0,
            'is_self_delivered' => $selfDelivered,
        ]);
        $subOrder->forceFill(['created_at' => $created, 'updated_at' => $created])->saveQuietly();

        $variation = ProductVariation::query()->orderBy('id')->firstOrFail();
        foreach ($channels as $channel) {
            OrderItem::create([
                'sub_order_id' => $subOrder->id,
                'product_id' => $variation->product_id,
                'variation_id' => $variation->id,
                'sales_channel_id' => SalesChannel::where('slug', $channel)->value('id'),
                'unit_price' => 500,
                'quantity' => 1,
                'total_price' => 500,
                'commission_rate' => 10,
            ]);
        }

        return $subOrder;
    }

    private function commissionEntry(string $date, float $amount, SubOrder $subOrder, string $event = 'cod_delivered'): AccountingJournalEntry
    {
        $sellerId = (int) $subOrder->seller_id;
        $other = $subOrder->is_self_delivered
            ? new JournalLineData(accountSlug: 'seller_wallet_payable', debit: $amount, sellerId: $sellerId, subOrderId: $subOrder->id)
            : new JournalLineData(accountSlug: 'courier_cod_receivable', debit: $amount);

        return app(JournalPostingService::class)->post(new JournalEntryData(
            entryDate: $date,
            financialEvent: $event,
            idempotencyKey: 'tabs-'.(++$this->sequence),
            description: 'Test commission',
            lines: [
                $other,
                new JournalLineData(accountSlug: 'commission_revenue', credit: $amount, sellerId: $sellerId, subOrderId: $subOrder->id),
            ],
        ));
    }

    private function ordersTab(?SellerProfile $profile = null): Testable
    {
        return Livewire::test(OrdersRelationManager::class, [
            'ownerRecord' => $profile ?? $this->profile,
            'pageClass' => ViewSellerProfile::class,
        ]);
    }

    private function commissionTab(?SellerProfile $profile = null): Testable
    {
        return Livewire::test(CommissionRelationManager::class, [
            'ownerRecord' => $profile ?? $this->profile,
            'pageClass' => ViewSellerProfile::class,
        ]);
    }

    public function test_tabs_show_in_order_on_the_details_page(): void
    {
        $this->assertSame(
            [OrdersRelationManager::class, CommissionRelationManager::class],
            array_slice(SellerProfileResource::getRelations(), 0, 2),
        );

        $this->get(SellerProfileResource::getUrl('view', ['record' => $this->profile]))
            ->assertOk()
            ->assertSeeInOrder(['Orders', 'Commission']);
    }

    public function test_a_plain_admin_sees_both_tabs(): void
    {
        $this->actingAs(User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin'])->id,
            'is_active' => true,
        ]));

        $this->assertTrue(OrdersRelationManager::canViewForRecord($this->profile, ViewSellerProfile::class));
        $this->assertTrue(CommissionRelationManager::canViewForRecord($this->profile, ViewSellerProfile::class));
    }

    public function test_orders_tab_filters_by_status_channel_and_range(): void
    {
        $selfCollected = $this->subOrder('SO-A', '2026-12-10 10:00', 'delivered', [SalesChannel::RETAIL], 'cod', true);
        $prepaidWholesale = $this->subOrder('SO-B', '2026-12-12 10:00', 'unfulfilled', [SalesChannel::WHOLESALE], 'bkash');
        $lastMonth = $this->subOrder('SO-C', '2026-11-20 10:00', 'delivered', [SalesChannel::RETAIL], 'cod');
        // 1 AM in Dhaka on 1 Dec is still 30 Nov in UTC; it belongs to December
        $earlyDecember = $this->subOrder('SO-D', '2026-12-01 01:00', 'delivered', [SalesChannel::RETAIL], 'cod');

        $this->ordersTab()
            ->assertCanSeeTableRecords([$selfCollected, $prepaidWholesale, $earlyDecember])
            ->assertCanNotSeeTableRecords([$lastMonth])
            ->assertSee('Commission (expected)')
            ->assertTableColumnStateSet('payment', 'Self-collected COD', $selfCollected)
            ->assertTableColumnStateSet('payment', 'Prepaid', $prepaidWholesale)
            ->assertTableColumnStateSet('payment', 'Courier COD', $earlyDecember)
            ->assertTableColumnStateSet('channel', 'Wholesale', $prepaidWholesale)
            ->filterTable('fulfillment_status_id', FulfillmentStatus::where('slug', 'delivered')->value('id'))
            ->assertCanSeeTableRecords([$selfCollected, $earlyDecember])
            ->assertCanNotSeeTableRecords([$prepaidWholesale, $lastMonth])
            ->resetTableFilters()
            ->filterTable('channel', SalesChannel::WHOLESALE)
            ->assertCanSeeTableRecords([$prepaidWholesale])
            ->assertCanNotSeeTableRecords([$selfCollected, $earlyDecember])
            ->resetTableFilters()
            ->filterTable('payment', 'self_collected_cod')
            ->assertCanSeeTableRecords([$selfCollected])
            ->assertCanNotSeeTableRecords([$prepaidWholesale, $earlyDecember])
            ->resetTableFilters()
            ->filterTable('date_range', ['preset' => 'last_month'])
            ->assertCanSeeTableRecords([$lastMonth])
            ->assertCanNotSeeTableRecords([$selfCollected, $prepaidWholesale, $earlyDecember])
            ->filterTable('date_range', ['preset' => 'custom', 'from' => '2026-12-11', 'to' => '2026-12-12'])
            ->assertCanSeeTableRecords([$prepaidWholesale])
            ->assertCanNotSeeTableRecords([$selfCollected, $lastMonth])
            ->searchTable('SO-A')
            ->assertCanNotSeeTableRecords([$prepaidWholesale]);
    }

    public function test_invalid_custom_dates_fall_back_to_this_month(): void
    {
        $thisMonth = $this->subOrder('SO-E', '2026-12-10 10:00');
        $lastMonth = $this->subOrder('SO-F', '2026-11-20 10:00');

        $this->ordersTab()
            ->filterTable('date_range', ['preset' => 'custom', 'from' => '2026-02-31', 'to' => "2026-12-01' OR 1=1 --"])
            ->assertCanSeeTableRecords([$thisMonth])
            ->assertCanNotSeeTableRecords([$lastMonth]);
    }

    public function test_orders_row_opens_the_admin_order_view(): void
    {
        $subOrder = $this->subOrder('SO-G', '2026-12-10 10:00');

        $this->ordersTab()->assertTableActionDoesNotExist('delete');

        $this->assertSame(
            route('filament.admin.resources.orders.view', $subOrder->parent_order_id),
            OrdersRelationManager::orderUrl($subOrder),
        );
    }

    public function test_mixed_channel_sub_order_appears_under_both_channel_filters(): void
    {
        $mixed = $this->subOrder('SO-M', '2026-12-10 10:00', 'delivered', [SalesChannel::RETAIL, SalesChannel::WHOLESALE]);
        $retail = $this->subOrder('SO-R', '2026-12-10 11:00', 'delivered', [SalesChannel::RETAIL]);

        $this->ordersTab()
            ->assertTableColumnStateSet('channel', 'Both', $mixed)
            ->assertTableColumnStateSet('channel', 'Retail', $retail)
            ->filterTable('channel', SalesChannel::RETAIL)
            ->assertCanSeeTableRecords([$mixed, $retail])
            ->filterTable('channel', SalesChannel::WHOLESALE)
            ->assertCanSeeTableRecords([$mixed])
            ->assertCanNotSeeTableRecords([$retail]);
    }

    public function test_commission_tab_total_equals_the_journal_for_the_range(): void
    {
        $courier = $this->subOrder('SO-K1', '2026-12-02 10:00');
        $selfCollected = $this->subOrder('SO-K2', '2026-12-03 10:00', selfDelivered: true);
        $refunded = $this->subOrder('SO-K3', '2026-12-04 10:00', payment: 'bkash');
        $november = $this->subOrder('SO-K4', '2026-11-04 10:00');

        $courierEntry = $this->commissionEntry('2026-12-05', 100.00, $courier);
        $selfEntry = $this->commissionEntry('2026-12-08', 50.00, $selfCollected, 'cod_self_delivered');
        $refundedEntry = $this->commissionEntry('2026-12-09', 30.00, $refunded, 'order_prepaid_received');
        $reversal = app(JournalPostingService::class)->reverse($refundedEntry, 'Refunded');
        $novemberEntry = $this->commissionEntry('2026-11-06', 70.00, $november);

        $journal = app(SellerMoneyService::class)->periodFigures($this->seller->id, '2026-12-01', '2026-12-15');
        $this->assertSame(150.0, $journal['commission_net']);

        $tab = $this->commissionTab()
            ->assertCanSeeTableRecords([$courierEntry, $selfEntry, $refundedEntry, $reversal])
            ->assertCanNotSeeTableRecords([$novemberEntry])
            ->assertSee('-৳30.00')
            ->assertSee('SO-K3')
            ->assertSee('Cut from their payout')
            ->assertSee('Charged to their balance (they kept the cash)')
            ->assertSee('Correction (reverses an earlier entry)')
            ->assertSee('Net commission in range')
            ->assertSee('৳150.00')
            ->assertSee('Received ৳100.00 · Owed ৳50.00')
            ->assertDontSee('Owed (while balance below zero)');

        $rows = $tab->instance()->getFilteredTableQuery()->get();
        $this->assertSame(4, $rows->count());
        $this->assertEqualsWithDelta($journal['commission_net'], $rows->sum(fn ($row): float => (float) $row->amount), 0.001);
        $this->assertEqualsWithDelta(-30.0, (float) $rows->firstWhere('id', $reversal->id)->amount, 0.001);

        $tab->filterTable('how_collected', 'balance')
            ->assertCanSeeTableRecords([$selfEntry])
            ->assertCanNotSeeTableRecords([$courierEntry, $refundedEntry])
            ->filterTable('how_collected', 'payout')
            ->assertCanSeeTableRecords([$courierEntry, $refundedEntry, $reversal])
            ->assertCanNotSeeTableRecords([$selfEntry])
            ->resetTableFilters()
            ->filterTable('date_range', ['preset' => 'last_month'])
            ->assertCanSeeTableRecords([$novemberEntry])
            ->assertCanNotSeeTableRecords([$courierEntry])
            ->assertSee('৳70.00');

        $this->assertSame(
            route('filament.admin.resources.accounting-journal-entries.view', $courierEntry->id),
            CommissionRelationManager::entryUrl($courierEntry->id),
        );
    }

    public function test_owed_in_the_footer_never_exceeds_the_balance_below_zero(): void
    {
        $sale = $this->subOrder('SO-S1', '2026-12-02 10:00', payment: 'bkash');
        $selfCollected = $this->subOrder('SO-S2', '2026-12-03 10:00', selfDelivered: true);

        // The seller has ৳120 of earnings with us, then owes ৳200 commission on cash they kept: ৳80 below zero
        app(JournalPostingService::class)->post(new JournalEntryData(
            entryDate: '2026-12-02',
            financialEvent: 'order_prepaid_received',
            idempotencyKey: 'tabs-earnings',
            description: 'Test earnings',
            lines: [
                new JournalLineData(accountSlug: 'courier_cod_receivable', debit: 120.00),
                new JournalLineData(accountSlug: 'seller_wallet_payable', credit: 120.00, sellerId: $this->seller->id, subOrderId: $sale->id),
            ],
        ));
        $selfEntry = $this->commissionEntry('2026-12-05', 200.00, $selfCollected, 'cod_self_delivered');

        $fromBalance = app(SellerMoneyService::class)->summary($this->seller->id)['they_owe_us']['from_balance'];
        $journal = app(SellerMoneyService::class)->periodFigures($this->seller->id, '2026-12-01', '2026-12-15');
        $this->assertSame(80.0, $fromBalance);
        $this->assertSame(80.0, $journal['commission_owed']);
        $this->assertLessThanOrEqual($fromBalance, $journal['commission_owed']);

        $this->commissionTab()
            ->assertCanSeeTableRecords([$selfEntry])
            ->assertSee('Charged to their balance (they kept the cash)')
            ->assertSee('Received ৳120.00 · Owed ৳80.00')
            ->assertDontSee('Owed (while balance below zero)')
            ->assertDontSee('Owed ৳200.00');
    }

    public function test_other_sellers_rows_never_appear(): void
    {
        [$otherSeller, $otherProfile] = $this->makeSeller('Meghna Traders');

        $mine = $this->subOrder('SO-MINE', '2026-12-10 10:00');
        $theirs = $this->subOrder('SO-THEIRS', '2026-12-10 10:00', seller: $otherSeller);
        $myEntry = $this->commissionEntry('2026-12-10', 40.00, $mine);
        $theirEntry = $this->commissionEntry('2026-12-10', 60.00, $theirs);

        $this->ordersTab()
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs])
            ->assertDontSee('SO-THEIRS');

        $this->commissionTab()
            ->assertCanSeeTableRecords([$myEntry])
            ->assertCanNotSeeTableRecords([$theirEntry])
            ->assertDontSee('SO-THEIRS')
            ->assertDontSee('৳60.00');

        $this->commissionTab($otherProfile)
            ->assertCanSeeTableRecords([$theirEntry])
            ->assertCanNotSeeTableRecords([$myEntry]);
    }
}
