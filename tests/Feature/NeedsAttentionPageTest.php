<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Admin\Pages\NeedsAttention;
use App\Jobs\SendSmsJob;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\User;
use App\Services\Support\NeedsAttentionService;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\SystemLookupSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Support\MixedOrderFixture;
use Tests\TestCase;

class NeedsAttentionPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SystemLookupSeeder::class);
        $this->seed(DemoCatalogSeeder::class);
        Queue::fake();
        Cache::flush();
        Cache::put(NeedsAttentionService::HEARTBEAT_KEY, now()->toIso8601String());
    }

    private function actAsAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@b2bhaat.com')->firstOrFail());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function mismatchedOrder(): Order
    {
        $order = MixedOrderFixture::create('cod', 'unpaid');
        $order->update(['order_status_id' => OrderStatus::where('slug', 'completed')->value('id')]);

        return $order;
    }

    private function insertFailedJob(string $purpose): string
    {
        $uuid = (string) Str::uuid();

        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode([
                'uuid' => $uuid,
                'displayName' => SendSmsJob::class,
                'job' => 'Illuminate\Queue\CallQueuedHandler@call',
                'data' => ['commandName' => SendSmsJob::class, 'command' => serialize(new SendSmsJob('01711000000', 'Hello', $purpose))],
            ]),
            'exception' => "RuntimeException: gateway down\nStack trace:\n#0 ...",
            'failed_at' => now(),
        ]);

        return $uuid;
    }

    public function test_admin_sees_stuck_order_and_fixes_status(): void
    {
        $order = $this->mismatchedOrder();
        $this->actAsAdmin();

        Livewire::test(NeedsAttention::class)
            ->assertSee($order->order_number)
            ->assertSee('Fix status')
            ->call('fixStatus', $order->id)
            ->assertNotified('Order status re-synced')
            ->assertDontSee('Fix status');

        $this->assertNotSame('completed', $order->fresh()->orderStatus->slug);
        $this->assertCount(0, app(NeedsAttentionService::class)->stuckItems());
    }

    public function test_non_admin_cannot_open_page(): void
    {
        $this->get('/admin/needs-attention')->assertRedirect();

        $this->actingAs(User::where('email', 'seller@nailsfactory.com')->firstOrFail());
        $this->get('/admin/needs-attention')->assertForbidden();
    }

    public function test_admin_can_open_page(): void
    {
        $this->actAsAdmin();

        $this->get('/admin/needs-attention')->assertOk()->assertSee('Nothing needs attention.');
    }

    public function test_nav_badge_counts_problems(): void
    {
        $this->actAsAdmin();
        $this->assertNull(NeedsAttention::getNavigationBadge());

        $this->mismatchedOrder();
        $this->insertFailedJob('order_update');
        Cache::forget(NeedsAttention::BADGE_CACHE_KEY);

        // one stuck order plus the failed-jobs check
        $this->assertSame('2', NeedsAttention::getNavigationBadge());
        $this->assertSame('danger', NeedsAttention::getNavigationBadgeColor());
    }

    public function test_badge_is_cached_until_an_action_forgets_it(): void
    {
        $this->actAsAdmin();
        $order = $this->mismatchedOrder();

        Cache::put(NeedsAttention::BADGE_CACHE_KEY, 99);
        $this->assertSame('99', NeedsAttention::getNavigationBadge());

        Livewire::test(NeedsAttention::class)->call('fixStatus', $order->id);

        $this->assertFalse(Cache::has(NeedsAttention::BADGE_CACHE_KEY));
        $this->assertNull(NeedsAttention::getNavigationBadge());
    }

    public function test_fix_status_on_missing_order_shows_danger_notification(): void
    {
        $this->actAsAdmin();

        Livewire::test(NeedsAttention::class)
            ->call('fixStatus', 999999)
            ->assertNotified('Status not re-synced');
    }

    public function test_retry_button_hidden_for_otp_job(): void
    {
        $this->actAsAdmin();
        $otp = $this->insertFailedJob('otp_login');

        Livewire::test(NeedsAttention::class)
            ->assertSee('Forget')
            ->assertDontSee('Retry')
            ->call('retryJob', $otp)
            ->assertNotified('Job not retried');

        $this->assertDatabaseHas('failed_jobs', ['uuid' => $otp]);

        $this->insertFailedJob('order_update');
        Livewire::test(NeedsAttention::class)->assertSee('Retry');
    }

    public function test_forget_removes_failed_job(): void
    {
        $this->actAsAdmin();
        $uuid = $this->insertFailedJob('order_update');

        Livewire::test(NeedsAttention::class)->call('forgetJob', $uuid);

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
    }

    public function test_scheduler_never_run_wording(): void
    {
        $this->actAsAdmin();
        Cache::forget(NeedsAttentionService::HEARTBEAT_KEY);

        Livewire::test(NeedsAttention::class)
            ->assertSee('Scheduler has never run: check the cron job on the host.')
            ->assertDontSee('Nothing needs attention.');
    }

    public function test_scheduler_silent_wording(): void
    {
        $this->actAsAdmin();
        Cache::put(NeedsAttentionService::HEARTBEAT_KEY, now()->subMinutes(30)->toIso8601String());

        Livewire::test(NeedsAttention::class)
            ->assertSee("Scheduler hasn't run for 30 minutes: check the cron job on the host.");
    }

    public function test_empty_state(): void
    {
        $this->actAsAdmin();

        Livewire::test(NeedsAttention::class)->assertSee('Nothing needs attention.');
    }
}
