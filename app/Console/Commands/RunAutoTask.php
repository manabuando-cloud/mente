<?php

namespace App\Console\Commands;

use App\Jobs\RunDriveTask;
use App\Services\HealthCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** 毎日の自動処理を1つ実行し、結果を「Drive連携」画面に残す（画面の「今すぐ実行」と同じ場所に表示される） */
class RunAutoTask extends Command
{
    protected $signature = 'navi:auto {task : sync-machines / ingest / ingest-vendor / link-reports など}';

    protected $description = '自動処理を1つ実行し、結果を「Drive連携」画面に記録する';

    public function handle(): int
    {
        $task = $this->argument('task');
        if (! isset(RunDriveTask::COMMANDS[$task])) {
            $this->error('指定できるのは次のどれかです: '.implode(', ', array_keys(RunDriveTask::COMMANDS)));

            return self::INVALID;
        }
        Cache::forever(HealthCheck::CACHE_AUTO_RAN, now()->toIso8601String());

        try {
            $state = (new RunDriveTask($task))->handle();
        } catch (Throwable $e) {
            report($e);
            $this->error("失敗: {$e->getMessage()}");

            return self::FAILURE;
        }
        $this->line($state['output']);

        return $state['status'] === 'done' ? self::SUCCESS : self::FAILURE;
    }
}
