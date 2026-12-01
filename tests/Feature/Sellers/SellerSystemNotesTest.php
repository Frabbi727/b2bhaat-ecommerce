<?php

declare(strict_types=1);

namespace Tests\Feature\Sellers;

use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\SellerAdminNote;
use App\Models\SellerInvoice;
use App\Models\SellerPayment;
use App\Models\SellerPlan;
use App\Models\SellerProfile;
use App\Models\SellerSubscription;
use App\Models\SellerWallet;
use App\Models\Unit;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Escrow\EscrowLedgerService;
use App\Services\Monetization\MonetizationSuspensionService;
use App\Services\Monetization\SellerInvoiceSettlementService;
use Database\Seeders\AccountingChartOfAccountsSeeder;
use Database\Seeders\SystemLookupSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Seller history: money and status events the platform performs are written as system notes.
 */
class SellerSystemNotesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private SellerProfile $profile;

    private SellerSubscription $subscription;

    private SellerInvoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccountingChartOfAccountsSeeder::class);

        $this->admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id,
            'is_active' => true,
        ]);
        $this->seller = User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'seller'], ['name' => 'Seller'])->id,
            'is_active' => true,
        ]);
        $this->profile = SellerProfile::create([
            'user_id' => $this->seller->id,
            'store_name' => 'Notes Store',
            'store_slug' => 'notes-store',
            'monetization_status' => 'grace_period',
            'is_approved' => true,
        ]);
        $plan = SellerPlan::create([
            'name' => 'Growth',
            'slug' => 'growth',
            'subscription_price' => 499.00,
            'max_active_products' => 75,
            'is_active' => true,
        ]);
        $this->subscription = SellerSubscription::create([
            'seller_id' => $this->seller->id,
            'plan_id' => $plan->id,
            'status' => 'grace_period',
            'starts_at' => now()->subDays(31),
            'ends_at' => now()->subDay(),
            'grace_period_ends_at' => now()->addDays(2),
        ]);
        $this->invoice = SellerInvoice::create([
            'invoice_number' => 'SINV-NOTE-1',
            'seller_id' => $this->seller->id,
            'subscription_id' => $this->subscription->id,
            'invoice_type' => SellerInvoice::TYPE_SUBSCRIPTION_FEE,
            'subtotal' => 499.00,
            'total_amount' => 499.00,
            'status' => SellerInvoice::STATUS_UNPAID,
            'due_date' => now()->subDay()->toDateString(),
        ]);
    }

    private function assertSingleNote(string $kind, string $body): SellerAdminNote
    {
        $notes = SellerAdminNote::where('seller_id', $this->seller->id)->get();
        $this->assertCount(1, $notes);
        $this->assertSame($kind, $notes[0]->kind);
        $this->assertSame($body, $notes[0]->body);

        return $notes[0];
    }

    private function requestedPayout(float $amount = 1000.00): WalletTransaction
    {
        $this->profile->update(['monetization_status' => 'active']);
        $this->invoice->update(['status' => SellerInvoice::STATUS_PAID]);
        SellerWallet::create(['seller_id' => $this->seller->id, 'available_balance' => 5000, 'escrow_held_balance' => 0]);

        return app(EscrowLedgerService::class)->requestPayout($this->seller, $amount);
    }

    public function test_manual_suspension_writes_a_note_with_the_admin_as_author(): void
    {
        app(MonetizationSuspensionService::class)->suspendSeller($this->seller, 'Fake stock photos', $this->admin);

        $note = $this->assertSingleNote(SellerAdminNote::KIND_SUSPENDED, 'Suspended: Fake stock photos');
        $this->assertSame($this->admin->id, $note->author_id);
    }

    public function test_automatic_suspension_writes_a_note_without_author(): void
    {
        app(MonetizationSuspensionService::class)->suspendSeller($this->seller, 'Unpaid bill');

        $note = $this->assertSingleNote(SellerAdminNote::KIND_SUSPENDED, 'Suspended: Unpaid bill');
        $this->assertNull($note->author_id);
    }

    public function test_restore_writes_a_note_with_the_product_count(): void
    {
        $service = app(MonetizationSuspensionService::class);
        $this->seed(SystemLookupSeeder::class);
        foreach (['one', 'two'] as $slug) {
            Product::create([
                'seller_id' => $this->seller->id,
                'category_id' => Category::create(['name' => $slug, 'slug' => $slug, 'is_active' => true])->id,
                'sales_channel_id' => SalesChannel::where('slug', SalesChannel::RETAIL)->firstOrFail()->id,
                'unit_id' => Unit::where('symbol', 'pc')->firstOrFail()->id,
                'title' => 'Item '.$slug,
                'slug' => 'item-'.$slug,
                'sku' => 'SKU-'.$slug,
                'regular_price' => 100,
                'buy_price' => 50,
                'is_active' => true,
            ]);
        }
        $service->suspendSeller($this->seller, 'Policy breach', $this->admin);

        $service->restoreSeller($this->seller, $this->admin);

        $restored = SellerAdminNote::where('seller_id', $this->seller->id)->where('kind', SellerAdminNote::KIND_RESTORED)->get();
        $this->assertCount(1, $restored);
        $this->assertSame('Restored. 2 products reactivated.', $restored[0]->body);
        $this->assertSame($this->admin->id, $restored[0]->author_id);
    }

    public function test_recording_an_offline_payment_writes_a_bill_paid_note(): void
    {
        app(SellerInvoiceSettlementService::class)->recordOfflinePayment($this->seller, $this->invoice->id, [
            'payment_method' => SellerPayment::METHOD_BKASH,
            'amount' => 499.00,
            'transaction_reference' => 'BK7XQ1TRX9',
        ], $this->admin);

        $note = $this->assertSingleNote(SellerAdminNote::KIND_BILL_PAID, 'Bill SINV-NOTE-1 marked paid: ৳499.00 by bkash');
        $this->assertSame($this->admin->id, $note->author_id);
    }

    public function test_approving_a_submitted_payment_writes_a_bill_paid_note(): void
    {
        $settlement = app(SellerInvoiceSettlementService::class);
        $payment = $settlement->submitPaymentProof($this->seller, $this->invoice->id, [
            'payment_method' => SellerPayment::METHOD_NAGAD,
            'amount' => 499.00,
            'transaction_reference' => 'NG123456',
        ]);

        $settlement->approveSubmittedPayment($payment, $this->admin);

        $this->assertSingleNote(SellerAdminNote::KIND_BILL_PAID, 'Bill SINV-NOTE-1 marked paid: ৳499.00 by nagad');
    }

    public function test_rejecting_a_submitted_payment_writes_a_note(): void
    {
        $settlement = app(SellerInvoiceSettlementService::class);
        $payment = $settlement->submitPaymentProof($this->seller, $this->invoice->id, [
            'payment_method' => SellerPayment::METHOD_BKASH,
            'amount' => 499.00,
            'transaction_reference' => 'BK-FAKE-1',
        ]);

        $settlement->rejectSubmittedPayment($payment, $this->admin, 'No such TrxID');

        $this->assertSingleNote(SellerAdminNote::KIND_PAYMENT_REJECTED, 'Payment proof rejected for bill SINV-NOTE-1: No such TrxID');
    }

    public function test_disbursing_a_payout_writes_a_note(): void
    {
        $payout = $this->requestedPayout();

        app(EscrowLedgerService::class)->disbursePayout($payout, 'TRX-9001', 'bkash');

        $this->assertSingleNote(SellerAdminNote::KIND_PAYOUT_PAID, 'Paid out ৳1,000.00 by bkash, TrxID TRX-9001');
    }

    public function test_paying_an_already_disbursed_payout_writes_no_second_note(): void
    {
        $payout = $this->requestedPayout();
        $ledger = app(EscrowLedgerService::class);
        $ledger->disbursePayout($payout, 'TRX-9001', 'bkash');

        try {
            $ledger->disbursePayout($payout->fresh(), 'TRX-9002', 'bkash');
            $this->fail('A disbursed payout cannot be paid again');
        } catch (\Exception) {
        }

        $this->assertSame(1, SellerAdminNote::where('seller_id', $this->seller->id)->count());
    }

    public function test_rejecting_a_payout_writes_a_note(): void
    {
        $payout = $this->requestedPayout(750.00);

        app(EscrowLedgerService::class)->rejectPayout($payout, 'Bank details mismatch');

        $this->assertSingleNote(SellerAdminNote::KIND_PAYOUT_REJECTED, 'Payout of ৳750.00 rejected: Bank details mismatch');
    }

    public function test_extending_grace_moves_the_date_and_writes_a_note(): void
    {
        $oldEnd = $this->subscription->grace_period_ends_at->copy();

        $newEnd = app(MonetizationSuspensionService::class)->extendGrace($this->seller, 5, $this->admin);

        $this->assertTrue($newEnd->equalTo($oldEnd->copy()->addDays(5)));
        $this->assertTrue($this->subscription->fresh()->grace_period_ends_at->equalTo($newEnd));
        $this->assertSame('grace_period', $this->profile->fresh()->monetization_status);
        $this->assertSingleNote(
            SellerAdminNote::KIND_GRACE_EXTENDED,
            'Grace extended by 5 days, now ends '.$newEnd->timezone(config('app.display_timezone'))->format('d M Y'),
        );
    }

    public function test_extend_grace_rejects_zero_days(): void
    {
        $this->expectException(DomainException::class);

        try {
            app(MonetizationSuspensionService::class)->extendGrace($this->seller, 0, $this->admin);
        } finally {
            $this->assertSame(0, SellerAdminNote::count());
        }
    }

    public function test_extend_grace_rejects_a_seller_without_an_active_subscription(): void
    {
        $this->subscription->update(['status' => SellerSubscription::STATUS_SUSPENDED]);

        $this->expectException(DomainException::class);

        app(MonetizationSuspensionService::class)->extendGrace($this->seller, 3, $this->admin);
    }
}
