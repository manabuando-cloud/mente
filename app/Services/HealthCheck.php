<?php

namespace App\Services;

use App\Jobs\RunDriveTask;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * 夜間の自動処理とバックアップがうまくいっているかを調べる。
 * 管理者の画面上部の警告と、navi:health（Slack への通知）で使う。
 */
class HealthCheck
{
    /** 最後に自動処理を始めた時刻 */
    public const CACHE_AUTO_RAN = 'navi.auto.ran_at';

    /** 最後にバックアップが成功した時刻 */
    public const CACHE_BACKUP_OK = 'navi.backup.ok_at';

    /** 毎日の処理がこの時間動いていなければ止まっているとみなす（1日分の抜けは PC の再起動などであり得る） */
    private const STALE_HOURS = 50;

    /** 毎日自動で動く処理 */
    public const AUTO_TASKS = [
        'sync-machines' => '機種マスタの補完',
        'ingest' => '作業報告書PDFの取込み',
        'ingest-vendor' => '業者別フォルダの取込み',
        'link-reports' => '報告書PDFの自動リンク',
    ];

    /** @return array<string, string> 問題の種類 => 説明 */
    public function problems(): array
    {
        $problems = [];
        if ($this->driveConfigured()) {
            $failed = array_filter(self::AUTO_TASKS, fn ($key) => (RunDriveTask::state($key)['status'] ?? null) === 'failed', ARRAY_FILTER_USE_KEY);
            if ($failed) {
                $problems['tasks:'.implode(',', array_keys($failed))] = '自動処理が失敗しています（'.implode('、', $failed).'）';
            }
            if ($this->isStale(self::CACHE_AUTO_RAN)) {
                $problems['stale'] = '夜間の自動処理が'.$this->date(self::CACHE_AUTO_RAN).'から動いていません';
            }
        }
        if ($this->isStale(self::CACHE_BACKUP_OK)) {
            $problems['backup'] = 'バックアップが'.$this->date(self::CACHE_BACKUP_OK).'から成功していません';
        }

        return $problems;
    }

    private function driveConfigured(): bool
    {
        $path = config('navi.drive.credentials');

        return (bool) config('navi.drive.use_adc') || ($path && is_file($path));
    }

    /** 一度も記録が無いときは（使い始め・この機能を入れた直後なので）問題にしない */
    private function isStale(string $key): bool
    {
        $at = Cache::get($key);

        return $at && Carbon::parse($at)->lt(now()->subHours(self::STALE_HOURS));
    }

    private function date(string $key): string
    {
        return Carbon::parse(Cache::get($key))->setTimezone('Asia/Tokyo')->format('n月j日');
    }
}
