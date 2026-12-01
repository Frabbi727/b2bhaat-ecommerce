<?php

declare(strict_types=1);

namespace Tests\Feature\Sellers;

use App\Filament\Admin\Resources\SellerMonetization\Pages\ListSellerMonetizations;
use App\Filament\Admin\Resources\WalletTransactions\Pages\ListWalletTransactions;
use App\Filament\Admin\Support\SellerDecisionActions;
use App\Models\Role;
use App\Models\SellerAdminNote;
use App\Models\SellerInvoice;
use App\Models\SellerPayment;
use App\Models\SellerPlan;
use App\Models\SellerProfile;
use App\Models\SellerSubscription;
use App\Models\SellerWallet;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Escrow\EscrowLedgerService;
use Database\Seeders\AccountingChartOfAccountsSeeder;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Component;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The shared seller decision actions behave the same wherever they are mounted.
 */
class SellerDecisionActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private SellerProfile $profile;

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
            'store_name' => 'Decision Store',
            'store_slug' => 'decision-store',
            'monetization_status' => 'active',
            'is_approved' => true,
        ]);
        $plan = SellerPlan::create([
            'name' => 'Growth',
            'slug' => 'growth',
            'subscription_price' => 499.00,
            'max_active_products' => 75,
            'is_active' => true,
        ]);
        $subscription = SellerSubscription::create([
            'seller_id' => $this->seller->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->addDays(20),
        ]);
        $this->invoice = SellerInvoice::create([
            'invoice_number' => 'SINV-DEC-1',
            'seller_id' => $this->seller->id,
            'subscription_id' => $subscription->id,
            'invoice_type' => SellerInvoice::TYPE_SUBSCRIPTION_FEE,
            'subtotal' => 499.00,
            'total_amount' => 499.00,
            'status' => SellerInvoice::STATUS_UNPAID,
            'due_date' => now()->toDateString(),
        ]);

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function requestPayout(float $amount): WalletTransaction
    {
        SellerWallet::firstOrCreate(['seller_id' => $this->seller->id], ['available_balance' => 5000, 'escrow_held_balance' => 0]);

        return app(EscrowLedgerService::class)->requestPayout($this->seller, $amount);
    }

    private function notesOfKind(string $kind): int
    {
        return SellerAdminNote::where('seller_id', $this->seller->id)->where('kind', $kind)->count();
    }

    public function test_mark_bill_paid_from_billing_list_still_works(): void
    {
        Livewire::test(ListSellerMonetizations::class)
            ->callTableAction('markBillPaid', $this->profile, [
                'payment_method' => 'bkash',
                'amount' => 499.00,
                'transaction_reference' => 'BK-DEC-1',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(SellerInvoice::STATUS_PAID, $this->invoice->fresh()->status);
        $this->assertSame(1, $this->notesOfKind(SellerAdminNote::KIND_BILL_PAID));
    }

    public function test_marking_the_same_bill_twice_records_once(): void
    {
        $data = ['payment_method' => 'bkash', 'amount' => 499.00, 'transaction_reference' => 'BK-DEC-2'];

        Livewire::test(ListSellerMonetizations::class)
            ->callTableAction('markBillPaid', $this->profile, $data)
            ->callTableAction('markBillPaid', $this->profile, $data + ['invoice_id' => $this->invoice->id])
            ->assertHasTableActionErrors(['invoice_id']);

        $this->assertSame(1, SellerPayment::where('seller_id', $this->seller->id)->count());
        $this->assertSame(1, $this->notesOfKind(SellerAdminNote::KIND_BILL_PAID));
    }

    public function test_suspend_requires_a_reason(): void
    {
        Livewire::test(ListSellerMonetizations::class)
            ->callTableAction('suspend', $this->profile, ['reason' => ''])
            ->assertHasTableActionErrors(['reason' => ['required']]);

        $this->assertSame('active', $this->profile->fresh()->monetization_status);
    }

    public function test_pay_out_twice_disburses_once(): void
    {
        $payout = $this->requestPayout(1000.00);

        Livewire::test(SellerDecisionActionsHost::class, ['profile' => $this->profile])
            ->callAction('payOut', ['channel' => 'bank', 'transaction_id' => 'TRX-DEC-1'])
            ->assertActionHidden('payOut');

        $this->assertSame(WalletTransaction::STATUS_DISBURSED, $payout->fresh()->status);
        $this->assertSame(1, WalletTransaction::where('status', WalletTransaction::STATUS_DISBURSED)->count());
        $this->assertSame(1, $this->notesOfKind(SellerAdminNote::KIND_PAYOUT_PAID));
    }

    public function test_pay_out_acts_on_the_oldest_pending_payout_and_is_hidden_when_none(): void
    {
        $host = Livewire::test(SellerDecisionActionsHost::class, ['profile' => $this->profile]);
        $host->assertActionHidden('payOut')->assertActionHidden('rejectPayout');

        $oldest = $this->requestPayout(1000.00);
        $newest = $this->requestPayout(500.00);

        Livewire::test(SellerDecisionActionsHost::class, ['profile' => $this->profile])
            ->assertActionVisible('payOut')
            ->callAction('payOut', ['channel' => 'bank', 'transaction_id' => 'TRX-DEC-3']);

        $this->assertSame(WalletTransaction::STATUS_DISBURSED, $oldest->fresh()->status);
        $this->assertSame(WalletTransaction::STATUS_REQUESTED, $newest->fresh()->status);
    }

    public function test_a_stale_pay_out_form_does_not_pay_the_next_payout(): void
    {
        $shown = $this->requestPayout(1000.00);
        $next = $this->requestPayout(500.00);

        Livewire::test(SellerDecisionActionsHost::class, ['profile' => $this->profile])
            ->mountAction('payOut')
            ->tap(fn () => app(EscrowLedgerService::class)->disbursePayout($shown, 'TRX-OTHER-TAB'))
            ->setActionData(['channel' => 'bank', 'transaction_id' => 'TRX-STALE'])
            ->callMountedAction()
            ->assertNotified('Payout already handled');

        $this->assertSame(WalletTransaction::STATUS_REQUESTED, $next->fresh()->status);
        $this->assertSame(1, WalletTransaction::where('status', WalletTransaction::STATUS_DISBURSED)->count());
        $this->assertSame(1, $this->notesOfKind(SellerAdminNote::KIND_PAYOUT_PAID));
    }

    public function test_a_stale_reject_form_does_not_reject_the_next_payout(): void
    {
        $shown = $this->requestPayout(1000.00);
        $next = $this->requestPayout(500.00);

        Livewire::test(SellerDecisionActionsHost::class, ['profile' => $this->profile])
            ->mountAction('rejectPayout')
            ->tap(fn () => app(EscrowLedgerService::class)->rejectPayout($shown, 'Other tab'))
            ->setActionData(['reason' => 'Stale'])
            ->callMountedAction()
            ->assertNotified('Payout already handled');

        $this->assertSame(WalletTransaction::STATUS_REQUESTED, $next->fresh()->status);
        $this->assertSame(1, $this->notesOfKind(SellerAdminNote::KIND_PAYOUT_REJECTED));
    }

    public function test_reject_payout_twice_rejects_once(): void
    {
        $payout = $this->requestPayout(1000.00);

        Livewire::test(SellerDecisionActionsHost::class, ['profile' => $this->profile])
            ->callAction('rejectPayout', ['reason' => 'Wrong account'])
            ->assertActionHidden('rejectPayout');

        $this->assertSame(WalletTransaction::STATUS_REJECTED, $payout->fresh()->status);
        $this->assertSame(1, WalletTransaction::where('transaction_type', WalletTransaction::TYPE_PAYOUT_REVERSAL)->count());
        $this->assertSame(1, $this->notesOfKind(SellerAdminNote::KIND_PAYOUT_REJECTED));
    }

    public function test_payout_table_actions_still_work_on_the_wallet_list(): void
    {
        $payout = $this->requestPayout(1000.00);

        Livewire::test(ListWalletTransactions::class)
            ->callAction(TestAction::make('disburse')->table($payout), ['transaction_id' => 'TRX-DEC-4'])
            ->assertHasNoActionErrors();

        $this->assertSame(WalletTransaction::STATUS_DISBURSED, $payout->fresh()->status);
    }

    public function test_add_note_appends_a_note_authored_by_the_admin(): void
    {
        Livewire::test(SellerDecisionActionsHost::class, ['profile' => $this->profile])
            ->callAction('addNote', ['body' => 'Called the owner, promised payment Friday.'])
            ->assertNotified('Note added');

        $note = SellerAdminNote::where('seller_id', $this->seller->id)->sole();
        $this->assertSame(SellerAdminNote::KIND_NOTE, $note->kind);
        $this->assertSame('Called the owner, promised payment Friday.', $note->body);
        $this->assertSame($this->admin->id, $note->author_id);
    }

    public function test_add_note_requires_a_body(): void
    {
        Livewire::test(SellerDecisionActionsHost::class, ['profile' => $this->profile])
            ->callAction('addNote', ['body' => ''])
            ->assertHasActionErrors(['body' => ['required']]);

        $this->assertSame(0, SellerAdminNote::count());
    }
}

/**
 * A minimal page that mounts the shared actions on a seller profile, standing in for the details page.
 */
class SellerDecisionActionsHost extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public SellerProfile $profile;

    public function payOutAction(): Action
    {
        return SellerDecisionActions::payOut()->record($this->profile);
    }

    public function rejectPayoutAction(): Action
    {
        return SellerDecisionActions::rejectPayout()->record($this->profile);
    }

    public function addNoteAction(): Action
    {
        return SellerDecisionActions::addNote()->record($this->profile);
    }

    public function render(): string
    {
        return '<div></div>';
    }
}
