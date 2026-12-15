<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendSmsJob;
use App\Services\Support\NeedsAttentionService;
use Carbon\CarbonInterval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Needs Attention, system health: a silent scheduler, a stalled queue, and failed jobs an admin can retry or forget.
 */
class NeedsAttentionSystemTest extends TestCase
{
    use RefreshDatabase;

    private function service(): NeedsAttentionService
    {
        return app(NeedsAttentionService::class);
    }

    private function insertFailedJob(string $purpose, string $connection = 'database'): string
    {
        $job = new SendSmsJob('01711000000', 'Hello', $purpose);
        $uuid = (string) Str::uuid();

        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => $connection,
            'queue' => 'default',
            'payload' => json_encode([
                'uuid' => $uuid,
                'displayName' => SendSmsJob::class,
                'job' => 'Illuminate\Queue\CallQueuedHandler@call',
                'maxTries' => 3,
                'data' => ['commandName' => SendSmsJob::class, 'command' => serialize($job)],
            ]),
            'exception' => "RuntimeException: gateway down in /app/Foo.php:10\nStack trace:\n#0 ...",
            'failed_at' => now(),
        ]);

        return $uuid;
    }

    public function test_scheduler_silent_when_heartbeat_old(): void
    {
        Cache::put(NeedsAttentionService::HEARTBEAT_KEY, now()->subMinutes(11)->toIso8601String());
        $silent = $this->service()->schedulerSilentFor();
        $this->assertInstanceOf(CarbonInterval::class, $silent);

        Cache::put(NeedsAttentionService::HEARTBEAT_KEY, now()->subMinutes(2)->toIso8601String());
        $this->assertNull($this->service()->schedulerSilentFor());
    }

    public function test_scheduler_with_no_heartbeat_counts_as_never_run(): void
    {
        Cache::forget(NeedsAttentionService::HEARTBEAT_KEY);

        $this->assertSame(999, (int) $this->service()->schedulerSilentFor()->totalDays);
    }

    public function test_queue_stalled_when_oldest_job_old(): void
    {
        $this->assertNull($this->service()->oldestQueuedJobAge());

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->timestamp, 'created_at' => now()->subMinutes(2)->timestamp]);
        $this->assertNull($this->service()->oldestQueuedJobAge());

        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->timestamp, 'created_at' => now()->subMinutes(11)->timestamp]);
        $this->assertInstanceOf(CarbonInterval::class, $this->service()->oldestQueuedJobAge());
    }

    public function test_failed_otp_sms_is_not_retryable(): void
    {
        $otp = $this->insertFailedJob('otp_login');
        $normal = $this->insertFailedJob('order_status_update');

        $jobs = $this->service()->failedJobs()->keyBy('uuid');

        $this->assertFalse($jobs[$otp]['retryable']);
        $this->assertTrue($jobs[$normal]['retryable']);
        $this->assertSame(SendSmsJob::class, $jobs[$normal]['job']);
        $this->assertSame('RuntimeException: gateway down in /app/Foo.php:10', $jobs[$normal]['error']);
    }

    public function test_failed_job_with_uninitialized_purpose_is_listed_not_retryable(): void
    {
        $uuid = $this->insertFailedJob('order_status_update');
        $row = DB::table('failed_jobs')->where('uuid', $uuid)->first();
        $payload = json_decode($row->payload, true);
        $command = $payload['data']['command'];
        $stripped = preg_replace('/s:7:"purpose";s:\d+:"[^"]*";/', '', $command, 1, $count);
        $this->assertSame(1, $count);
        $stripped = preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+)(:\{)/', fn (array $m): string => $m[1].((int) $m[2] - 1).$m[3], $stripped);
        $payload['data']['command'] = $stripped;
        DB::table('failed_jobs')->where('uuid', $uuid)->update(['payload' => json_encode($payload)]);

        $jobs = $this->service()->failedJobs()->keyBy('uuid');

        $this->assertFalse($jobs[$uuid]['retryable']);
    }

    public function test_retry_refuses_otp_job(): void
    {
        $uuid = $this->insertFailedJob('otp_login');

        try {
            $this->service()->retryFailedJob($uuid);
            $this->fail('An OTP job must not be retried.');
        } catch (\DomainException) {
            $this->assertDatabaseHas('failed_jobs', ['uuid' => $uuid]);
            $this->assertSame(0, DB::table('jobs')->count());
        }
    }

    public function test_retry_unknown_uuid_throws(): void
    {
        $this->expectException(\DomainException::class);

        $this->service()->retryFailedJob((string) Str::uuid());
    }

    public function test_retry_pushes_normal_job_back(): void
    {
        config(['queue.default' => 'database']);
        $uuid = $this->insertFailedJob('order_status_update');

        $this->service()->retryFailedJob($uuid);

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_forget_removes_failed_job(): void
    {
        $uuid = $this->insertFailedJob('otp_login');

        $this->service()->forgetFailedJob($uuid);

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
    }

    public function test_corrupt_failed_job_payload_is_listed_not_retryable(): void
    {
        $garbage = (string) Str::uuid();
        DB::table('failed_jobs')->insert(['uuid' => $garbage, 'connection' => 'database', 'queue' => 'default', 'payload' => 'not json', 'exception' => 'Boom', 'failed_at' => now()]);

        $badCommand = (string) Str::uuid();
        DB::table('failed_jobs')->insert(['uuid' => $badCommand, 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode(['displayName' => SendSmsJob::class, 'data' => ['command' => 'O:7:"Gone\Job":0:{}']]), 'exception' => 'Boom', 'failed_at' => now()]);

        $jobs = $this->service()->failedJobs()->keyBy('uuid');

        $this->assertCount(2, $jobs);
        $this->assertFalse($jobs[$garbage]['retryable']);
        $this->assertFalse($jobs[$badCommand]['retryable']);
    }
}
