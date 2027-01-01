<?php

namespace App\Services;

use App\Models\FollowUp;
use App\Models\Machine;
use App\Models\MaintenancePlan;
use App\Models\TroubleCase;
use App\Support\CaseText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * 対応履歴から予防保全に必要なことを読み取る。
 *   - 点検・定期作業の予定と期限（schedule）
 *   - まだ予定を決めていない機械への提案（suggestions）
 *   - 履歴に残った「交換を推奨」「部品待ち」などのやり残し（followUps）
 *   - 故障が続いている機械と、同じ症状の繰り返し（hotspots）
 * 部品の寿命を予測できるほど同じ部品の交換記録は多くないので、予測はしない。
 */
class MaintenancePlanner
{
    /** 期限のこの日数前から「もうすぐ」とする（部品の手配と日程調整にかかる期間） */
    public const SOON_DAYS = 60;

    private const STATE_ORDER = ['overdue', 'soon', 'unknown', 'booked', 'ok'];

    /** この期間に記録が無い機械は、もう使っていない可能性があるので提案しない */
    private const ACTIVE_MONTHS = 24;

    /** 点検の記録が一度も無くても、この件数以上の故障があれば点検を提案する */
    private const MANY_FAILURES = 3;

    /** やり残しとして最初に見せる期間 */
    private const FOLLOW_UP_MONTHS = 24;

    /** 同じ症状とみなす類似度（0〜1）。実データで、無関係なものが混ざらない下限に合わせた */
    private const SAME_SYMPTOM = 0.33;

    private ?Collection $cases = null;

    private ?Collection $byMachine = null;

    private ?Collection $inspections = null;

    private CarbonImmutable $today;

    public function __construct()
    {
        $this->today = CarbonImmutable::now('Asia/Tokyo')->startOfDay()->shiftTimezone(config('app.timezone'));
    }

    /** @return Collection<int, array> 期限切れ → もうすぐ → 実施日が不明 → 予定どおり。それぞれ期限の近い順 */
    public function schedule(): Collection
    {
        $inspections = $this->inspections();

        return MaintenancePlan::with('machine')->where('active', true)->get()->map(function (MaintenancePlan $p) use ($inspections) {
            $history = $p->kind === MaintenancePlan::KIND_INSPECTION ? $inspections->get($p->machine_id, collect()) : collect();
            $case = $history->last()['case'] ?? null;
            $last = $history->last()['date'] ?? null;
            $manual = $p->last_done_on?->toImmutable();
            if ($manual && (! $last || $manual->gt($last))) {
                [$last, $case] = [$manual, null];
            }
            $due = $last?->addMonthsNoOverflow($p->interval_months);
            $days = $due ? (int) $this->today->diffInDays($due, false) : null;
            // 実施した後に残っている予定日は終わったものとして扱う（予定より少し早く済むこともある）
            $booked = $p->booked_on && (! $last || $p->booked_on->toImmutable()->subDays(30)->gt($last)) ? $p->booked_on->toImmutable() : null;
            $contractDays = $p->arrangement === 'contract' && $p->contract_until ? (int) $this->today->diffInDays($p->contract_until, false) : null;

            return [
                'id' => $p->id,
                'machine_id' => $p->machine_id,
                'machine' => $p->machine?->displayName() ?? $p->machine_id,
                'site' => $p->machine?->site,
                'title' => $p->title,
                'kind' => $p->kind,
                'interval_months' => $p->interval_months,
                'note' => $p->note,
                'last_done_on' => $last?->format('Y-m-d'),
                'last_case_id' => $case?->id,
                'last_case_pending' => $case?->review_status === TroubleCase::REVIEW_PENDING,
                'due_on' => $due?->format('Y-m-d'),
                'days_left' => $days,
                'arrangement' => $p->arrangement,
                'contract_until' => $p->contract_until?->format('Y-m-d'),
                'contract_ending' => $contractDays !== null && $contractDays <= self::SOON_DAYS,
                'booked_on' => $booked?->format('Y-m-d'),
                'booking_missed' => (bool) $booked?->lt($this->today),
                'state' => match (true) {
                    (bool) $booked?->gte($this->today) => 'booked',
                    $days === null => 'unknown',
                    $days < 0 => 'overdue',
                    $days <= self::SOON_DAYS => 'soon',
                    default => 'ok',
                },
                'parts' => $this->usualParts($history),
            ];
        })->sortBy([
            fn ($a, $b) => array_search($a['state'], self::STATE_ORDER) <=> array_search($b['state'], self::STATE_ORDER),
            fn ($a, $b) => $a['days_left'] <=> $b['days_left'],
        ])->values();
    }

    /** @return Collection<int, array> 点検の予定を決めていない機械 */
    public function suggestions(): Collection
    {
        $decided = MaintenancePlan::where('kind', MaintenancePlan::KIND_INSPECTION)->pluck('machine_id')->flip();
        $inspections = $this->inspections();
        $since = $this->today->subMonths(self::ACTIVE_MONTHS);
        $recent = $this->cases()->filter(fn ($c) => $c->date->gte($since))->groupBy('machine_id');

        return Machine::whereKey($recent->keys())->get()->map(function (Machine $m) use ($decided, $inspections, $recent) {
            $dates = $inspections->get($m->id, collect())->pluck('date');
            $failures = $recent[$m->id]->reject(fn ($c) => CaseText::isInspection($c) || $c->status === 'quote_only')->count();
            if ($decided->has($m->id) || ($dates->isEmpty() && $failures < self::MANY_FAILURES)) {
                return null;
            }
            $interval = self::guessInterval($dates);

            return [
                'machine_id' => $m->id,
                'machine' => $m->displayName(),
                'site' => $m->site,
                'interval_months' => $interval,
                'inspections' => $dates->count(),
                'last_done_on' => $dates->last()?->format('Y-m-d'),
                'due_on' => $dates->last()?->addMonthsNoOverflow($interval)->format('Y-m-d'),
                'overdue' => $dates->isNotEmpty() && $dates->last()->addMonthsNoOverflow($interval)->lt($this->today),
                'recent_failures' => $failures,
            ];
        })->filter()->sortBy([['overdue', 'desc'], ['recent_failures', 'desc']])->values();
    }

    /** @return Collection<int, array> やり残し。期日を決めたもの → 対応が必要なもの → 様子見、の順 */
    public function followUps(bool $includeOld = false): Collection
    {
        $decided = FollowUp::all()->keyBy('trouble_case_id');
        $since = $this->today->subMonths(self::FOLLOW_UP_MONTHS);

        return $this->cases()
            ->where('review_status', TroubleCase::REVIEW_PUBLISHED)
            ->map(function (TroubleCase $c) use ($decided, $includeOld, $since) {
                $decision = $decided->get($c->id);
                if ($decision && $decision->status !== FollowUp::PLANNED) {
                    return null;
                }
                $found = CaseText::followUp($c);
                if (! $decision && (! $found || (! $includeOld && $c->date->lt($since)))) {
                    return null;
                }
                // その後の記録があれば、すでに済んでいる可能性がある
                $later = $this->casesOf($c->machine_id)->filter(fn ($x) => $x->date->gt($c->date));

                return [
                    'case_id' => $c->id,
                    'machine_id' => $c->machine_id,
                    'machine' => $c->machine?->displayName() ?? $c->machine_id,
                    'site' => $c->machine?->site,
                    'date' => $c->date->format('Y-m-d'),
                    'symptom' => $c->symptom,
                    'kind' => $found['kind'] ?? 'action',
                    'text' => $found['text'] ?? '',
                    'due_on' => $decision?->due_on?->format('Y-m-d'),
                    'note' => $decision?->note,
                    'overdue' => (bool) $decision?->due_on?->lt($this->today),
                    'later_count' => $later->count(),
                    'later_last' => $later->last() ? ['id' => $later->last()->id, 'date' => $later->last()->date->format('Y-m-d'), 'symptom' => $later->last()->symptom] : null,
                ];
            })->filter()
            ->sortBy([
                fn ($a, $b) => ($a['due_on'] ?? '9999') <=> ($b['due_on'] ?? '9999'),
                fn ($a, $b) => $a['kind'] <=> $b['kind'],
                fn ($a, $b) => $b['date'] <=> $a['date'],
            ])->values();
    }

    /** @return Collection<int, array> 直近1年に故障が多い機械と、繰り返している症状 */
    public function hotspots(int $limit = 8): Collection
    {
        $year = $this->today->subYear();
        $prev = $this->today->subYears(2);
        $failures = $this->cases()
            ->where('review_status', TroubleCase::REVIEW_PUBLISHED)
            ->filter(fn ($c) => $c->date->gte($prev) && $c->status !== 'quote_only' && ! CaseText::isInspection($c));

        return $failures->groupBy('machine_id')->map(function (Collection $g, string $id) use ($year) {
            [$recent, $before] = $g->partition(fn ($c) => $c->date->gte($year));

            return [
                'machine_id' => $id,
                'machine' => $g->first()->machine?->displayName() ?? $id,
                'site' => $g->first()->machine?->site,
                'count' => $recent->count(),
                'previous' => $before->count(),
                'cost' => (int) $recent->sum('cost'),
                'repeats' => $this->repeats($g, $year),
            ];
        })->filter(fn ($h) => $h['count'] >= 2)->sortBy([['count', 'desc'], ['previous', 'asc']])->take($limit)->values();
    }

    /** 画面上部・ダッシュボード・Slack 用の件数 */
    public function summary(): array
    {
        $schedule = $this->schedule()->countBy('state');
        $followUps = $this->followUps();

        return [
            'overdue' => $schedule['overdue'] ?? 0,
            'soon' => $schedule['soon'] ?? 0,
            'unknown' => $schedule['unknown'] ?? 0,
            'planned' => $schedule->sum(),
            'follow_ups' => $followUps->count(),
            'follow_ups_overdue' => $followUps->where('overdue', true)->count(),
        ];
    }

    /** 過去の点検の間隔から、半年ごとか1年ごとかを決める。分からなければ1年 */
    public static function guessInterval(Collection $dates): int
    {
        $gaps = $dates->values()->sliding(2)->map(fn ($p) => abs($p->first()->diffInDays($p->last())));

        return $gaps->isNotEmpty() && $gaps->median() <= 270 ? 6 : 12;
    }

    /**
     * 同じ機械で似た症状が繰り返しているもの。最新が直近1年以内のものだけ。
     *
     * @param  Collection<int, TroubleCase>  $cases  日付の古い順
     * @return list<array{symptom: string, count: int, cases: list<array{id: string, date: string}>}>
     */
    private function repeats(Collection $cases, CarbonImmutable $since): array
    {
        $groups = [];
        foreach ($cases as $c) {
            $tokens = SimilarCaseFinder::tokens($c->symptom);
            foreach ($groups as &$g) {
                $overlap = count(array_intersect_key($tokens, $g['tokens']));
                if ($overlap >= 3 && $overlap / sqrt(count($tokens) * count($g['tokens'])) >= self::SAME_SYMPTOM) {
                    $g['cases'][] = $c;

                    continue 2;
                }
            }
            unset($g);
            $groups[] = ['tokens' => $tokens, 'cases' => [$c]];
        }

        return collect($groups)
            // 同じ日の記録（同じ故障の別の報告書）は1回と数える
            ->map(fn ($g) => collect($g['cases'])->unique(fn ($c) => $c->date->format('Y-m-d')))
            ->filter(fn ($g) => $g->count() >= 2 && $g->last()->date->gte($since))
            ->sortByDesc(fn ($g) => $g->count())->take(3)
            ->map(fn ($g) => [
                'symptom' => $g->last()->symptom,
                'count' => $g->count(),
                'cases' => $g->map(fn ($c) => ['id' => $c->id, 'date' => $c->date->format('Y-m-d')])->values()->all(),
            ])->values()->all();
    }

    /** 直近3回の点検のうち2回以上（1回しか無ければその回）で使った部品＝次の点検で用意しておくもの */
    private function usualParts(Collection $rounds): array
    {
        $last = $rounds->filter(fn ($r) => $r['parts']->isNotEmpty())->take(-3);

        return $last->flatMap(fn ($r) => $r['parts'])
            ->groupBy('key')
            ->filter(fn ($g) => $last->count() === 1 || $g->count() >= 2)
            ->map(fn ($g) => ['n' => $g->last()['n'], 'id' => $g->last()['id'] ?? null, 'q' => $g->last()['q'] ?? null, 'times' => $g->count(), 'of' => $last->count()])
            ->sortByDesc('times')->values()->all();
    }

    /**
     * 機械ごとの点検の記録（古い順）。30日以内に続くものは1回の点検（複数日の作業・付帯設備）にまとめる。
     * 点検した事実は報告書で分かるので、確認待ちのものも含める。
     *
     * @return Collection<string, Collection<int, array{date: CarbonImmutable, case: TroubleCase, parts: Collection}>>
     */
    private function inspections(): Collection
    {
        return $this->inspections ??= $this->cases()->filter(fn ($c) => CaseText::isInspection($c))->groupBy('machine_id')
            ->map(function (Collection $g) {
                $rounds = [];
                foreach ($g as $c) {
                    $parts = collect($c->parts)->map(fn ($p) => [...$p, 'key' => self::partKey($p)]);
                    $prev = end($rounds);
                    if ($prev && $prev['date']->diffInDays($c->date) <= 30) {
                        array_pop($rounds);
                        $parts = $prev['parts']->concat($parts);
                    }
                    $rounds[] = ['date' => $c->date->toImmutable(), 'case' => $c, 'parts' => $parts->unique('key')->values()];
                }

                return collect($rounds);
            });
    }

    /** 品番は報告書によって先頭の0の有無や空白が違う（0364032 / 364032） */
    private static function partKey(array $p): string
    {
        return ltrim(mb_strtolower(preg_replace('/[\s\-]+/u', '', mb_convert_kana((string) ($p['id'] ?? $p['n']), 'asKV'))), '0');
    }

    private function casesOf(string $machineId): Collection
    {
        return ($this->byMachine ??= $this->cases()->groupBy('machine_id'))->get($machineId, collect());
    }

    /** @return Collection<int, TroubleCase> 却下以外で日付のあるもの（古い順） */
    private function cases(): Collection
    {
        return $this->cases ??= TroubleCase::with('machine')
            ->whereNotNull('date')->whereIn('review_status', [TroubleCase::REVIEW_PUBLISHED, TroubleCase::REVIEW_PENDING])
            ->orderBy('date')->orderBy('id')->get()->toBase();
    }
}
