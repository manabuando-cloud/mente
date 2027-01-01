<?php

namespace App\Http\Controllers;

use App\Http\Presenters\CasePresenter;
use App\Models\FollowUp;
use App\Models\MaintenancePlan;
use App\Models\TroubleCase;
use App\Services\MaintenanceEffect;
use App\Services\MaintenancePlanner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** 予防保全（点検・定期作業の期限、やり残し、故障が続く機械） */
class MaintenanceController extends Controller
{
    public function index(Request $request, MaintenancePlanner $planner): Response
    {
        $old = $request->boolean('old');

        return Inertia::render('Maintenance/Index', [
            'schedule' => $planner->schedule(),
            'suggestions' => $planner->suggestions(),
            'followUps' => $planner->followUps($old),
            'showOld' => $old,
            'hotspots' => $planner->hotspots(),
            'machines' => CasePresenter::machineOptions(),
            'today' => now('Asia/Tokyo')->format('Y-m-d'),
        ]);
    }

    public function effect(MaintenanceEffect $effect): Response
    {
        return Inertia::render('Maintenance/Effect', [
            ...$effect->build(),
            'missing' => $effect->missingDowntime()->map(fn ($c) => [
                'id' => $c->id, 'machine' => $c->machine?->displayName() ?? $c->machine_id, 'date' => $c->date->format('Y-m-d'), 'symptom' => $c->symptom,
            ]),
        ]);
    }

    /** 停止日数だけをすばやく記録する */
    public function downtime(Request $request, TroubleCase $case): RedirectResponse
    {
        $case->update($request->validate(['days' => ['required', 'numeric', 'min:0', 'max:3650']]));

        return back()->with('success', '停止日数を記録しました');
    }

    /** 点検以外の定期作業（清掃・給油・部品交換など）や、提案に無い機械の点検を追加する */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'machine_id' => ['required', 'string', 'exists:machines,id'],
            'title' => ['required', 'string', 'max:100'],
            'kind' => ['required', 'in:inspection,custom'],
            'interval_months' => ['required', 'integer', 'between:1,120'],
            'last_done_on' => ['nullable', 'date', 'before_or_equal:tomorrow'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $attrs = [...$data, 'active' => true, 'updated_by' => $request->user()->email];
        // 点検は1台に1つ（「予定しない」にしていた機械は予定ありに戻す）
        $data['kind'] === MaintenancePlan::KIND_INSPECTION
            ? MaintenancePlan::updateOrCreate(['machine_id' => $data['machine_id'], 'kind' => $data['kind']], $attrs)
            : MaintenancePlan::create($attrs);

        return back()->with('success', '予定を追加しました');
    }

    /** 履歴から出した提案を採用する／この機械は予定しない */
    public function adopt(Request $request, MaintenancePlanner $planner): RedirectResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'max:300'],
            'items.*.machine_id' => ['required', 'string', 'distinct', 'exists:machines,id'],
            'items.*.interval_months' => ['required', 'integer', 'between:1,120'],
            'active' => ['required', 'boolean'],
        ]);
        foreach ($data['items'] as $i) {
            MaintenancePlan::firstOrCreate(
                ['machine_id' => $i['machine_id'], 'kind' => MaintenancePlan::KIND_INSPECTION],
                ['title' => '定期点検', 'interval_months' => $i['interval_months'], 'active' => $data['active'], 'updated_by' => $request->user()->email],
            );
        }

        return back()->with('success', $data['active'] ? count($data['items']).'台の点検予定を登録しました' : 'この機械は点検を予定しないことにしました');
    }

    public function update(Request $request, MaintenancePlan $plan): RedirectResponse
    {
        $plan->update([
            ...$request->validate([
                'title' => ['required', 'string', 'max:100'],
                'interval_months' => ['required', 'integer', 'between:1,120'],
                'note' => ['nullable', 'string', 'max:1000'],
                'arrangement' => ['nullable', Rule::in(MaintenancePlan::ARRANGEMENTS)],
                'contract_until' => ['nullable', 'date'],
            ]),
            'updated_by' => $request->user()->email,
        ]);

        return back()->with('success', '予定を変更しました');
    }

    public function destroy(MaintenancePlan $plan): RedirectResponse
    {
        // 点検は消すと提案にまた出てくるので「予定しない」として残す
        $plan->kind === MaintenancePlan::KIND_INSPECTION ? $plan->update(['active' => false]) : $plan->delete();

        return back()->with('success', '予定をやめました');
    }

    /** 実施した日を記録する（報告書や対応履歴を作らない社内作業など） */
    public function done(Request $request, MaintenancePlan $plan): RedirectResponse
    {
        $data = $request->validate(['done_on' => ['required', 'date', 'before_or_equal:tomorrow']]);
        $plan->update(['last_done_on' => $data['done_on'], 'updated_by' => $request->user()->email]);

        return back()->with('success', '実施日を記録しました。次の期限を更新しました');
    }

    /** 次回の日程が決まったら記録する（空なら取り消し）。決まっている間は期限切れとして知らせない */
    public function book(Request $request, MaintenancePlan $plan): RedirectResponse
    {
        $data = $request->validate(['booked_on' => ['nullable', 'date', 'after_or_equal:yesterday']], [], ['booked_on' => '予定日']);
        $plan->update(['booked_on' => $data['booked_on'] ?? null, 'updated_by' => $request->user()->email]);

        return back()->with('success', $plan->booked_on ? '実施の予定日を記録しました' : '予定日を取り消しました');
    }

    /** やり残しの処理（期日を決める・済んだ・対応不要・未処理に戻す） */
    public function followUp(Request $request, TroubleCase $case): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:planned,done,dismissed,reopen'],
            'due_on' => ['nullable', 'required_if:status,planned', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($data['status'] === 'reopen') {
            FollowUp::where('trouble_case_id', $case->id)->delete();

            return back()->with('success', '未処理に戻しました');
        }
        FollowUp::updateOrCreate(['trouble_case_id' => $case->id], [
            'status' => $data['status'],
            'due_on' => $data['status'] === FollowUp::PLANNED ? $data['due_on'] : null,
            'note' => $data['note'] ?? null,
            'updated_by' => $request->user()->email,
        ]);

        return back()->with('success', match ($data['status']) {
            'planned' => '期日を決めました',
            'done' => '済みにしました',
            'dismissed' => '対応不要にしました',
        });
    }
}
