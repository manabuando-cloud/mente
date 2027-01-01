<?php

namespace Tests\Feature;

use App\Models\FollowUp;
use App\Models\Machine;
use App\Models\MaintenancePlan;
use App\Models\TroubleCase;
use App\Services\MaintenancePlanner;
use App\Support\CaseText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MaintenanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-10 03:00:00');
        Machine::factory()->create(['id' => 'M1', 'model' => 'TruLaser', 'site' => '本社']);
        Machine::factory()->create(['id' => 'M2', 'model' => 'TruBend']);
    }

    private function case(string $machine, string $date, string $symptom, array $attrs = []): TroubleCase
    {
        return TroubleCase::factory()->create(['machine_id' => $machine, 'date' => $date, 'symptom' => $symptom, 'cause' => null, 'action' => null, 'parts' => null, 'status' => 'repaired', ...$attrs]);
    }

    private function planner(): MaintenancePlanner
    {
        return app(MaintenancePlanner::class);
    }

    /** 実データの書き方 */
    #[DataProvider('inspectionTexts')]
    public function test_recognizes_inspection_records(bool $expected, string $symptom, ?string $action = null): void
    {
        $this->assertSame($expected, CaseText::isInspection(new TroubleCase(['symptom' => $symptom, 'action' => $action])));
    }

    public static function inspectionTexts(): array
    {
        return [
            [true, '複合加工機1年点検'], [true, '有償１年点検を実施いたしました。'], [true, 'パイプ加工機半年点検'],
            [true, 'TruDisk4001(FD27)点検作業'], [true, 'TruStore5125の点検を実施致しました。'],
            [true, '年次点検。Y軸上昇端で稀に異音'], [true, '（症状の記録なし）', '1年点検を実施いたしました'],
            [false, '油圧ON時にバキュームポンプから異音、年次点検中断'], [false, 'グリース吐出せず(年次点検で発覚)'],
            [false, 'YAGローダー(Y-2)点検時にエラーE92発生。'], [false, 'ケーブル・コネクタ点検(K06)'], [false, 'バックゲージ異常'],
            [false, '油漏れ：床に油がたまっている（日常点検で発見）'],
        ];
    }

    public function test_suggests_interval_from_past_inspections_and_adopting_creates_plan(): void
    {
        foreach (['2025-01-10', '2025-07-12', '2026-01-08', '2026-01-09', '2026-06-20'] as $d) {
            $this->case('M1', $d, '半年点検');
        }
        foreach (['2026-03-01', '2026-05-01', '2026-08-01'] as $d) {
            $this->case('M2', $d, 'エラーで停止');
        }
        Machine::factory()->create(['id' => 'OLD']);
        $this->case('OLD', '2020-01-01', '年次点検'); // もう使っていない可能性がある機械は出さない

        $s = $this->planner()->suggestions();
        $this->assertSame(['M1', 'M2'], $s->pluck('machine_id')->all());
        $this->assertSame([6, 4, '2026-12-20', true], [$s[0]['interval_months'], $s[0]['inspections'], $s[0]['due_on'], $s[0]['overdue']]);
        $this->assertSame([12, 0, null, 3], [$s[1]['interval_months'], $s[1]['inspections'], $s[1]['due_on'], $s[1]['recent_failures']]);

        $items = [['machine_id' => 'M1', 'interval_months' => 6]];
        $this->actingAs($this->user())->post('/maintenance/plans/adopt', ['items' => $items, 'active' => true])->assertForbidden();
        $this->actingAs($this->user(admin: true))->post('/maintenance/plans/adopt', ['items' => $items, 'active' => true])->assertRedirect();
        $this->post('/maintenance/plans/adopt', ['items' => [['machine_id' => 'M2', 'interval_months' => 12]], 'active' => false])->assertRedirect();

        $this->get('/maintenance')->assertInertia(fn ($p) => $p->component('Maintenance/Index')
            ->has('suggestions', 0)->has('schedule', 1)->where('schedule.0.state', 'overdue')->where('schedule.0.days_left', -21));
        $this->get('/')->assertInertia(fn ($p) => $p->where('maintenance.overdue', 1));
    }

    public function test_new_inspection_record_advances_due_date(): void
    {
        MaintenancePlan::create(['machine_id' => 'M1', 'title' => '定期点検', 'kind' => 'inspection', 'interval_months' => 12]);
        $this->assertSame('unknown', $this->planner()->schedule()[0]['state']);

        $this->case('M1', '2026-02-10', '年次点検');
        $this->assertSame(['2027-02-10', 'soon'], [$this->planner()->schedule()[0]['due_on'], $this->planner()->schedule()[0]['state']]);

        $this->case('M1', '2027-01-08', '1年点検を実施', ['review_status' => TroubleCase::REVIEW_PENDING]); // 取込んだばかりの報告書
        $s = $this->planner()->schedule()[0];
        $this->assertSame(['2028-01-08', 'ok', true], [$s['due_on'], $s['state'], $s['last_case_pending']]);

        $this->case('M1', '2027-01-09', '年次点検', ['review_status' => TroubleCase::REVIEW_REJECTED]);
        $this->assertSame('2028-01-08', $this->planner()->schedule()[0]['due_on']);
    }

    public function test_lists_parts_used_at_most_inspections(): void
    {
        MaintenancePlan::create(['machine_id' => 'M1', 'title' => '定期点検', 'kind' => 'inspection', 'interval_months' => 12]);
        $this->case('M1', '2024-02-01', '年次点検', ['parts' => [['n' => 'フィルター', 'id' => '0364032', 'q' => 1]]]);
        $this->case('M1', '2025-02-01', '年次点検', ['parts' => [['n' => 'エアフィルター', 'id' => '364032', 'q' => 2], ['n' => 'モーター', 'id' => '999']]]);

        $parts = $this->planner()->schedule()[0]['parts'];
        $this->assertCount(1, $parts); // 品番の先頭の0の違いは同じ部品。1回だけのモーターは出さない
        $this->assertSame(['エアフィルター', 2, 2], [$parts[0]['n'], $parts[0]['times'], $parts[0]['of']]);
    }

    public function test_custom_plan_is_advanced_by_hand(): void
    {
        $this->actingAs($this->user(admin: true))->post('/maintenance/plans', [
            'machine_id' => 'M1', 'title' => 'チラーの水交換', 'kind' => 'custom', 'interval_months' => 3, 'last_done_on' => '2026-09-01',
        ])->assertSessionHasNoErrors();
        $this->case('M1', '2027-01-05', '年次点検'); // 点検の記録では進まない
        $plan = MaintenancePlan::sole();
        $this->assertSame('overdue', $this->planner()->schedule()[0]['state']);

        $this->actingAs($this->user())->post("/maintenance/plans/{$plan->id}/done", ['done_on' => '2027-01-10'])->assertSessionHasNoErrors();
        $this->assertSame('2027-04-10', $this->planner()->schedule()[0]['due_on']);
        $this->delete("/maintenance/plans/{$plan->id}")->assertForbidden();
    }

    public function test_follow_ups_are_found_and_can_be_settled(): void
    {
        $rec = $this->case('M1', '2026-03-01', '裏傷が入る', ['action' => 'ブラシを清掃した。欠損があるため交換を推奨した。']);
        $this->case('M1', '2026-08-01', '別の故障');
        $watch = $this->case('M2', '2026-05-01', 'エラー', ['note' => 'しばらく様子見']);
        $old = $this->case('M2', '2020-05-01', 'エラー', ['status' => 'pending']);
        $this->case('M2', '2026-06-01', '調整', ['action' => '調整して良好']);

        $f = $this->planner()->followUps();
        $this->assertSame([$rec->id, $watch->id], $f->pluck('case_id')->all());
        $this->assertSame(['action', '欠損があるため交換を推奨した', 1], [$f[0]['kind'], $f[0]['text'], $f[0]['later_count']]);
        $this->assertTrue($this->planner()->followUps(includeOld: true)->contains('case_id', $old->id));

        $this->actingAs($this->user());
        $this->put("/maintenance/follow-ups/{$watch->id}", ['status' => 'planned'])->assertSessionHasErrors('due_on');
        $this->put("/maintenance/follow-ups/{$watch->id}", ['status' => 'planned', 'due_on' => '2027-01-05'])->assertSessionHasNoErrors();
        $this->put("/maintenance/follow-ups/{$rec->id}", ['status' => 'done'])->assertSessionHasNoErrors();
        $f = $this->planner()->followUps();
        $this->assertSame([$watch->id], $f->pluck('case_id')->all());
        $this->assertTrue($f[0]['overdue']);

        $this->put("/maintenance/follow-ups/{$rec->id}", ['status' => 'reopen']);
        $this->assertSame(1, FollowUp::count());
        $this->assertCount(2, $this->planner()->followUps());
    }

    public function test_hotspots_group_similar_symptoms(): void
    {
        $this->case('M1', '2026-04-10', 'ドライブONできない、Sercos通信エラーが発生');
        $this->case('M1', '2026-04-14', 'Sercos通信エラーが発生しドライブONできない');
        $this->case('M1', '2026-09-01', 'オイル漏れ');
        $this->case('M1', '2026-10-01', '年次点検');
        $this->case('M1', '2025-06-01', '異音');

        $h = $this->planner()->hotspots();
        $this->assertCount(1, $h);
        $this->assertSame([3, 1], [$h[0]['count'], $h[0]['previous']]);
        $this->assertSame([2], array_column($h[0]['repeats'], 'count'));
    }

    public function test_effect_reports_fill_rate_and_downtime_can_be_added(): void
    {
        $c = $this->case('M1', '2026-12-20', '異音', ['days' => null, 'cost' => 1000]);
        $this->case('M1', '2026-12-21', '年次点検', ['days' => null]);       // 点検は故障に数えない
        $this->case('M1', '2026-11-01', '見積', ['status' => 'quote_only']);
        $this->case('M1', '2025-05-01', '停止', ['days' => 3]);

        $this->actingAs($this->user())->get('/maintenance/effect')->assertInertia(fn ($p) => $p->component('Maintenance/Effect')
            ->has('months', 12)->where('months.10.month', '2026-12')->where('months.10.failures', 1)->where('months.10.inspections', 1)
            ->where('current.days_filled', 0)->where('previous.days', 3)->has('missing', 1)->where('missing.0.id', $c->id));

        $this->put("/maintenance/downtime/{$c->id}", ['days' => 0.25])->assertSessionHasNoErrors();
        $this->assertSame(0.25, $c->fresh()->days);
        $this->put("/maintenance/downtime/{$c->id}", ['days' => 0])->assertSessionHasNoErrors(); // 止まらなかった（未入力とは別）
        $this->get('/maintenance/effect')->assertInertia(fn ($p) => $p->has('missing', 0)->where('current.days_filled', 1));

        $this->put("/cases/{$c->id}", ['machine_id' => 'M1', 'symptom' => '異音', 'days' => '０．５日', 'cost' => '１,０００円'])->assertSessionHasNoErrors();
        $this->assertSame([0.5, 1000], [$c->fresh()->days, $c->fresh()->cost]);
    }

    public function test_digest_is_sent_only_when_there_is_something_to_tell(): void
    {
        config(['navi.slack.webhook_url' => 'https://hooks.slack.test/x']);
        Http::fake(['hooks.slack.test/*' => Http::response('ok')]);
        $this->case('M1', '2025-12-01', '年次点検'); // まだ予定に登録していない機械は知らせない
        $this->artisan('navi:maintenance-digest')->assertSuccessful();
        Http::assertNothingSent();

        MaintenancePlan::create(['machine_id' => 'M1', 'title' => '定期点検', 'kind' => 'inspection', 'interval_months' => 12]);
        $this->artisan('navi:maintenance-digest', ['--dry-run' => true])->expectsOutputToContain('40日超過')->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan('navi:maintenance-digest')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r['text'], '期限切れ（1件）') && str_contains($r['text'], 'TruLaser M1'));
    }
}
