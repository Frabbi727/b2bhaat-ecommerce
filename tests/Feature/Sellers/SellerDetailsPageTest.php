<?php

declare(strict_types=1);

namespace Tests\Feature\Sellers;

use App\DTOs\Accounting\JournalEntryData;
use App\DTOs\Accounting\JournalLineData;
use App\Filament\Admin\Pages\SellerMoneyPage;
use App\Filament\Admin\Resources\SellerProfiles\Pages\EditSellerProfile;
use App\Filament\Admin\Resources\SellerProfiles\Pages\ViewSellerProfile;
use App\Filament\Admin\Resources\SellerProfiles\SellerProfileResource;
use App\Models\Role;
use App\Models\SellerAdminNote;
use App\Models\SellerInvoice;
use App\Models\SellerPlan;
use App\Models\SellerProfile;
use App\Models\SellerSubscription;
use App\Models\SellerSuspensionEvent;
use App\Models\SellerWallet;
use App\Models\User;
use App\Services\Accounting\JournalPostingService;
use App\Services\Accounting\SellerMoneyService;
use App\Services\Escrow\EscrowLedgerService;
use App\Services\Monetization\MonetizationSuspensionService;
use App\Services\Sellers\SellerStatusLine;
use Database\Seeders\AccountingChartOfAccountsSeeder;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The admin seller details page: one approved seller, a status sentence, summary boxes for a date range and a
 * decision panel. Only admins open it.
 */
class SellerDetailsPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private SellerProfile $profile;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccountingChartOfAccountsSeeder::class);

        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'Asia/Dhaka'));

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
            'store_name' => 'Padma Textiles',
            'store_slug' => 'padma-textiles',
            'monetization_status' => 'active',
            'commission_rate_percentage' => 10,
            'is_approved' => true,
            'approved_at' => now()->subMonths(2),
        ]);

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function viewUrl(?SellerProfile $profile = null): string
    {
        return SellerProfileResource::getUrl('view', ['record' => $profile ?? $this->profile]);
    }

    private function commission(string $date, float $amount): void
    {
        app(JournalPostingService::class)->post(new JournalEntryData(
            entryDate: $date,
            financialEvent: 'cod_delivered',
            idempotencyKey: 'details-'.(++$this->sequence),
            description: 'Test commission',
            lines: [
                new JournalLineData(accountSlug: 'courier_cod_receivable', debit: $amount),
                new JournalLineData(accountSlug: 'commission_revenue', credit: $amount, sellerId: $this->seller->id),
            ],
        ));
    }

    public function test_admin_sees_the_page_for_an_approved_seller(): void
    {
        $this->get($this->viewUrl())
            ->assertOk()
            ->assertSee('Padma Textiles')
            ->assertSee('They owe us')
            ->assertSee('We owe them');
    }

    public function test_a_brand_new_seller_shows_all_clear_and_zeroes(): void
    {
        Livewire::test(ViewSellerProfile::class, ['record' => $this->profile->getRouteKey()])
            ->assertSee('All clear. Nothing owed either way.')
            ->assertSee('৳0.00')
            ->assertDontSee('We are owed');
    }

    public function test_status_line_mentions_overdue_bill_and_grace_end(): void
    {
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
            'status' => SellerSubscription::STATUS_GRACE_PERIOD,
            'starts_at' => now()->subDays(40),
            'ends_at' => now()->subDays(6),
            'grace_period_ends_at' => now()->addDays(3),
        ]);
        SellerInvoice::create([
            'invoice_number' => 'SINV-DET-1',
            'seller_id' => $this->seller->id,
            'subscription_id' => $subscription->id,
            'invoice_type' => SellerInvoice::TYPE_SUBSCRIPTION_FEE,
            'subtotal' => 499.00,
            'total_amount' => 499.00,
            'status' => SellerInvoice::STATUS_UNPAID,
            'due_date' => '2026-12-09',
        ]);
        $this->profile->update(['monetization_status' => 'grace_period']);

        Livewire::test(ViewSellerProfile::class, ['record' => $this->profile->getRouteKey()])
            ->assertSee('We are owed ৳499.00. Plan bill overdue 6 days; grace ends 18 Dec.')
            ->assertDontSee('All clear');
    }

    public function test_suspended_seller_with_a_withdrawal_request_puts_suspension_first(): void
    {
        SellerWallet::firstOrCreate(['seller_id' => $this->seller->id], ['available_balance' => 5000, 'escrow_held_balance' => 0]);
        app(EscrowLedgerService::class)->requestPayout($this->seller, 1000.00);
        $this->profile->update(['monetization_status' => 'suspended']);

        $status = SellerStatusLine::for($this->profile->fresh(), app(SellerMoneyService::class)->summary($this->seller->id));

        $this->assertSame('danger', $status['tone']);
        $this->assertSame('This store is suspended.', $status['sentences'][0]);
        $this->assertStringStartsWith('Withdrawal of ৳1,000.00 requested', $status['sentences'][1]);
    }

    public function test_pending_applicant_redirects_to_edit(): void
    {
        $this->profile->update(['is_approved' => false, 'approved_at' => null]);

        $this->get($this->viewUrl())
            ->assertRedirect(EditSellerProfile::getUrl(['record' => $this->profile]));
    }

    public function test_seller_and_customer_get_403(): void
    {
        $this->actingAs($this->seller);
        $this->get($this->viewUrl())->assertForbidden();

        $customer = User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer'])->id,
            'is_active' => true,
        ]);
        $this->actingAs($customer);
        $this->get($this->viewUrl())->assertForbidden();
    }

    public function test_add_note_appears_in_the_panel(): void
    {
        Livewire::test(ViewSellerProfile::class, ['record' => $this->profile->getRouteKey()])
            ->callAction('addNote', ['body' => 'Owner promised to pay on Friday.'])
            ->assertHasNoActionErrors()
            ->assertSee('Owner promised to pay on Friday.');

        $this->assertSame(1, SellerAdminNote::where('seller_id', $this->seller->id)->where('kind', SellerAdminNote::KIND_NOTE)->count());
    }

    public function test_changing_the_range_changes_the_summary_boxes(): void
    {
        $this->commission('2026-11-20', 250.00);
        $this->commission('2026-12-05', 75.00);

        Livewire::test(ViewSellerProfile::class, ['record' => $this->profile->getRouteKey()])
            ->assertSee('৳75.00')
            ->assertDontSee('৳250.00')
            ->set('rangePreset', 'last_month')
            ->assertSee('৳250.00')
            ->assertDontSee('৳75.00');
    }

    public function test_custom_range_ignores_dates_that_are_not_real(): void
    {
        $this->commission('2026-12-05', 75.00);

        Livewire::test(ViewSellerProfile::class, ['record' => $this->profile->getRouteKey()])
            ->set('rangePreset', 'custom')
            ->set('from', 'not-a-date')
            ->set('to', '2026-13-45')
            ->assertOk()
            ->assertSee('৳75.00');
    }

    public function test_change_commission_rate_updates_the_profile(): void
    {
        Livewire::test(ViewSellerProfile::class, ['record' => $this->profile->getRouteKey()])
            ->callAction('changeCommissionRate', ['commission_rate_percentage' => 60])
            ->assertHasActionErrors(['commission_rate_percentage' => ['max']]);

        $this->assertSame('10.00', $this->profile->fresh()->commission_rate_percentage);

        Livewire::test(ViewSellerProfile::class, ['record' => $this->profile->getRouteKey()])
            ->callAction('changeCommissionRate', ['commission_rate_percentage' => 7.5])
            ->assertHasNoActionErrors();

        $this->assertSame('7.50', $this->profile->fresh()->commission_rate_percentage);
    }

    public function test_sellers_list_opens_view_for_approved_and_edit_for_applicants(): void
    {
        $applicant = SellerProfile::create([
            'user_id' => User::factory()->create()->id,
            'store_name' => 'New Applicant',
            'store_slug' => 'new-applicant',
            'is_approved' => false,
        ]);

        $this->get(SellerProfileResource::getUrl('index'))
            ->assertOk()
            ->assertSee('"'.$this->viewUrl().'"', false)
            ->assertSee('"'.SellerProfileResource::getUrl('edit', ['record' => $applicant]).'"', false)
            ->assertDontSee('"'.SellerProfileResource::getUrl('view', ['record' => $applicant]).'"', false)
            ->assertDontSee('/sellers/'.$this->seller->id.'/money', false);
    }

    public function test_old_money_url_redirects_to_money_history_tab(): void
    {
        $tab = ViewSellerProfile::moneyHistoryTabKey();
        $this->assertNotNull($tab);

        $this->get(SellerMoneyPage::getUrl(['seller' => $this->seller->id]))
            ->assertRedirect(SellerProfileResource::getUrl('view', ['record' => $this->profile, 'relation' => $tab]));
    }

    public function test_old_money_url_sends_an_applicant_to_the_profile_form(): void
    {
        $applicantUser = User::factory()->create();
        $applicant = SellerProfile::create([
            'user_id' => $applicantUser->id,
            'store_name' => 'New Applicant',
            'store_slug' => 'new-applicant',
            'is_approved' => false,
        ]);

        $this->get(SellerMoneyPage::getUrl(['seller' => $applicantUser->id]))
            ->assertRedirect(SellerProfileResource::getUrl('edit', ['record' => $applicant]));
    }

    public function test_old_money_url_404s_for_a_non_seller(): void
    {
        $this->get(SellerMoneyPage::getUrl(['seller' => User::factory()->create()->id]))->assertNotFound();
    }

    public function test_edit_page_shows_none_of_the_seller_details_tabs(): void
    {
        $applicant = SellerProfile::create([
            'user_id' => User::factory()->create()->id,
            'store_name' => 'Meghna Applicant',
            'store_slug' => 'meghna-applicant',
            'monetization_status' => 'active',
            'is_approved' => false,
        ]);

        foreach ([$this->profile, $applicant] as $profile) {
            $page = Livewire::test(EditSellerProfile::class, ['record' => $profile->getRouteKey()]);

            $this->assertSame([], $page->instance()->getRelationManagers(), $profile->store_name);
            $page->assertDontSee('Money history')->assertDontSee('Bills &amp; plan', escape: false);
        }
    }

    public function test_a_seller_can_open_none_of_the_tabs(): void
    {
        $this->actingAs($this->seller);

        foreach (SellerProfileResource::getRelations() as $relationManager) {
            $this->assertFalse($relationManager::canViewForRecord($this->profile, ViewSellerProfile::class), $relationManager);
        }
    }

    public function test_suspending_from_the_panel_shows_the_new_state_at_once(): void
    {
        Livewire::test(ViewSellerProfile::class, ['record' => $this->profile->getRouteKey()])
            ->assertActionVisible('suspend')
            ->assertActionHidden('restore')
            ->callAction('suspend', ['reason' => 'Unpaid commission for two months'])
            ->assertHasNoActionErrors()
            ->assertNotified('Seller successfully suspended')
            ->assertDispatched(ViewSellerProfile::UPDATED_EVENT)
            ->assertSee('Suspended')
            ->assertActionHidden('suspend')
            ->assertActionVisible('restore');

        $this->assertSame('suspended', $this->profile->fresh()->monetization_status);
    }

    public function test_a_refused_suspension_shows_the_reason_as_a_warning(): void
    {
        // The seller was suspended elsewhere between the page loading and the admin confirming
        $this->mock(MonetizationSuspensionService::class)
            ->shouldReceive('suspendSeller')
            ->once()
            ->andThrow(new DomainException('This seller is already suspended.'));

        Livewire::test(ViewSellerProfile::class, ['record' => $this->profile->getRouteKey()])
            ->callAction('suspend', ['reason' => 'Suspended from the details page'])
            ->assertHasNoActionErrors()
            ->assertNotified(Notification::make()->title('This seller is already suspended.')->warning());

        $this->assertSame(0, SellerSuspensionEvent::where('seller_id', $this->seller->id)->count());
    }
}
