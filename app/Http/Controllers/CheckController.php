<?php

namespace App\Http\Controllers;

use App\Http\Presenters\CasePresenter;
use App\Models\Check;
use App\Models\CheckItem;
use App\Models\CheckResult;
use App\Models\Machine;
use App\Services\CheckMonitor;
use App\Services\CheckSuggester;
use App\Services\SlackNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * 日常点検。紙の点検があてにならない原因（全部○を付けるだけ・誰も見ない・項目が的外れ）を仕組みで防ぐ:
 *   - 「すべて異常なし」ボタンは作らない。数値は読み取って入力し、前回の値は送るまで見せない
 *   - 毎日違う1項目の写真を撮る
 *   - 異常はその場で Slack に知らせ、処理した結果が点検した人にも見える
 *   - 項目はその機械で実際に起きた故障から選ぶ
 */
class CheckController extends Controller
{
    public function index(CheckMonitor $monitor): Response
    {
        return Inertia::render('Checks/Index', [
            'machines' => $monitor->machines(),
            'findings' => CheckResult::open()->with(['item', 'check.machine'])->latest('id')->limit(100)->get()->map(fn ($r) => [
                ...self::finding($r), 'photo_url' => $r->check->photo_item_id === $r->check_item_id ? $r->check->photoUrl() : null,
            ]),
            'machineOptions' => CasePresenter::machineOptions(),
        ]);
    }

    /** 現場のモニターに出しておく掲示画面（ホワイトボードの代わり） */
    public function board(CheckMonitor $monitor): Response
    {
        return Inertia::render('Checks/Board', [
            ...$monitor->board(),
            'findings' => CheckResult::open()->with(['item', 'check.machine'])->latest('id')->limit(6)->get()->map(fn ($r) => self::finding($r)),
            'openCount' => CheckResult::open()->count(),
            'resolved' => CheckResult::with(['item', 'check.machine'])->where('ok', false)->where('resolved_at', '>=', now()->subDays(7))->latest('resolved_at')->limit(3)->get()
                ->map(fn ($r) => [...self::finding($r), 'resolution' => $r->resolution]),
        ]);
    }

    public function show(Request $request, Machine $machine, CheckMonitor $monitor): Response
    {
        $items = $this->items($machine);
        $session = $request->session();
        // 入力の誤りで画面が開き直されても、最初に開いた時刻のままにする
        if ($session->get("check.start.{$machine->id}", 0) < now()->subMinutes(30)->getTimestamp()) {
            $session->put("check.start.{$machine->id}", now()->getTimestamp());
        }
        $session->put("check.qr.{$machine->id}", hash_equals(CheckMonitor::qrToken($machine->id), (string) $request->query('k')));

        return Inertia::render('Checks/Form', [
            'machine' => CasePresenter::machine($machine),
            'items' => $items->map(fn ($i) => ['id' => $i->id, 'label' => $i->label, 'hint' => $i->hint, 'type' => $i->type, 'unit' => $i->unit]),
            'photoItemId' => $monitor->photoItem($items, $machine->id)?->id,
            'inspector' => $request->user()->name,
            'open' => CheckResult::open()->with(['item', 'check'])->whereHas('check', fn ($q) => $q->where('machine_id', $machine->id))->get()->map(fn ($r) => self::finding($r)),
        ]);
    }

    public function store(Request $request, Machine $machine, CheckMonitor $monitor, SlackNotifier $slack): RedirectResponse
    {
        $items = $this->items($machine)->keyBy('id');
        $photoItem = $monitor->photoItem($items, $machine->id);
        $data = $request->validate([
            'inspector' => ['required', 'string', 'max:100'],
            'photo' => ['required', 'image', 'max:10240'],
            'results' => ['required', 'array'],
            'results.*.value' => ['nullable', 'string', 'max:20'],
            'results.*.ok' => ['nullable', 'boolean'],
            'results.*.comment' => ['nullable', 'string', 'max:1000'],
        ], ['photo.required' => '今日の写真を撮ってください'], ['inspector' => '点検した人']);

        $rows = $items->map(fn (CheckItem $i) => $this->judge($i, $data['results'][$i->id] ?? []));
        $start = $request->session()->pull("check.start.{$machine->id}");

        $check = DB::transaction(function () use ($request, $machine, $data, $rows, $photoItem, $start) {
            $check = Check::create([
                'machine_id' => $machine->id, 'user_id' => $request->user()->id, 'inspector' => $data['inspector'],
                'seconds' => $start ? max(0, now()->getTimestamp() - $start) : null,
                'via_qr' => (bool) $request->session()->pull("check.qr.{$machine->id}"),
                'photo_item_id' => $photoItem?->id,
                // 対応履歴の写真（photos/）と分け、一定期間で消す
                'photo_path' => $request->file('photo')->store('check-photos/'.now()->format('Ym'), config('navi.photos_disk')),
                'checked_at' => now(),
            ]);
            $check->results()->createMany($rows->values());

            return $check;
        });

        $ng = $check->results()->where('ok', false)->with('item')->get();
        if ($ng->isNotEmpty()) {
            $slack->send("*⚠ 日常点検で異常が見つかりました*\n*機種:* {$machine->displayName()}".($machine->site ? "（{$machine->site}）" : '')."\n".
                $ng->map(fn ($r) => "• {$r->item->label}：".self::valueLabel($r).($r->comment ? " {$r->comment}" : ''))->implode("\n").
                "\n*点検した人:* {$check->inspector}\n<".route('checks.index').'|日常点検を開く>');
        }

        return redirect()->route('checks.history', $machine)->with('success', $ng->isNotEmpty() ? "点検を記録しました。異常{$ng->count()}件を担当者に知らせます" : '点検を記録しました');
    }

    public function history(Request $request, Machine $machine, CheckMonitor $monitor): Response
    {
        $admin = $request->user()->isAdmin();
        $checks = Check::with('results.item')->where('machine_id', $machine->id)->latest('checked_at')->latest('id')->limit(60)->get();
        $byItem = $checks->flatMap(fn ($c) => $c->results->map(fn ($r) => ['r' => $r, 'at' => $c->checked_at]))->groupBy(fn ($x) => $x['r']->check_item_id);

        return Inertia::render('Checks/History', [
            'machine' => CasePresenter::machine($machine),
            'trends' => $this->items($machine)->where('type', CheckItem::TYPE_NUMBER)->map(function (CheckItem $i) use ($byItem, $monitor, $admin) {
                $points = $byItem->get($i->id, collect());

                return [
                    'label' => $i->label, 'unit' => $i->unit, 'min' => $i->min, 'max' => $i->max, 'range' => $i->rangeLabel(),
                    'points' => $points->reverse()->map(fn ($p) => ['at' => $p['at']->toIso8601String(), 'value' => $p['r']->value, 'ok' => $p['r']->ok])->values(),
                    'stuck' => $admin && $monitor->isStuck($points->map(fn ($p) => $p['r']->value)->values()),
                ];
            })->values(),
            'checks' => $checks->take(30)->map(fn ($c) => [
                'id' => $c->id, 'at' => $c->checked_at->toIso8601String(), 'inspector' => $c->inspector, 'photo_url' => $c->photoUrl(),
                'doubts' => $admin ? $monitor->doubts($c) : [],
                'results' => $c->results->map(fn ($r) => [
                    'label' => $r->item?->label ?? '（削除した項目）', 'value' => self::valueLabel($r), 'ok' => $r->ok, 'comment' => $r->comment,
                    'resolution' => $r->resolved_at ? ($r->resolution ?: '処理済み') : null,
                ]),
            ]),
        ]);
    }

    /** 異常を処理済みにする。何をしたかは点検した人にも見える */
    public function resolve(Request $request, CheckResult $result): RedirectResponse
    {
        $data = $request->validate(['resolution' => ['required', 'string', 'max:1000']], [], ['resolution' => '対応の内容']);
        abort_if($result->ok, 422);
        $result->update([...$data, 'resolved_at' => now(), 'resolved_by' => $request->user()->email]);

        return back()->with('success', '処理済みにしました');
    }

    public function setup(Machine $machine, CheckSuggester $suggester): Response
    {
        $items = $this->items($machine);

        return Inertia::render('Checks/Setup', [
            'machine' => CasePresenter::machine($machine),
            'intervalDays' => $machine->check_interval_days,
            'items' => $items,
            'suggestions' => array_values(array_filter($suggester->for($machine), fn ($s) => ! $items->contains('label', $s['label']))),
        ]);
    }

    public function saveSetup(Request $request, Machine $machine): RedirectResponse
    {
        $data = $request->validate([
            'interval_days' => ['nullable', 'integer', 'between:1,90'],
            'items' => ['array', 'max:8', 'required_with:interval_days'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.label' => ['required', 'string', 'max:100'],
            'items.*.hint' => ['nullable', 'string', 'max:200'],
            'items.*.type' => ['required', 'in:ok,number'],
            'items.*.unit' => ['nullable', 'string', 'max:20'],
            'items.*.min' => ['nullable', 'numeric'],
            'items.*.max' => ['nullable', 'numeric'],
        ], ['items.max' => '項目は8つまでです（多いと形だけの点検になります）', 'items.required_with' => '項目を1つ以上入れてください']);

        DB::transaction(function () use ($machine, $data) {
            $machine->update(['check_interval_days' => $data['interval_days'] ?? null]);
            $keep = [];
            foreach ($data['items'] ?? [] as $n => $i) {
                $number = $i['type'] === CheckItem::TYPE_NUMBER;
                $attrs = [
                    'label' => $i['label'], 'hint' => $i['hint'] ?? null, 'type' => $i['type'], 'position' => $n, 'active' => true,
                    'unit' => $number ? ($i['unit'] ?? null) : null, 'min' => $number ? ($i['min'] ?? null) : null, 'max' => $number ? ($i['max'] ?? null) : null,
                ];
                $item = CheckItem::where('machine_id', $machine->id)->find($i['id'] ?? 0);
                $item ? $item->update($attrs) : $item = CheckItem::create(['machine_id' => $machine->id, ...$attrs]);
                $keep[] = $item->id;
            }
            CheckItem::where('machine_id', $machine->id)->whereNotIn('id', $keep)->update(['active' => false]);
        });

        return redirect()->route('checks.index')->with('success', "{$machine->displayName()} の日常点検を".(($data['interval_days'] ?? null) ? '設定しました' : 'やめました'));
    }

    /** 機械に貼るQRコードの印刷用ページ */
    public function qr(): Response
    {
        $base = rtrim((string) config('app.url'), '/'); // 管理者が localhost で開いていても、スマホから開ける公開URLにする

        return Inertia::render('Checks/Qr', [
            'machines' => Machine::whereNotNull('check_interval_days')->orderBy('site')->orderBy('model')->get()->map(fn ($m) => [
                'id' => $m->id, 'model' => $m->model, 'site' => $m->site,
                'url' => $base.'/checks/'.rawurlencode($m->id).'?k='.CheckMonitor::qrToken($m->id),
            ]),
        ]);
    }

    private function items(Machine $machine)
    {
        return CheckItem::where('machine_id', $machine->id)->where('active', true)->orderBy('position')->orderBy('id')->get();
    }

    /** 入力1項目を判定する。数値は正常範囲から自動で判定し、異常には必ず状況を書いてもらう（範囲は教えない。合わせて書けてしまうため） */
    private function judge(CheckItem $item, array $in): array
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages(["results.{$item->id}.{$field}" => $message]);
        $value = null;
        if ($item->type === CheckItem::TYPE_NUMBER) {
            $raw = str_replace(',', '.', trim(mb_convert_kana((string) ($in['value'] ?? ''), 'as')));
            is_numeric($raw) && abs((float) $raw) < 1e8 || $fail('value', '数値を入力してください');
            $value = (float) $raw;
            $ok = $item->inRange($value);
        } else {
            isset($in['ok']) || $fail('ok', '「異常なし」か「異常あり」を選んでください');
            $ok = filter_var($in['ok'], FILTER_VALIDATE_BOOLEAN);
        }
        $comment = trim((string) ($in['comment'] ?? '')) ?: null;
        $ok || $comment || $fail('comment', $value !== null ? 'いつもの範囲から外れています。もう一度読み、その値で正しければ状況を書いてください' : 'どこがどうなっているか書いてください');

        return ['check_item_id' => $item->id, 'value' => $value, 'ok' => $ok, 'comment' => $comment];
    }

    private static function finding(CheckResult $r): array
    {
        return [
            'id' => $r->id, 'machine_id' => $r->check->machine_id, 'machine' => $r->check->machine?->displayName() ?? $r->check->machine_id,
            'site' => $r->check->machine?->site, 'label' => $r->item?->label ?? '（削除した項目）', 'value' => self::valueLabel($r),
            'range' => $r->item?->rangeLabel(), 'comment' => $r->comment, 'inspector' => $r->check->inspector, 'at' => $r->check->checked_at->toIso8601String(),
        ];
    }

    private static function valueLabel(CheckResult $r): string
    {
        return $r->value !== null ? $r->value.($r->item?->unit ?? '') : ($r->ok ? '異常なし' : '異常あり');
    }
}
