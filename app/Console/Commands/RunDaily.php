<?php

namespace App\Console\Commands;

use App\Jobs\RunDriveTask;
use App\Services\HealthCheck;
use Illuminate\Console\Command;

/**
 * 毎日の自動処理をまとめて実行する。
 * Docker（compose）では scheduler コンテナが routes/console.php の時刻どおりに個別に実行する。
 * Cloud Run ではスケジューラ用の常駐プロセスを置かず、Cloud Scheduler が1日1回この
 * コマンドを Cloud Run ジョブとして起動する。
 */
class RunDaily extends Command
{
    protected $signature = 'navi:daily';

    protected $description = '毎日の自動処理（報告書の取込み・業者別フォルダ・報告書の自動リンク）をまとめて実行する';

    public function handle(): int
    {
        $failed = 0;
        foreach (HealthCheck::AUTO_TASKS as $task => $label) {
            $this->info("▶ {$label}（".RunDriveTask::COMMANDS[$task].'）');
            // 1つ失敗しても残りは続ける（例: Drive の一時的なエラー）
            if ($this->call('navi:auto', ['task' => $task]) !== self::SUCCESS) {
                $failed++;
            }
        }
        $this->call('navi:health');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
