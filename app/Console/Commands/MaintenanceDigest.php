<?php

namespace App\Console\Commands;

use App\Services\CheckMonitor;
use App\Services\MaintenancePlanner;
use App\Services\SlackNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/** 点検の期限とやり残しを Slack に知らせる（毎週月曜の朝）。人が登録した予定と期日だけを対象にし、知らせることが無ければ送らない */
class MaintenanceDigest extends Command
{
    private const MAX_LINES = 10;

    protected $signature = 'navi:maintenance-digest {--dry-run : 送らずに内容だけ表示する}';

    protected $description = '点検の期限切れ・期限間近と、期日を過ぎたやり残しを Slack に知らせる';

    public function handle(MaintenancePlanner $planner, CheckMonitor $checks, SlackNotifier $slack): int
    {
        $schedule = $planner->schedule();
        $line = fn ($s) => "• {$s['machine']}".($s['site'] ? "（{$s['site']}）" : '')." {$s['title']}：{$s['due_on']}".($s['arrangement'] === 'spot' ? ' ※都度依頼・要手配' : '').($s['booking_missed'] ? " ※予定日 {$s['booked_on']} を過ぎて記録なし" : '');
        $sections = [
            '🔴 期限切れ' => $schedule->where('state', 'overdue')->map(fn ($s) => $line($s).'（'.abs($s['days_left']).'日超過）'),
            '🟡 '.MaintenancePlanner::SOON_DAYS.'日以内' => $schedule->where('state', 'soon')->map(fn ($s) => $line($s)."（あと{$s['days_left']}日）"),
            '📄 保守契約の更新時期' => $schedule->where('contract_ending', true)->map(fn ($s) => "• {$s['machine']}：{$s['contract_until']} まで"),
            '📋 日常点検が止まっている' => $checks->machines()->whereIn('state', ['stopped', 'never'])->map(fn ($m) => "• {$m['machine']}".($m['days'] !== null ? "：{$m['days']}日前が最後" : '：まだ1回もなし')),
            '📌 期日を過ぎたやり残し' => $planner->followUps()->where('overdue', true)->map(fn ($f) => "• {$f['machine']} ".mb_strimwidth($f['text'], 0, 80, '…')."：{$f['due_on']}"),
        ];
        $sections = array_filter($sections, fn (Collection $l) => $l->isNotEmpty());
        if (! $sections) {
            $this->info('知らせることはありません');

            return self::SUCCESS;
        }

        $text = "*🛠 今週の予防保全*\n".collect($sections)->map(fn (Collection $lines, $title) => "*{$title}（{$lines->count()}件）*\n".$lines->take(self::MAX_LINES)->implode("\n")
            .($lines->count() > self::MAX_LINES ? "\nほか ".($lines->count() - self::MAX_LINES).'件' : ''))->implode("\n").
            "\n<".route('maintenance.index').'|予防保全を開く>';
        $this->line($text);
        if (! $this->option('dry-run')) {
            $slack->send($text);
        }

        return self::SUCCESS;
    }
}
