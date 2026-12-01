<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\DTOs\Accounting\JournalEntryData;
use App\DTOs\Accounting\JournalLineData;
use App\Models\Accounting\AccountingJournalEntry;
use App\Models\FulfillmentStatus;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\SubOrder;
use App\Models\User;
use App\Services\Accounting\JournalPostingService;
use App\Services\Accounting\SellerMoneyService;
use Database\Seeders\AccountingChartOfAccountsSeeder;
use Database\Seeders\SystemLookupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin seller details: a seller's commission, cash owed and payouts for a date range come from the journal,
 * netted for refunds, and the money they owe us never exceeds what their balance is below zero.
 */
class SellerMoneyPeriodTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private User $seller;

    private SellerMoneyService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SystemLookupSeeder::class);
        $this->seed(AccountingChartOfAccountsSeeder::class);

        $this->seller = User::factory()->create();
        $this->service = app(SellerMoneyService::class);
    }

    /**
     * @param  list<JournalLineData>  $lines
     */
    private function postEntry(string $date, string $event, array $lines): void
    {
        app(JournalPostingService::class)->post(new JournalEntryData(
            entryDate: $date,
            financialEvent: $event,
            idempotencyKey: 'period-'.(++$this->sequence),
            description: 'Test '.$event,
            lines: $lines,
        ));
    }

    private function commission(string $date, float $amount): void
    {
        $this->postEntry($date, 'cod_delivered', [
            new JournalLineData(accountSlug: 'courier_cod_receivable', debit: $amount),
            new JournalLineData(accountSlug: 'commission_revenue', credit: $amount, sellerId: $this->seller->id),
        ]);
    }

    private function selfDelivered(string $date, float $amount): void
    {
        $this->postEntry($date, 'cod_self_delivered', [
            new JournalLineData(accountSlug: 'seller_wallet_payable', debit: $amount, sellerId: $this->seller->id),
            new JournalLineData(accountSlug: 'commission_revenue', credit: $amount, sellerId: $this->seller->id),
        ]);
    }

    public function test_commission_in_range_is_net_of_a_refund_in_the_same_range(): void
    {
        $this->commission('2026-11-10', 100.00);
        $this->postEntry('2026-11-12', 'refund_processed', [
            new JournalLineData(accountSlug: 'commission_revenue', debit: 100.00, sellerId: $this->seller->id),
            new JournalLineData(accountSlug: 'courier_cod_receivable', credit: 100.00),
        ]);

        $november = $this->service->periodFigures($this->seller->id, '2026-11-01', '2026-11-30');
        $early = $this->service->periodFigures($this->seller->id, '2026-11-01', '2026-11-11');

        $this->assertSame(0.0, $november['commission_net']);
        $this->assertSame(100.0, $early['commission_net']);
        $this->assertSame(100.0, $early['commission_received']);
    }

    public function test_self_collected_commission_is_owed_while_balance_is_below_zero(): void
    {
        $this->selfDelivered('2026-11-10', 100.00);

        $owing = $this->service->periodFigures($this->seller->id, '2026-11-01', '2026-11-30');
        $this->assertSame(100.0, $owing['commission_net']);
        $this->assertSame(100.0, $owing['commission_owed']);
        $this->assertSame(0.0, $owing['commission_received']);

        $this->postEntry('2026-11-15', 'cod_deficit_paid', [
            new JournalLineData(accountSlug: 'bank_operating', debit: 100.00),
            new JournalLineData(accountSlug: 'seller_wallet_payable', credit: 100.00, sellerId: $this->seller->id),
        ]);

        $paid = $this->service->periodFigures($this->seller->id, '2026-11-01', '2026-11-30');
        $this->assertSame(100.0, $paid['commission_net']);
        $this->assertSame(0.0, $paid['commission_owed']);
        $this->assertSame(100.0, $paid['commission_received']);
    }

    public function test_owed_never_exceeds_balance_below_zero(): void
    {
        $this->selfDelivered('2026-11-10', 100.00);
        $this->postEntry('2026-11-11', 'escrow_released', [
            new JournalLineData(accountSlug: 'courier_cod_receivable', debit: 60.00),
            new JournalLineData(accountSlug: 'seller_wallet_payable', credit: 60.00, sellerId: $this->seller->id),
        ]);

        $figures = $this->service->periodFigures($this->seller->id, '2026-11-01', '2026-11-30');

        $this->assertSame(40.0, $figures['commission_owed']);
        $this->assertSame(60.0, $figures['commission_received']);
    }

    public function test_a_reversed_self_delivery_is_not_owed(): void
    {
        $this->selfDelivered('2026-11-10', 100.00);
        $entry = AccountingJournalEntry::query()->where('financial_event', 'cod_self_delivered')->firstOrFail();
        app(JournalPostingService::class)->reverse($entry, 'test');

        $figures = $this->service->periodFigures($this->seller->id, '2026-11-01', '2026-11-30');

        $this->assertSame(0.0, $figures['commission_net']);
        $this->assertSame(0.0, $figures['commission_owed']);
    }

    public function test_paid_to_them_counts_only_disbursed_payouts_in_range(): void
    {
        $this->postEntry('2026-11-05', 'payout_requested', [
            new JournalLineData(accountSlug: 'seller_wallet_payable', debit: 500.00, sellerId: $this->seller->id),
            new JournalLineData(accountSlug: 'reserved_payout_payable', credit: 500.00, sellerId: $this->seller->id),
        ]);
        $this->postEntry('2026-11-10', 'payout_disbursed', [
            new JournalLineData(accountSlug: 'reserved_payout_payable', debit: 200.00, sellerId: $this->seller->id),
            new JournalLineData(accountSlug: 'bank_operating', credit: 200.00),
        ]);
        $this->postEntry('2026-11-12', 'payout_rejected', [
            new JournalLineData(accountSlug: 'reserved_payout_payable', debit: 100.00, sellerId: $this->seller->id),
            new JournalLineData(accountSlug: 'seller_wallet_payable', credit: 100.00, sellerId: $this->seller->id),
        ]);
        $this->postEntry('2026-12-05', 'payout_disbursed', [
            new JournalLineData(accountSlug: 'reserved_payout_payable', debit: 150.00, sellerId: $this->seller->id),
            new JournalLineData(accountSlug: 'bank_operating', credit: 150.00),
        ]);

        $this->assertSame(200.0, $this->service->periodFigures($this->seller->id, '2026-11-01', '2026-11-30')['paid_to_them']);
        $this->assertSame(150.0, $this->service->periodFigures($this->seller->id, '2026-12-01', '2026-12-31')['paid_to_them']);
    }

    public function test_orders_count_and_value_follow_the_range(): void
    {
        $unpaid = PaymentStatus::firstOrCreate(['slug' => 'unpaid'], ['name' => 'Unpaid']);
        $pending = OrderStatus::firstOrCreate(['slug' => 'pending'], ['name' => 'Pending']);
        $fulfillment = FulfillmentStatus::firstOrCreate(['slug' => 'pending'], ['name' => 'Pending']);
        $cod = PaymentMethod::firstOrCreate(['slug' => 'cod'], ['name' => 'Cash On Delivery']);
        $customer = User::factory()->create();

        $make = function (string $number, float $subtotal, string $createdAtUtc) use ($unpaid, $pending, $fulfillment, $cod, $customer): void {
            $order = Order::create([
                'order_number' => 'ORD-'.$number,
                'customer_id' => $customer->id,
                'order_status_id' => $pending->id,
                'payment_status_id' => $unpaid->id,
                'payment_method_id' => $cod->id,
                'shipping_address' => ['address' => 'Dhaka'],
                'total_amount' => $subtotal,
                'shipping_amount' => 0,
                'discount_amount' => 0,
            ]);
            $sub = SubOrder::create([
                'parent_order_id' => $order->id,
                'seller_id' => $this->seller->id,
                'sub_order_number' => 'ORD-'.$number.'-A',
                'fulfillment_status_id' => $fulfillment->id,
                'subtotal' => $subtotal,
                'commission_amount' => 0,
                'shipping_amount' => 0,
                'is_self_delivered' => false,
            ]);
            SubOrder::withoutEvents(fn () => SubOrder::whereKey($sub->id)->toBase()->update(['created_at' => $createdAtUtc]));
        };

        $make('1', 300.00, '2026-11-10 06:00:00');
        // 19:00 UTC on 30 Nov is 01:00 on 1 Dec in Dhaka, so it belongs to December
        $make('2', 450.00, '2026-11-30 19:00:00');
        $make('3', 50.00, '2026-12-20 06:00:00');

        $november = $this->service->periodFigures($this->seller->id, '2026-11-01', '2026-11-30');
        $december = $this->service->periodFigures($this->seller->id, '2026-12-01', '2026-12-31');

        $this->assertSame(1, $november['orders_count']);
        $this->assertSame(300.0, $november['orders_value']);
        $this->assertSame(2, $december['orders_count']);
        $this->assertSame(500.0, $december['orders_value']);
    }

    public function test_commission_lines_query_returns_one_row_per_entry(): void
    {
        $this->commission('2026-11-10', 100.00);
        $this->postEntry('2026-11-12', 'refund_processed', [
            new JournalLineData(accountSlug: 'commission_revenue', debit: 30.00, sellerId: $this->seller->id),
            new JournalLineData(accountSlug: 'courier_cod_receivable', credit: 30.00),
        ]);

        $rows = $this->service->commissionLinesQuery($this->seller->id)->orderBy('entries.entry_date')->get();

        $this->assertCount(2, $rows);
        $this->assertEquals([100.0, -30.0], $rows->map(fn ($row): float => (float) $row->amount)->all());
    }

    public function test_timeline_filters_by_date_and_event(): void
    {
        $this->selfDelivered('2026-11-10', 100.00);
        $this->postEntry('2026-11-20', 'cod_deficit_paid', [
            new JournalLineData(accountSlug: 'bank_operating', debit: 40.00),
            new JournalLineData(accountSlug: 'seller_wallet_payable', credit: 40.00, sellerId: $this->seller->id),
        ]);

        $all = $this->service->timeline($this->seller->id);
        $byDate = $this->service->timeline($this->seller->id, from: '2026-11-15', to: '2026-11-30');
        $byEvent = $this->service->timeline($this->seller->id, event: 'cod_self_delivered');

        $this->assertCount(2, $all);
        $this->assertCount(1, $byDate);
        $this->assertSame(40.0, $byDate[0]['change']);
        $this->assertSame(-60.0, $byDate[0]['balance_after']);
        $this->assertCount(1, $byEvent);
        $this->assertSame(-100.0, $byEvent[0]['change']);
        // Filtering does not change the true balance after the entry
        $this->assertSame(-100.0, $byEvent[0]['balance_after']);
    }
}
