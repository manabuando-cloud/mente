<?php

namespace Tests\Feature;

use App\Jobs\RunDriveTask;
use App\Services\Drive\DriveClient;
use App\Services\HealthCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'navi.drive.use_adc' => true, 'navi.slack.webhook_url' => 'https://hooks.slack.test/x',
            'navi.drive.site_folders' => ['本社' => 'site-honsha'], 'navi.drive.vendor_folder_id' => null,
        ]);
        Http::fake(['hooks.slack.test/*' => Http::response('ok')]);
    }

    private function breakDrive(): void
    {
        $this->mock(DriveClient::class)->shouldReceive('listChildren')->andThrow(new RuntimeException('unauthorized_client'));
    }

    public function test_nightly_result_is_shown_on_drive_screen(): void
    {
        $this->fakeDrive();
        $this->artisan('navi:auto', ['task' => 'ingest'])->expectsOutputToContain('確認待ちに追加: 0件')->assertSuccessful();

        $this->assertSame('done', RunDriveTask::state('ingest')['status']);
        $this->assertSame([], app(HealthCheck::class)->problems());
        $this->artisan('navi:auto', ['task' => 'unknown'])->assertExitCode(2);
    }

    public function test_failure_is_shown_to_admins_and_notified_once_until_recovery(): void
    {
        $this->breakDrive();
        $this->artisan('navi:auto', ['task' => 'ingest'])->expectsOutputToContain('unauthorized_client')->assertFailed();

        $this->actingAs($this->user(admin: true))->get('/')->assertInertia(fn ($p) => $p
            ->where('problems', ['自動処理が失敗しています（作業報告書PDFの取込み）']));
        $this->actingAs($this->user())->get('/')->assertInertia(fn ($p) => $p->where('problems', []));

        $this->artisan('navi:health')->assertFailed();
        $this->artisan('navi:health')->assertFailed(); // 同じ問題は毎日送らない
        Http::assertSentCount(1);
        $this->travel(7)->days();
        Cache::forever(HealthCheck::CACHE_AUTO_RAN, now()->toIso8601String());
        $this->artisan('navi:health')->assertFailed();
        Http::assertSentCount(2);

        $this->fakeDrive();
        $this->artisan('navi:auto', ['task' => 'ingest'])->assertSuccessful();
        $this->artisan('navi:health')->assertSuccessful();
        $this->artisan('navi:health')->assertSuccessful();
        Http::assertSentCount(3); // 復旧の通知は1回だけ
        Http::assertSent(fn ($r) => str_contains($r['text'], '正常に戻りました'));
    }

    public function test_no_warning_before_drive_is_configured(): void
    {
        config(['navi.drive.use_adc' => false, 'navi.drive.credentials' => '/nonexistent.json']);
        $this->breakDrive();
        $this->artisan('navi:auto', ['task' => 'ingest'])->assertFailed();
        $this->artisan('navi:health')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_detects_stopped_schedule_and_backup(): void
    {
        Cache::forever(HealthCheck::CACHE_AUTO_RAN, now()->toIso8601String());
        Cache::forever(HealthCheck::CACHE_BACKUP_OK, now()->toIso8601String());
        $this->travel(1)->days();
        $this->assertSame([], app(HealthCheck::class)->problems());
        $this->travel(2)->days();
        $this->assertSame(['stale', 'backup'], array_keys(app(HealthCheck::class)->problems()));
    }

    public function test_interrupted_task_does_not_stay_running(): void
    {
        Cache::forever('navi.task.link-quotes', ['status' => 'running', 'at' => now()->toIso8601String()]);
        $this->assertSame('running', RunDriveTask::state('link-quotes')['status']);
        $this->travel(3)->hours();
        $this->assertSame('failed', RunDriveTask::state('link-quotes')['status']);
    }
}
