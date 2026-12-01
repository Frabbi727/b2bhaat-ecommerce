<?php

declare(strict_types=1);

namespace Tests\Feature\Sellers;

use App\DTOs\Accounting\JournalEntryData;
use App\DTOs\Accounting\JournalLineData;
use App\Filament\Admin\Resources\SellerProfiles\Pages\ViewSellerProfile;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\BillsRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\CommissionRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\MoneyHistoryRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\NotesRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\OrdersRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\OverviewRelationManager;
use App\Filament\Admin\Resources\SellerProfiles\RelationManagers\PayoutsRelationManager;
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
use App\Models\SellerAdminNote;
use App\Models\SellerInvoice;
use App\Models\SellerPayment;
use App\Models\SellerPlan;
use App\Models\SellerProfile;
use App\Models\SellerSubscription;
use App\Models\SellerSuspensionEvent;
use App\Models\SellerWallet;
use App\Models\SubOrder;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Accounting\JournalPostingService;
use App\Services\Accounting\SellerMoneyService;
use App\Services\Escrow\EscrowLedgerService;
use App\Services\Monetization\MonetizationSuspensionService;
use App\Services\Sellers\SellerOverview;
use Database\Seeders\AccountingChartOfAccountsSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use Filament\Actions\Testing\TestAction;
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

    private User $admin;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);
        $this->seed(AccountingChartOfAccountsSeeder::class);

        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'Asia/Dhaka'));

        $this->admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id,
            'is_active' => true,
        ]);
        [$this->seller, $this->profile] = $this->makeSeller('Padma Textiles');

        $this->actingAs($this->admin);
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
        return $this->tab(OrdersRelationManager::class, $profile);
    }

    private function commissionTab(?SellerProfile $profile = null): Testable
    {
        return $this->tab(CommissionRelationManager::class, $profile);
    }

    /**
     * @param  class-string  $relationManager
     */
    private function tab(string $relationManager, ?SellerProfile $profile = null): Testable
    {
        return Livewire::test($relationManager, [
            'ownerRecord' => $profile ?? $this->profile,
            'pageClass' => ViewSellerProfile::class,
        ]);
    }

    private function bill(string $number, string $type, float $amount, string $status = SellerInvoice::STATUS_UNPAID, ?int $subscriptionId = null): SellerInvoice
    {
        return SellerInvoice::create([
            'invoice_number' => $number,
            'seller_id' => $this->seller->id,
            'subscription_id' => $subscriptionId,
            'invoice_type' => $type,
            'subtotal' => $amount,
            'total_amount' => $amount,
            'status' => $status,
            'due_date' => '2026-12-20',
            'paid_at' => $status === SellerInvoice::STATUS_PAID ? now() : null,
        ]);
    }

    private function walletEntry(string $date, string $event, float $amount, string $from, string $to): AccountingJournalEntry
    {
        return app(JournalPostingService::class)->post(new JournalEntryData(
            entryDate: $date,
            financialEvent: $event,
            idempotencyKey: 'tabs-'.(++$this->sequence),
            description: 'Test wallet entry',
            lines: [
                new JournalLineData(accountSlug: $from, debit: $amount, sellerId: str_starts_with($from, 'seller_') ? $this->seller->id : null),
                new JournalLineData(accountSlug: $to, credit: $amount, sellerId: $this->seller->id),
            ],
        ));
    }

    public function test_tabs_show_in_order_on_the_details_page(): void
    {
        $this->assertSame(
            [
                OverviewRelationManager::class,
                OrdersRelationManager::class,
                CommissionRelationManager::class,
                BillsRelationManager::class,
                PayoutsRelationManager::class,
                MoneyHistoryRelationManager::class,
                NotesRelationManager::class,
            ],
            SellerProfileResource::getRelations(),
        );

        $this->get(SellerProfileResource::getUrl('view', ['record' => $this->profile]))
            ->assertOk()
            ->assertSeeInOrder(['Overview', 'Orders', 'Commission', 'Bills &amp; plan', 'Payouts', 'Money history', 'Notes'], escape: false)
            ->assertSee('All notes');
    }

    public function test_every_new_tab_opens_for_a_plain_admin_and_renders(): void
    {
        $this->actingAs(User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin'])->id,
            'is_active' => true,
        ]));

        foreach ([OverviewRelationManager::class, BillsRelationManager::class, PayoutsRelationManager::class, MoneyHistoryRelationManager::class, NotesRelationManager::class] as $relationManager) {
            $this->assertTrue($relationManager::canViewForRecord($this->profile, ViewSellerProfile::class), $relationManager);
            $this->tab($relationManager)->assertOk();
        }
    }

    public function test_overview_shows_the_trend_and_top_products(): void
    {
        $first = $this->subOrder('SO-V1', '2026-12-02 10:00');
        // 8 pm UTC on 1 Dec is 2 am on 2 Dec in Dhaka
        $this->subOrder('SO-V2', '2026-12-02 10:00')->forceFill(['created_at' => Carbon::parse('2026-12-01 20:00:00', 'UTC')])->saveQuietly();
        $this->subOrder('SO-V3', '2026-11-28 10:00');
        $this->commissionEntry('2026-12-02', 80.00, $first);

        $daily = app(SellerOverview::class)->trend($this->seller->id, '2026-12-01', '2026-12-15');
        $this->assertSame('day', $daily['bucket']);
        $this->assertCount(15, $daily['labels']);
        $this->assertSame(2, $daily['orders'][1]);
        $this->assertSame(80.0, $daily['commission'][1]);
        $this->assertSame(0, $daily['orders'][0]);

        $weekly = app(SellerOverview::class)->trend($this->seller->id, '2026-11-01', '2026-12-15');
        $this->assertSame('week', $weekly['bucket']);
        $this->assertCount(7, $weekly['labels']);
        $this->assertSame(3, array_sum($weekly['orders']));
        $this->assertSame(80.0, array_sum($weekly['commission']));

        $top = app(SellerOverview::class)->topProducts($this->seller->id, '2026-12-01', '2026-12-15');
        $this->assertCount(1, $top);
        $this->assertSame(1000.0, $top[0]['value']);

        $this->tab(OverviewRelationManager::class)
            ->assertSee('Top products by value')
            ->assertSee($top[0]['title']);
    }

    public function test_bills_tab_marks_a_bill_paid_from_the_row(): void
    {
        $plan = SellerPlan::create(['name' => 'Growth', 'slug' => 'growth', 'subscription_price' => 499.00, 'max_active_products' => 75, 'is_active' => true]);
        $subscription = SellerSubscription::create([
            'seller_id' => $this->seller->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->addDays(20),
        ]);
        $planFee = $this->bill('SINV-T8-1', SellerInvoice::TYPE_SUBSCRIPTION_FEE, 499.00, subscriptionId: $subscription->id);
        $listingPack = $this->bill('SINV-T8-2', SellerInvoice::TYPE_LISTING_PACK, 200.00);
        SellerPayment::create([
            'invoice_id' => $listingPack->id,
            'seller_id' => $this->seller->id,
            'amount' => 200.00,
            'payment_method' => 'bkash',
            'transaction_reference' => 'BK-PROOF-1',
            'status' => SellerPayment::STATUS_PENDING_VERIFICATION,
        ]);
        $paid = $this->bill('SINV-T8-3', SellerInvoice::TYPE_MANUAL_FEE, 50.00, SellerInvoice::STATUS_PAID);

        $tab = $this->tab(BillsRelationManager::class)
            ->assertSee('Growth')
            ->assertSee('Next payment')
            ->assertCanSeeTableRecords([$planFee, $listingPack, $paid])
            ->assertTableColumnStateSet('type', 'Plan fee', $planFee)
            ->assertTableColumnStateSet('type', 'Other fee', $paid)
            ->assertTableColumnStateSet('bill_status', 'Waiting for our check', $listingPack)
            ->assertTableActionVisible('markBillPaid', $planFee)
            ->assertTableActionHidden('markBillPaid', $paid)
            ->assertTableActionHidden('checkSubmittedPayment', $planFee)
            ->assertTableActionVisible('checkSubmittedPayment', $listingPack)
            ->assertTableActionHidden('markBillPaid', $listingPack)
            ->filterTable('bill_status', 'waiting_check')
            ->assertCanSeeTableRecords([$listingPack])
            ->assertCanNotSeeTableRecords([$planFee, $paid])
            ->filterTable('bill_status', 'unpaid')
            ->assertCanSeeTableRecords([$planFee])
            ->assertCanNotSeeTableRecords([$listingPack, $paid])
            ->resetTableFilters()
            ->filterTable('invoice_type', 'other')
            ->assertCanSeeTableRecords([$paid])
            ->assertCanNotSeeTableRecords([$planFee, $listingPack])
            ->resetTableFilters();

        $tab->callTableAction('markBillPaid', $planFee, [
            'payment_method' => 'bkash',
            'amount' => 499.00,
            'transaction_reference' => 'BK-T8-ROW',
        ])->assertHasNoTableActionErrors();

        $this->assertSame(SellerInvoice::STATUS_PAID, $planFee->fresh()->status);
        $this->assertSame(SellerInvoice::STATUS_UNPAID, $listingPack->fresh()->status);
        $this->assertSame(1, SellerAdminNote::where('seller_id', $this->seller->id)->where('kind', SellerAdminNote::KIND_BILL_PAID)->count());

        $tab->assertTableActionHidden('markBillPaid', $planFee->fresh())
            ->assertTableColumnStateSet('method', 'bKash', $planFee->fresh());

        $tab->callTableAction('checkSubmittedPayment', $listingPack, ['decision' => 'approve'])
            ->assertHasNoTableActionErrors();

        $this->assertSame(SellerInvoice::STATUS_PAID, $listingPack->fresh()->status);
    }

    public function test_payouts_tab_pays_a_pending_request_once(): void
    {
        SellerWallet::firstOrCreate(['seller_id' => $this->seller->id], ['available_balance' => 5000, 'escrow_held_balance' => 0]);
        $payout = app(EscrowLedgerService::class)->requestPayout($this->seller, 1000.00);
        $rejected = app(EscrowLedgerService::class)->requestPayout($this->seller, 600.00);
        app(EscrowLedgerService::class)->rejectPayout($rejected, 'Wrong account');

        $tab = $this->tab(PayoutsRelationManager::class)
            ->assertCanSeeTableRecords([$payout, $rejected])
            ->assertTableActionVisible('disburse', $payout)
            ->assertTableActionVisible('reject', $payout)
            ->assertTableActionHidden('disburse', $rejected)
            ->filterTable('status', WalletTransaction::STATUS_REJECTED)
            ->assertCanSeeTableRecords([$rejected])
            ->assertCanNotSeeTableRecords([$payout])
            ->resetTableFilters();

        $this->assertSame(2, $tab->instance()->getFilteredTableQuery()->count(), 'Only payout requests are listed');

        $tab->callTableAction('disburse', $payout, ['channel' => 'bkash', 'transaction_id' => 'TRX-T8-1'])
            ->assertHasNoTableActionErrors()
            ->assertTableActionHidden('disburse', $payout->fresh())
            ->assertTableColumnStateSet('channel', 'bKash', $payout->fresh())
            ->assertTableColumnStateSet('trx_id', 'TRX-T8-1', $payout->fresh());

        $this->assertSame(WalletTransaction::STATUS_DISBURSED, $payout->fresh()->status);
        $this->assertSame(1, WalletTransaction::where('status', WalletTransaction::STATUS_DISBURSED)->count());
        $this->assertSame(1, SellerAdminNote::where('seller_id', $this->seller->id)->where('kind', SellerAdminNote::KIND_PAYOUT_PAID)->count());
    }

    public function test_money_history_filters_by_event(): void
    {
        $delivered = $this->walletEntry('2026-12-03', 'cod_delivered', 300.00, 'courier_cod_receivable', 'seller_escrow_payable');
        $released = $this->walletEntry('2026-12-06', 'escrow_released', 300.00, 'seller_escrow_payable', 'seller_wallet_payable');
        $november = $this->walletEntry('2026-11-10', 'cod_delivered', 120.00, 'courier_cod_receivable', 'seller_escrow_payable');

        $this->tab(MoneyHistoryRelationManager::class)
            ->assertSee($delivered->journal_number)
            ->assertSee($released->journal_number)
            ->assertDontSee($november->journal_number)
            ->set('event', 'escrow_released')
            ->assertSee($released->journal_number)
            ->assertDontSee($delivered->journal_number)
            ->set('event', 'not-an-event')
            ->assertSee($released->journal_number)
            ->assertSee($delivered->journal_number)
            ->set('event', '')
            ->set('preset', 'last_month')
            ->assertSee($november->journal_number)
            ->assertDontSee($delivered->journal_number)
            ->set('preset', 'custom')
            ->set('from', '2026-12-05')
            ->set('to', "2026-12-06' OR 1=1")
            ->assertSee($delivered->journal_number, 'Invalid custom dates fall back to this month');
    }

    public function test_a_suspension_whose_note_was_written_seconds_later_shows_once(): void
    {
        SellerSuspensionEvent::create([
            'seller_id' => $this->seller->id,
            'trigger_type' => SellerSuspensionEvent::TRIGGER_ADMIN_MANUAL,
            'snapshot_active_product_ids' => [],
            'suspended_at' => Carbon::parse('2026-12-10 08:00:00', 'UTC'),
            'restored_at' => Carbon::parse('2026-12-12 08:00:00', 'UTC'),
            'reason' => 'Unpaid plan fee',
            'action_by_user_id' => $this->admin->id,
        ]);
        foreach ([[SellerAdminNote::KIND_SUSPENDED, 'Suspended: Unpaid plan fee', '2026-12-10 08:00:03'], [SellerAdminNote::KIND_RESTORED, 'Restored. 0 products reactivated.', '2026-12-12 08:00:02']] as [$kind, $body, $at]) {
            SellerAdminNote::create(['seller_id' => $this->seller->id, 'author_id' => $this->admin->id, 'kind' => $kind, 'body' => $body])
                ->forceFill(['created_at' => Carbon::parse($at, 'UTC')])->saveQuietly();
        }

        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'Asia/Dhaka'));
        $kinds = $this->tab(NotesRelationManager::class)->instance()->getTableRecords()->pluck('kind')->all();

        $this->assertSame(['restored', 'suspended'], $kinds);
    }

    public function test_notes_tab_shows_past_suspensions_and_has_no_delete(): void
    {
        SellerSuspensionEvent::create([
            'seller_id' => $this->seller->id,
            'trigger_type' => SellerSuspensionEvent::TRIGGER_ADMIN_MANUAL,
            'snapshot_active_product_ids' => [],
            'suspended_at' => Carbon::parse('2026-10-01 10:00'),
            'restored_at' => Carbon::parse('2026-10-05 10:00'),
            'reason' => 'Fake trade licence sent',
            'action_by_user_id' => $this->admin->id,
        ]);
        $note = SellerAdminNote::create([
            'seller_id' => $this->seller->id,
            'author_id' => $this->admin->id,
            'kind' => SellerAdminNote::KIND_NOTE,
            'body' => 'Owner promised to pay on Friday',
        ]);
        [$other] = $this->makeSeller('Meghna Traders');
        SellerAdminNote::create(['seller_id' => $other->id, 'kind' => SellerAdminNote::KIND_NOTE, 'body' => 'Someone else entirely']);

        // A suspension made now writes its own note; the suspension log row for it must not show twice
        app(MonetizationSuspensionService::class)->suspendSeller($this->seller, 'Unpaid plan fee', $this->admin);

        $tab = $this->tab(NotesRelationManager::class)
            ->assertSee('Owner promised to pay on Friday')
            ->assertSee('Fake trade licence sent')
            ->assertSee('Suspended: Unpaid plan fee')
            ->assertDontSee('Someone else entirely')
            ->assertTableActionDoesNotExist('delete')
            ->assertTableActionDoesNotExist('edit')
            ->assertActionExists(TestAction::make('addNote')->table());

        $kinds = $tab->instance()->getTableRecords()->pluck('kind')->all();
        $this->assertSame(['suspended', 'note', 'restored', 'suspended'], $kinds, 'Newest first, past suspension and restore from the log, no duplicates');

        $tab->filterTable('kind', 'suspended');
        $this->assertSame(['suspended', 'suspended'], $tab->instance()->getFilteredTableQuery()->get()->pluck('kind')->all());

        $tab->resetTableFilters()
            ->callAction(TestAction::make('addNote')->table(), ['body' => 'Visited the factory'])
            ->assertHasNoActionErrors();

        $this->assertSame(1, SellerAdminNote::where('seller_id', $this->seller->id)->where('body', 'Visited the factory')->where('author_id', $this->admin->id)->count());
        $this->assertTrue($note->exists);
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

    public function test_paying_a_bill_from_the_bills_tab_tells_the_page(): void
    {
        $bill = $this->bill('SINV-EVT-1', SellerInvoice::TYPE_LISTING_PACK, 200.00);

        $this->tab(BillsRelationManager::class)
            ->callTableAction('markBillPaid', $bill, [
                'payment_method' => 'bkash',
                'amount' => 200.00,
                'transaction_reference' => 'BK-EVT-1',
            ])
            ->assertHasNoTableActionErrors()
            ->assertDispatched(ViewSellerProfile::UPDATED_EVENT);

        $this->assertSame(SellerInvoice::STATUS_PAID, $bill->fresh()->status);
    }

    public function test_adding_a_note_from_the_notes_tab_tells_the_page(): void
    {
        $this->tab(NotesRelationManager::class)
            ->callTableAction('addNote', data: ['body' => 'Called the owner.'])
            ->assertHasNoTableActionErrors()
            ->assertDispatched(ViewSellerProfile::UPDATED_EVENT);
    }

    public function test_show_older_stops_at_the_row_cap(): void
    {
        $tab = $this->tab(MoneyHistoryRelationManager::class);

        for ($i = 0; $i < 20; $i++) {
            $tab->call('showOlder');
        }

        $this->assertSame(MoneyHistoryRelationManager::MAX_ROWS, $tab->get('limit'));
        $this->assertSame(MoneyHistoryRelationManager::MAX_ROWS, $tab->instance()->shownRows());
        $this->assertFalse($tab->instance()->canShowOlder());
    }
}
