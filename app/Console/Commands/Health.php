<?php

namespace App\Console\Commands;

use App\Services\HealthCheck;
use App\Services\SlackNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * 自動処理・バックアップの異常を Slack に知らせる（毎日、夜間の処理が終わったあとに実行）。
 * 同じ問題が続いている間は毎日送らず、内容が変わったときと1週間ごとに送る。直ったら1回だけ知らせる。
 */
class Health extends Command
{
    private const CACHE_NOTIFIED = 'navi.health.notified';

    protected $signature = 'navi:health';

    protected $description = '夜間の自動処理とバックアップの状態を確認し、問題があれば Slack に知らせる';

    public function handle(HealthCheck $health, SlackNotifier $slack): int
    {
        $problems = $health->problems();
        $last = Cache::get(self::CACHE_NOTIFIED);

        if (! $problems) {
            $this->info('問題はありません');
            if ($last && $slack->send('✅ 設備トラブルナビの自動処理は正常に戻りました')) {
                Cache::forget(self::CACHE_NOTIFIED);
            }

            return self::SUCCESS;
        }

        foreach ($problems as $p) {
            $this->warn($p);
        }
        $keys = array_keys($problems);
        if (! $last || $last['keys'] !== $keys || Carbon::parse($last['at'])->lt(now()->subDays(7)->addHour())) {
            $text = implode("\n", ['*⚠ 設備トラブルナビの自動処理に問題があります*', ...array_map(fn ($p) => "• {$p}", array_values($problems)), '<'.route('drive.index').'|Drive連携を開く>']);
            if ($slack->send($text)) {
                Cache::forever(self::CACHE_NOTIFIED, ['keys' => $keys, 'at' => now()->toIso8601String()]);
            }
        }

        return self::FAILURE;
    }
}
