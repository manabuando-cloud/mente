<?php

namespace Tests\Feature;

use App\Models\Check;
use App\Models\CheckItem;
use App\Models\CheckResult;
use App\Models\Machine;
use App\Models\MaintenancePlan;
use App\Models\TroubleCase;
use App\Services\CheckMonitor;
use App\Services\CheckSuggester;
use App\Services\MaintenancePlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CheckTest extends TestCase
{
    use RefreshDatabase;

    private Machine $machine;

    private CheckItem $air;

    private CheckItem $oil;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-12 00:00:00');
        Storage::fake('public');
        config(['navi.slack.webhook_url' => 'https://hooks.slack.test/x']);
        Http::fake(['hooks.slack.test/*' => Http::response('ok')]);
        $this->machine = Machine::factory()->create(['id' => 'M1', 'model' => 'TruBend', 'check_interval_days' => 1]);
        $this->air = CheckItem::create(['machine_id' => 'M1', 'label' => 'エア圧', 'type' => 'number', 'unit' => 'MPa', 'min' => 0.5, 'max' => 0.7, 'position' => 0]);
        $this->oil = CheckItem::create(['machine_id' => 'M1', 'label' => '油漏れ', 'type' => 'ok', 'position' => 1]);
    }

    private function answers(string $air = '0.6', ?string $oil = '1', array $comments = []): array
    {
        return [
            'inspector' => '山田', 'photo' => UploadedFile::fake()->image('p.jpg'),
            'results' => [
                $this->air->id => ['value' => $air, 'comment' => $comments['air'] ?? ''],
                $this->oil->id => ['ok' => $oil ?? '', 'comment' => $comments['oil'] ?? ''],
            ],
        ];
    }

    public function test_records_check_with_time_and_qr(): void
    {
        $this->actingAs($this->user());
        $this->get('/checks/M1?k='.CheckMonitor::qrToken('M1'))->assertInertia(fn ($p) => $p->component('Checks/Form')->has('items', 2)
            ->missing('items.0.min')->missing('items.0.max')); // 正常範囲は入力する人に見せない
        $this->travel(40)->seconds();
        $this->post('/checks/M1', $this->answers('０．６'))->assertRedirect('/checks/M1/history')->assertSessionHasNoErrors();

        $check = Check::sole();
        $this->assertSame([40, true, '山田'], [$check->seconds, $check->via_qr, $check->inspector]);
        $this->assertSame(0.6, $check->results()->where('check_item_id', $this->air->id)->sole()->value);
        Storage::disk('public')->assertExists($check->photo_path);
        $this->assertSame([], app(CheckMonitor::class)->doubts($check));
        $this->assertSame('done', app(CheckMonitor::class)->machines()[0]['state']);
        Http::assertNothingSent();
    }

    public function test_every_item_photo_and_abnormal_comment_are_required(): void
    {
        $this->actingAs($this->user())->get('/checks/M1');
        $this->post('/checks/M1', [...$this->answers(), 'photo' => null])->assertSessionHasErrors('photo');
        $this->post('/checks/M1', $this->answers(oil: null))->assertSessionHasErrors("results.{$this->oil->id}.ok");
        $this->post('/checks/M1', $this->answers(air: ''))->assertSessionHasErrors("results.{$this->air->id}.value");
        $this->post('/checks/M1', $this->answers(oil: '0'))->assertSessionHasErrors("results.{$this->oil->id}.comment");
        $this->post('/checks/M1', $this->answers(air: '0.3'))->assertSessionHasErrors("results.{$this->air->id}.comment");
        $this->assertStringNotContainsString('0.5', session('errors')->first()); // 範囲を教えると合わせて書けてしまう
        $this->assertSame(0, Check::count());
    }

    public function test_abnormality_is_notified_and_resolution_is_visible_to_inspector(): void
    {
        $this->actingAs($this->user())->get('/checks/M1');
        $this->post('/checks/M1', $this->answers('0.3', '1', ['air' => '元圧が低い']))->assertSessionHasNoErrors();
        Http::assertSent(fn ($r) => str_contains($r['text'], 'エア圧：0.3MPa 元圧が低い'));

        $this->get('/checks')->assertInertia(fn ($p) => $p->has('findings', 1)->where('findings.0.range', '0.5〜0.7MPa'));
        $result = CheckResult::where('ok', false)->sole();
        $this->put("/check-results/{$result->id}/resolve", [])->assertSessionHasErrors('resolution');
        $this->put("/check-results/{$result->id}/resolve", ['resolution' => 'レギュレーターを調整'])->assertSessionHasNoErrors();
        $this->get('/checks')->assertInertia(fn ($p) => $p->has('findings', 0));
        $this->get('/checks/M1/history')->assertInertia(fn ($p) => $p->where('checks.0.results.0.resolution', 'レギュレーターを調整')->where('checks.0.doubts', []));
    }

    public function test_board_shows_each_day_in_japan_time(): void
    {
        $this->actingAs($this->user());
        $this->travelTo(now()->parse('2027-01-11T15:30:00Z')); // 日本では 1/12 の 0:30
        $this->post('/checks/M1', $this->answers('0.6', '0', ['oil' => '床に油']))->assertSessionHasNoErrors();
        $this->travelTo(now()->parse('2027-01-13T01:00:00Z'));

        $this->get('/checks/board')->assertInertia(fn ($p) => $p->component('Checks/Board')->has('days', 10)
            ->where('days.9.label', '1/13')->where('days.9.weekday', '水')
            ->where('machines.0.cells.9', null)->where('machines.0.cells.8', ['ng' => 1, 'inspector' => '山田'])->where('machines.0.cells.7', null)
            ->where('openCount', 1)->has('findings', 1));
    }

    public function test_doubtful_checks_are_shown_only_to_admins(): void
    {
        $this->actingAs($this->user());
        foreach (range(1, 5) as $i) {
            $this->get('/checks/M1'); // QRなし・すぐ送信・毎回同じ値
            $this->post('/checks/M1', $this->answers())->assertSessionHasNoErrors();
            $this->travel(1)->days();
        }
        $this->get('/checks/M1/history')->assertInertia(fn ($p) => $p->where('checks.0.doubts', [])->where('trends.0.stuck', false)->has('trends.0.points', 5));
        $this->actingAs($this->user(admin: true))->get('/checks/M1/history')->assertInertia(fn ($p) => $p->has('checks.0.doubts', 2)->where('trends.0.stuck', true));
    }

    public function test_photo_item_changes_day_by_day(): void
    {
        $items = CheckItem::all();
        $today = app(CheckMonitor::class)->photoItem($items, 'M1')->id;
        $this->travel(1)->days();
        $this->assertNotSame($today, app(CheckMonitor::class)->photoItem($items, 'M1')->id);
    }

    public function test_setup_keeps_history_of_removed_items_and_is_admin_only(): void
    {
        $body = ['interval_days' => 7, 'items' => [['id' => $this->air->id, 'label' => 'エア圧', 'type' => 'number', 'unit' => 'MPa', 'min' => '0.4', 'max' => null], ['label' => '異音', 'type' => 'ok']]];
        $this->actingAs($this->user())->put('/checks/M1/setup', $body)->assertForbidden();
        $this->actingAs($this->user(admin: true))->put('/checks/M1/setup', $body)->assertRedirect('/checks')->assertSessionHasNoErrors();

        $this->assertSame(['エア圧', '異音'], CheckItem::where('active', true)->orderBy('position')->pluck('label')->all());
        $this->assertFalse($this->oil->fresh()->active);
        $this->assertSame([7, 0.4, null], [$this->machine->fresh()->check_interval_days, $this->air->fresh()->min, $this->air->fresh()->max]);
        $this->put('/checks/M1/setup', ['interval_days' => 1, 'items' => []])->assertSessionHasErrors('items');
        $this->get('/checks/M1/setup')->assertOk();
        config(['app.url' => 'https://navi.example']);
        $this->get('/checks/qr')->assertInertia(fn ($p) => $p->where('machines.0.url', 'https://navi.example/checks/M1?k='.CheckMonitor::qrToken('M1')));
    }

    public function test_items_are_suggested_from_past_failures(): void
    {
        $case = fn (string $symptom, string $date) => TroubleCase::factory()->create(['machine_id' => 'M1', 'symptom' => $symptom, 'date' => $date, 'cause' => null]);
        $case('正面下部から油漏れがする', '2025-01-01');
        $case('オイルがにじんでいる', '2026-01-01');
        $case('金型交換時にエアー圧力エラー発生', '2026-02-01');
        $case('年次点検。油漏れを確認', '2026-03-01'); // 点検の記録は数えない
        $case('CPU基板の故障', '2026-04-01');            // 見ても分からない

        $s = app(CheckSuggester::class)->for($this->machine);
        $this->assertSame([['油漏れ', 2], ['エア圧', 1]], array_map(fn ($x) => [$x['label'], $x['count']], $s));
        $this->assertCount(3, app(CheckSuggester::class)->for(Machine::factory()->create())); // 記録が無ければ一般的な項目
    }

    public function test_old_photos_are_pruned_except_abnormal_ones(): void
    {
        $this->actingAs($this->user())->post('/checks/M1', $this->answers());
        $this->post('/checks/M1', $this->answers('0.6', '0', ['oil' => '床に油']));
        $this->travel(91)->days();
        $this->artisan('navi:prune-check-photos')->expectsOutputToContain('1枚')->assertSuccessful();
        $this->assertSame([null, true], [Check::first()->photo_path, Check::latest('id')->first()->photo_path !== null]);
    }

    public function test_booked_plan_is_not_overdue_and_contract_end_is_notified(): void
    {
        $plan = MaintenancePlan::create(['machine_id' => 'M1', 'title' => '定期点検', 'kind' => 'inspection', 'interval_months' => 12, 'last_done_on' => '2025-12-01']);
        $this->actingAs($this->user(admin: true))->put("/maintenance/plans/{$plan->id}", ['title' => '定期点検', 'interval_months' => 12, 'arrangement' => 'contract', 'contract_until' => '2027-02-28'])->assertSessionHasNoErrors();
        $state = fn () => app(MaintenancePlanner::class)->schedule()[0];
        $this->assertSame(['overdue', true], [$state()['state'], $state()['contract_ending']]);

        $this->post("/maintenance/plans/{$plan->id}/book", ['booked_on' => '2027-01-20'])->assertSessionHasNoErrors();
        $this->assertSame('booked', $state()['state']);
        $this->artisan('navi:maintenance-digest')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r['text'], '保守契約の更新時期') && str_contains($r['text'], 'まだ1回もなし') && ! str_contains($r['text'], '期限切れ'));

        $this->travelTo('2027-01-25 00:00:00'); // 予定日を過ぎたのに記録が無い
        $this->assertSame(['overdue', true], [$state()['state'], $state()['booking_missed']]);
        $this->post("/maintenance/plans/{$plan->id}/done", ['done_on' => '2027-01-19']);
        $this->assertSame(['ok', null], [$state()['state'], $state()['booked_on']]);
    }
}
