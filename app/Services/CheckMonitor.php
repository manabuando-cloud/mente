<?php

namespace App\Services;

use App\Models\Check;
use App\Models\CheckItem;
use App\Models\Machine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** 日常点検の実施状況と、形だけの点検になっていないかの手がかり */
class CheckMonitor
{
    /** 間隔に加えてこの日数まで空くのは休日とみなす */
    private const HOLIDAY_GRACE_DAYS = 4;

    /** 1項目をこれより短い時間で終えていたら、見ていない可能性がある */
    private const MIN_SECONDS_PER_ITEM = 4;

    /** 読み取った数値がこの回数続けて全く同じなら、読まずに書いている可能性がある */
    private const SAME_VALUE_TIMES = 5;

    /** @return Collection<int, array> 日常点検の対象の機械。やっていないものから */
    public function machines(): Collection
    {
        $last = Check::with('results')->whereIn('id', Check::selectRaw('max(id)')->groupBy('machine_id'))->get()->keyBy('machine_id');
        $month = Check::where('checked_at', '>=', now()->subDays(30))->selectRaw('machine_id, count(*) as n')->groupBy('machine_id')->pluck('n', 'machine_id');
        $today = CarbonImmutable::now('Asia/Tokyo')->startOfDay();

        return Machine::whereNotNull('check_interval_days')->orderBy('site')->orderBy('model')->orderBy('id')->get()->map(function (Machine $m) use ($last, $month, $today) {
            $c = $last->get($m->id);
            $days = $c ? (int) $c->checked_at->toImmutable()->setTimezone('Asia/Tokyo')->startOfDay()->diffInDays($today) : null;

            return [
                'machine_id' => $m->id, 'machine' => $m->displayName(), 'site' => $m->site, 'interval_days' => $m->check_interval_days,
                'last_at' => $c?->checked_at->toIso8601String(), 'inspector' => $c?->inspector, 'days' => $days,
                'last_ng' => $c?->results->where('ok', false)->count() ?? 0,
                'month_count' => (int) ($month[$m->id] ?? 0),
                'state' => match (true) {
                    $days === null => 'never',
                    $days > $m->check_interval_days + self::HOLIDAY_GRACE_DAYS => 'stopped',
                    $days >= $m->check_interval_days => 'due',
                    default => 'done',
                },
            ];
        })->sortBy(fn ($m) => array_search($m['state'], ['stopped', 'never', 'due', 'done']))->values();
    }

    /**
     * 掲示画面用: 対象の機械 × 直近の日の一覧。
     *
     * @return array{days: list<array>, machines: list<array>}
     */
    public function board(int $days = 10): array
    {
        $today = CarbonImmutable::now('Asia/Tokyo')->startOfDay();
        $dates = collect(range($days - 1, 0))->map(fn ($n) => $today->subDays($n));
        $checks = Check::with('results')->where('checked_at', '>=', $dates->first()->setTimezone(config('app.timezone')))->orderBy('checked_at')->get()
            ->groupBy(fn ($c) => $c->machine_id.'|'.$c->checked_at->toImmutable()->setTimezone('Asia/Tokyo')->format('Y-m-d'));

        return [
            'days' => $dates->map(fn ($d) => ['date' => $d->format('Y-m-d'), 'label' => $d->format('n/j'), 'weekday' => $d->locale('ja')->isoFormat('dd'), 'weekend' => $d->isWeekend()])->all(),
            'machines' => $this->machines()->sortBy([['site', 'asc'], ['machine', 'asc']])->values()->map(fn ($m) => [
                ...$m,
                'cells' => $dates->map(function ($d) use ($checks, $m) {
                    $day = $checks->get($m['machine_id'].'|'.$d->format('Y-m-d'));

                    return $day ? ['ng' => $day->sum(fn ($c) => $c->results->where('ok', false)->count()), 'inspector' => $day->last()->inspector] : null;
                })->all(),
            ])->all(),
        ];
    }

    /**
     * 形だけになっていないかの手がかり。人を責めるためではなく、項目や手順を見直すために管理者にだけ見せる。
     *
     * @return list<string>
     */
    public function doubts(Check $check): array
    {
        $doubts = [];
        if ($check->seconds !== null && $check->seconds < $check->results->count() * self::MIN_SECONDS_PER_ITEM) {
            $doubts[] = "{$check->results->count()}項目を{$check->seconds}秒で入力";
        }
        if (! $check->via_qr) {
            $doubts[] = '機械のQRコードを読まずに入力';
        }

        return $doubts;
    }

    /** @param  Collection<int, float>  $values  新しい順 */
    public function isStuck(Collection $values): bool
    {
        $recent = $values->take(self::SAME_VALUE_TIMES);

        return $recent->count() === self::SAME_VALUE_TIMES && $recent->unique()->count() === 1;
    }

    /** その日に写真を撮ってもらう項目。毎日変わるので、昨日の写真の使い回しができない */
    public function photoItem(Collection $items, string $machineId): ?CheckItem
    {
        $day = (int) CarbonImmutable::now('Asia/Tokyo')->format('z') + CarbonImmutable::now('Asia/Tokyo')->year;

        return $items->isEmpty() ? null : $items->values()[($day + crc32($machineId)) % $items->count()];
    }

    /** 機械に貼るQRコードに入れる合言葉。画面のURLを直接開いたときと区別する */
    public static function qrToken(string $machineId): string
    {
        return substr(hash_hmac('sha256', "check:{$machineId}", config('app.key')), 0, 16);
    }
}
