<?php

namespace App\Services;

use App\Models\CheckResult;
use App\Models\TroubleCase;
use App\Support\CaseText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** 予防保全の効果を見るための集計。停止日数・費用は未入力が多いので、必ず入力率と一緒に出す */
class MaintenanceEffect
{
    public function build(): array
    {
        $thisMonth = CarbonImmutable::now('Asia/Tokyo')->startOfMonth()->shiftTimezone(config('app.timezone'));
        $start = $thisMonth->subMonths(11);
        $cases = TroubleCase::published()->whereDate('date', '>=', $start->subYear()->format('Y-m-d'))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'quote_only'))->get();
        [$inspections, $failures] = $cases->partition(fn ($c) => CaseText::isInspection($c));
        $found = CheckResult::with('check:id,checked_at')->where('ok', false)->whereHas('check', fn ($q) => $q->where('checked_at', '>=', $start))->get();

        $key = fn ($d) => $d->format('Y-m');
        $failuresBy = $failures->groupBy(fn ($c) => $key($c->date));
        $inspectionsBy = $inspections->countBy(fn ($c) => $key($c->date));
        $foundBy = $found->countBy(fn ($r) => $key($r->check->checked_at));

        return [
            'months' => collect(range(0, 11))->map(fn ($n) => $start->addMonths($n))->map(fn ($m) => [
                'month' => $key($m),
                'inspections' => $inspectionsBy[$key($m)] ?? 0,
                'found' => $foundBy[$key($m)] ?? 0,
                ...self::sum($failuresBy->get($key($m), collect())),
            ])->all(),
            'current' => self::sum($failures->filter(fn ($c) => $c->date->gte($start))),
            'previous' => self::sum($failures->filter(fn ($c) => $c->date->lt($start))),
            'found' => $found->count(),
        ];
    }

    /** @return Collection<int, TroubleCase> 停止日数が入っていない最近の故障（覚えているうちに入れてもらう） */
    public function missingDowntime(): Collection
    {
        return TroubleCase::published()->with('machine')->whereNull('days')->where('date', '>=', now()->subDays(120)->format('Y-m-d'))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'quote_only'))
            ->orderByDesc('date')->limit(60)->get()->reject(fn ($c) => CaseText::isInspection($c))->take(20)->values();
    }

    /** @param  Collection<int, TroubleCase>  $cases */
    private static function sum(Collection $cases): array
    {
        return [
            'failures' => $cases->count(),
            'days' => round((float) $cases->sum('days'), 2), 'days_filled' => $cases->whereNotNull('days')->count(),
            'cost' => (int) $cases->sum('cost'), 'cost_filled' => $cases->whereNotNull('cost')->count(),
        ];
    }
}
