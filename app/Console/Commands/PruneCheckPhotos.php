<?php

namespace App\Console\Commands;

use App\Models\Check;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** 日常点検の写真は毎日増えるので、古いものを消す。異常があった点検の写真は残す */
class PruneCheckPhotos extends Command
{
    private const KEEP_DAYS = 90;

    protected $signature = 'navi:prune-check-photos';

    protected $description = '90日より前の日常点検の写真を消す（異常があった点検の写真は残す）';

    public function handle(): int
    {
        $n = 0;
        Check::whereNotNull('photo_path')->where('checked_at', '<', now()->subDays(self::KEEP_DAYS))
            ->whereDoesntHave('results', fn ($q) => $q->where('ok', false))
            ->chunkById(200, function ($checks) use (&$n) {
                foreach ($checks as $c) {
                    Storage::disk(config('navi.photos_disk'))->delete($c->photo_path);
                    $c->update(['photo_path' => null]);
                    $n++;
                }
            });
        $this->info("日常点検の写真を{$n}枚消しました");

        return self::SUCCESS;
    }
}
