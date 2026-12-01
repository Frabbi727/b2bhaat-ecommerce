<?php

declare(strict_types=1);

namespace Tests\Feature\Sellers;

use App\Filament\Admin\Support\SellerDecisionActions;
use App\Jobs\SendSmsJob;
use App\Models\Role;
use App\Models\SellerAdminNote;
use App\Models\SellerInvoice;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\Sellers\SellerPaymentReminder;
use Database\Seeders\AccountingChartOfAccountsSeeder;
use Database\Seeders\SmsTemplateSeeder;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Component;
use Livewire\Livewire;
use Tests\TestCase;

class SellerPaymentReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private SellerProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccountingChartOfAccountsSeeder::class);
        $this->seed(SmsTemplateSeeder::class);
        Queue::fake();

        $this->admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id,
            'is_active' => true,
        ]);
        $this->seller = User::factory()->create([
            'role_id' => Role::firstOrCreate(['slug' => 'seller'], ['name' => 'Seller'])->id,
            'is_active' => true,
            'phone' => '01712345678',
        ]);
        $this->profile = SellerProfile::create([
            'user_id' => $this->seller->id,
            'store_name' => 'Reminder Store',
            'store_slug' => 'reminder-store',
            'monetization_status' => 'active',
            'is_approved' => true,
        ]);
    }

    private function createUnpaidBill(float $amount = 499.00, string $due = '2026-12-10'): SellerInvoice
    {
        return SellerInvoice::create([
            'invoice_number' => 'SINV-REM-'.uniqid(),
            'seller_id' => $this->seller->id,
            'invoice_type' => SellerInvoice::TYPE_SUBSCRIPTION_FEE,
            'subtotal' => $amount,
            'total_amount' => $amount,
            'status' => SellerInvoice::STATUS_UNPAID,
            'due_date' => $due,
        ]);
    }

    private function createBill(string $status, float $amount, string $due): SellerInvoice
    {
        $bill = $this->createUnpaidBill($amount, $due);
        $bill->forceFill(['status' => $status])->save();

        return $bill;
    }

    private function service(): SellerPaymentReminder
    {
        return app(SellerPaymentReminder::class);
    }

    public function test_it_sends_the_edited_message_and_writes_a_note(): void
    {
        $this->createUnpaidBill();

        $this->service()->send($this->seller, 'Please pay today.', $this->admin);

        Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job): bool => $job->message === 'Please pay today.'
            && $job->purpose === 'seller_payment_reminder'
            && str_ends_with($job->phone, '1712345678'));

        $note = SellerAdminNote::where('seller_id', $this->seller->id)->sole();
        $this->assertSame(SellerAdminNote::KIND_SMS_REMINDER, $note->kind);
        $this->assertSame('Reminder SMS sent: ৳499.00', $note->body);
        $this->assertSame($this->admin->id, $note->author_id);
    }

    public function test_it_refuses_a_second_reminder_within_24_hours(): void
    {
        $this->createUnpaidBill();
        $this->service()->send($this->seller, 'First.', $this->admin);

        $this->assertFalse($this->service()->canSend($this->seller));

        try {
            $this->service()->send($this->seller, 'Second.', $this->admin);
            $this->fail('Expected a DomainException.');
        } catch (DomainException) {
            Queue::assertPushed(SendSmsJob::class, 1);
            $this->assertSame(1, SellerAdminNote::count());
        }
    }

    public function test_it_allows_a_reminder_again_after_24_hours(): void
    {
        $this->createUnpaidBill();
        $this->service()->send($this->seller, 'First.', $this->admin);

        $this->travel(25)->hours();

        $this->assertTrue($this->service()->canSend($this->seller));
    }

    public function test_it_refuses_when_nothing_is_owed(): void
    {
        $this->assertFalse($this->service()->canSend($this->seller));

        $this->expectException(DomainException::class);

        try {
            $this->service()->send($this->seller, 'Pay up.', $this->admin);
        } finally {
            Queue::assertNotPushed(SendSmsJob::class);
        }
    }

    public function test_it_refuses_when_the_seller_has_no_phone(): void
    {
        $this->createUnpaidBill();
        $this->seller->forceFill(['phone' => null])->save();

        $this->assertFalse($this->service()->canSend($this->seller->fresh()));

        $this->expectException(DomainException::class);

        try {
            $this->service()->send($this->seller->fresh(), 'Pay up.', $this->admin);
        } finally {
            Queue::assertNotPushed(SendSmsJob::class);
        }
    }

    public function test_preview_fills_amount_and_billing_link(): void
    {
        $this->createUnpaidBill(499.00, '2026-12-10');

        $preview = $this->service()->preview($this->seller);

        $this->assertStringContainsString('Reminder Store', $preview);
        $this->assertStringContainsString('BDT 499.00', $preview);
        $this->assertStringContainsString('10 Dec 2026', $preview);
        $this->assertStringContainsString('/seller/', $preview);
        $this->assertStringNotContainsString('{', $preview);
    }

    public function test_a_bill_waiting_for_a_payment_check_is_not_owed(): void
    {
        $this->createBill(SellerInvoice::STATUS_PENDING_VERIFICATION, 499.00, '2026-12-10');

        $this->assertFalse($this->service()->canSend($this->seller));

        try {
            $this->service()->send($this->seller, 'Pay up.', $this->admin);
            $this->fail('Expected a DomainException.');
        } catch (DomainException) {
            Queue::assertNotPushed(SendSmsJob::class);
        }
    }

    public function test_the_amount_counts_only_the_unpaid_bill_not_the_one_waiting_for_a_check(): void
    {
        $this->createBill(SellerInvoice::STATUS_PENDING_VERIFICATION, 700.00, '2026-12-05');
        $this->createBill(SellerInvoice::STATUS_UNPAID, 300.00, '2026-12-20');

        $preview = $this->service()->preview($this->seller);
        $this->assertStringContainsString('BDT 300.00', $preview);
        $this->assertStringContainsString('20 Dec 2026', $preview);

        $this->service()->send($this->seller, $preview, $this->admin);
        $this->assertSame('Reminder SMS sent: ৳300.00', SellerAdminNote::sole()->body);
    }

    public function test_the_action_sends_the_message_the_admin_edited(): void
    {
        $this->createUnpaidBill();
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(SellerPaymentReminderHost::class, ['profile' => $this->profile])
            ->callAction('sendReminder', ['message' => 'Edited reminder text'])
            ->assertNotified('Reminder sent')
            ->assertActionDisabled('sendReminder');

        Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job): bool => $job->message === 'Edited reminder text');
        $this->assertSame(1, SellerAdminNote::where('kind', SellerAdminNote::KIND_SMS_REMINDER)->count());
    }

    public function test_the_action_is_hidden_when_nothing_is_owed(): void
    {
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(SellerPaymentReminderHost::class, ['profile' => $this->profile])
            ->assertActionHidden('sendReminder');
    }

    public function test_the_action_is_disabled_with_a_reason_when_the_seller_has_no_phone(): void
    {
        $this->createUnpaidBill();
        $this->seller->forceFill(['phone' => null])->save();
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $host = Livewire::test(SellerPaymentReminderHost::class, ['profile' => $this->profile->fresh()])
            ->assertActionVisible('sendReminder')
            ->assertActionDisabled('sendReminder');

        $this->assertSame('No phone number on file', $host->instance()->getAction('sendReminder')->getTooltip());
    }
}

/**
 * A minimal page that mounts the reminder action on a seller profile.
 */
class SellerPaymentReminderHost extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public SellerProfile $profile;

    public function sendReminderAction(): Action
    {
        return SellerDecisionActions::sendReminder()->record($this->profile);
    }

    public function render(): string
    {
        return '<div></div>';
    }
}
