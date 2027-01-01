<?php

namespace App\Http\Controllers;

use App\Http\Presenters\CasePresenter;
use App\Models\Machine;
use App\Models\TroubleCase;
use App\Services\SlackNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AI自動取込みの確認待ちレビュー（旧: PendingCases シートを手で approved にして promoteApprovedCases）。
 * 画面上で内容を直して「承認」すると即座に正式な対応履歴になる。
 */
class ReviewController extends Controller
{
    public const PER_PAGE = 30;

    public function index(Request $request): Response|RedirectResponse
    {
        $status = $request->query('status') === TroubleCase::REVIEW_REJECTED ? TroubleCase::REVIEW_REJECTED : TroubleCase::REVIEW_PENDING;
        $machine = $request->string('machine')->toString();
        $dup = in_array($request->query('dup'), ['only', 'none'], true) ? $request->query('dup') : '';

        $base = fn () => TroubleCase::query()->where('review_status', $status)->when($machine, fn ($q) => $q->where('machine_id', $machine));
        $cases = $base()->with(['machine', 'photos', 'ratings'])
            ->when($dup === 'only', fn ($q) => $this->withSameDayCase($q))
            ->when($dup === 'none', fn ($q) => $this->withSameDayCase($q, not: true))
            ->orderByDesc('date')->orderBy('id')
            ->paginate(self::PER_PAGE)->withQueryString();
        if ($cases->isEmpty() && $cases->currentPage() > 1) {
            // 最後のページの分をすべて処理し終えたとき
            return redirect($cases->url($cases->lastPage()));
        }
        // 「修正」から戻ってきたときに同じ絞り込み・ページを開く
        $request->session()->put('review.url', $request->fullUrl());

        $sameDay = $this->sameDayCases($cases->getCollection());

        return Inertia::render('Review/Index', [
            'status' => $status,
            'filters' => ['machine' => $machine, 'dup' => $dup],
            'cases' => [
                'data' => $cases->getCollection()->map(fn ($c) => [
                    ...CasePresenter::one($c),
                    'same_day' => $sameDay->get($this->dayKey($c), collect())->map(fn ($e) => [
                        'id' => $e->id, 'symptom' => $e->symptom, 'action' => $e->action, 'report_url' => $e->report_url,
                    ])->values(),
                ])->values(),
                'total' => $cases->total(),
                'current_page' => $cases->currentPage(),
                'last_page' => $cases->lastPage(),
                'prev_url' => $cases->previousPageUrl(),
                'next_url' => $cases->nextPageUrl(),
            ],
            'counts' => TroubleCase::whereIn('review_status', [TroubleCase::REVIEW_PENDING, TroubleCase::REVIEW_REJECTED])
                ->selectRaw('review_status, count(*) as n')->groupBy('review_status')->pluck('n', 'review_status'),
            'dupCount' => $this->withSameDayCase($base())->count(),
            'machines' => $this->machineOptions($status),
        ]);
    }

    public function decide(Request $request, TroubleCase $case, SlackNotifier $slack): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject,reopen,merge'],
            'review_note' => ['nullable', 'string', 'max:2000'],
            'merge_into' => ['required_if:decision,merge', 'string'],
        ]);
        abort_if($case->review_status === TroubleCase::REVIEW_PUBLISHED, 422, 'すでに公開済みです');

        if ($data['decision'] === 'merge') {
            return $this->merge($case, TroubleCase::published()->where('machine_id', $case->machine_id)->findOrFail($data['merge_into']));
        }

        $case->update([
            'review_status' => match ($data['decision']) {
                'approve' => TroubleCase::REVIEW_PUBLISHED,
                'reject' => TroubleCase::REVIEW_REJECTED,
                'reopen' => TroubleCase::REVIEW_PENDING,
            },
            'review_note' => $data['review_note'] ?? $case->review_note,
        ]);

        if ($data['decision'] === 'approve') {
            $slack->notifyCase($case);
        }

        return back()->with('success', match ($data['decision']) {
            'approve' => '承認して対応履歴に反映しました',
            'reject' => '却下しました',
            'reopen' => '確認待ちに戻しました',
        });
    }

    /** 選んだ確認待ちをまとめて承認・却下する。Slack には1通だけ送る */
    public function bulk(Request $request, SlackNotifier $slack): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'ids' => ['required', 'array', 'max:'.self::PER_PAGE],
            'ids.*' => ['string', 'distinct'],
        ]);

        // 別の人が先に処理したものは対象から外れる
        $cases = TroubleCase::with('machine')->whereIn('id', $data['ids'])->where('review_status', TroubleCase::REVIEW_PENDING)->get();
        if ($cases->isEmpty()) {
            return back()->with('error', '対象の確認待ちがありません（すでに処理済みの可能性があります）');
        }
        $approve = $data['decision'] === 'approve';
        TroubleCase::whereKey($cases->modelKeys())->update([
            'review_status' => $approve ? TroubleCase::REVIEW_PUBLISHED : TroubleCase::REVIEW_REJECTED,
        ]);
        if ($approve) {
            $slack->notifyBulkApproved($cases);
        }

        return back()->with('success', $cases->count().'件を'.($approve ? '承認して対応履歴に反映しました' : '却下しました'));
    }

    /** 既存の履歴と同じ内容だったとき: 空いている報告書・見積のリンクだけ既存に移し、確認待ちの方は却下にする */
    private function merge(TroubleCase $case, TroubleCase $existing): RedirectResponse
    {
        DB::transaction(function () use ($case, $existing) {
            $existing->update([
                'report_url' => $existing->report_url ?: $case->report_url,
                'quote_url' => $existing->quote_url ?: $case->quote_url,
            ]);
            $case->update(['review_status' => TroubleCase::REVIEW_REJECTED, 'review_note' => "既存の履歴（{$existing->id}）と同じ内容のため、まとめました"]);
        });

        return back()->with('success', '既存の履歴にまとめました');
    }

    /** 同じ機械・同じ日付の正式な履歴がある（＝重複の可能性がある）ものに絞る */
    private function withSameDayCase(Builder $query, bool $not = false): Builder
    {
        return $query->whereExists(fn ($q) => $q->selectRaw('1')->from('trouble_cases as existing')
            ->whereColumn('existing.machine_id', 'trouble_cases.machine_id')
            ->where('existing.review_status', TroubleCase::REVIEW_PUBLISHED)
            ->whereRaw('date(existing.date) = date(trouble_cases.date)'), not: $not);
    }

    /** @return Collection<string, Collection<int, TroubleCase>> dayKey => 正式な履歴 */
    private function sameDayCases(Collection $cases): Collection
    {
        $keys = $cases->filter(fn ($c) => $c->date)->map(fn ($c) => $this->dayKey($c))->flip();

        return $keys->isEmpty() ? collect() : TroubleCase::published()
            ->whereIn('machine_id', $cases->pluck('machine_id')->unique())
            ->whereNotNull('date')->get()
            ->groupBy(fn ($c) => $this->dayKey($c))->intersectByKeys($keys);
    }

    private function dayKey(TroubleCase $c): string
    {
        return $c->machine_id.'|'.$c->date?->format('Y-m-d');
    }

    private function machineOptions(string $status): Collection
    {
        $counts = TroubleCase::where('review_status', $status)->selectRaw('machine_id, count(*) as n')->groupBy('machine_id')->pluck('n', 'machine_id');

        return Machine::whereKey($counts->keys())->orderBy('model')->orderBy('id')->get()
            ->map(fn ($m) => ['id' => $m->id, 'name' => $m->displayName(), 'count' => $counts[$m->id]]);
    }
}
