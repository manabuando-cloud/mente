<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** 画面の「今すぐ実行」から Drive 連携コマンドをバックグラウンド実行する */
class RunDriveTask implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const COMMANDS = [
        'sync-machines' => 'navi:sync-drive-machines',
        'ingest' => 'navi:ingest-reports',
        'ingest-vendor' => 'navi:ingest-vendor-reports',
        'link-reports' => 'navi:link-reports',
        'link-quotes' => 'navi:link-quotes',
        'suggest-quotes' => 'navi:suggest-quotes',
    ];

    public int $timeout = 1800;

    /** 実行中に PC が落ちても、この秒数が過ぎればまた受け付ける（重複実行の防止が残り続けないように） */
    public int $uniqueFor = 7200;

    public function __construct(public string $task) {}

    public function uniqueId(): string
    {
        return $this->task;
    }

    /** 画面に出す最後の実行結果。実行中に PC が落ちると「実行中」のまま残るので、長すぎるものは失敗として扱う */
    public static function state(string $task): ?array
    {
        $state = Cache::get("navi.task.{$task}");
        if ($state && in_array($state['status'], ['queued', 'running'], true) && Carbon::parse($state['at'])->lt(now()->subHours(2))) {
            return [...$state, 'status' => 'failed', 'output' => '途中で止まりました（PCの再起動など）。もう一度実行してください'];
        }

        return $state;
    }

    /** @return array{status: string, at: string, output: string} */
    public function handle(): array
    {
        Cache::put("navi.task.{$this->task}", ['status' => 'running', 'at' => now()->toIso8601String()]);
        // 見積候補づくりは Gemini が使えるなら PDF の中身も読む
        $params = $this->task === 'suggest-quotes' && filled(config('navi.gemini.api_key')) ? ['--ai' => true] : [];
        try {
            $exitCode = Artisan::call(self::COMMANDS[$this->task], $params);
        } catch (Throwable $e) {
            // 失敗しても画面が「実行中」のまま残らないよう、結果を記録してから投げ直す
            $this->record('failed', $e->getMessage());

            throw $e;
        }

        return $this->record($exitCode === 0 ? 'done' : 'failed', trim(Artisan::output()));
    }

    private function record(string $status, string $output): array
    {
        $state = ['status' => $status, 'at' => now()->toIso8601String(), 'output' => mb_substr($output, 0, 2000)];
        Cache::forever("navi.task.{$this->task}", $state);

        return $state;
    }
}
