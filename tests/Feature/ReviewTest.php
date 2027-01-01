<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\TroubleCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['navi.slack.webhook_url' => 'https://hooks.slack.test/x']);
        Http::fake(['hooks.slack.test/*' => Http::response('ok')]);
        $this->admin = $this->user(admin: true);
        Machine::factory()->create(['id' => 'M1']);
        Machine::factory()->create(['id' => 'M2']);
    }

    private function pending(array $attrs = []): TroubleCase
    {
        return TroubleCase::factory()->pending()->create(['machine_id' => 'M1', ...$attrs]);
    }

    public function test_all_pending_cases_are_reachable_through_pages(): void
    {
        TroubleCase::factory()->pending()->count(35)->create(['machine_id' => 'M1']);

        $this->actingAs($this->admin)->get('/review')
            ->assertInertia(fn ($p) => $p->has('cases.data', 30)->where('cases.total', 35)->where('cases.last_page', 2));
        $this->get('/review?page=2')->assertInertia(fn ($p) => $p->has('cases.data', 5));
        $this->get('/review?page=9')->assertRedirect('/review?page=2'); // 最後のページを処理し終えたとき
    }

    public function test_same_day_cases_are_flagged_and_filterable(): void
    {
        $existing = TroubleCase::factory()->create(['machine_id' => 'M1', 'date' => '2024-03-15', 'symptom' => '既存']);
        TroubleCase::factory()->create(['machine_id' => 'M2', 'date' => '2024-03-16']);
        $dup = $this->pending(['date' => '2024-03-15']);
        $new = $this->pending(['date' => '2024-03-16']); // 別の機械の同じ日は重複ではない
        $undated = $this->pending(['date' => null]);

        $this->actingAs($this->admin)->get('/review?dup=only')->assertInertia(fn ($p) => $p
            ->has('cases.data', 1)->where('cases.data.0.id', $dup->id)
            ->where('cases.data.0.same_day.0.id', $existing->id)->where('dupCount', 1));
        $this->get('/review?dup=none')->assertInertia(fn ($p) => $p->has('cases.data', 2)
            ->where('cases.data', fn ($d) => collect($d)->pluck('id')->sort()->values()->all() === collect([$new->id, $undated->id])->sort()->values()->all()
                && collect($d)->every(fn ($c) => count($c['same_day']) === 0)));
        $this->get('/review?machine=M2')->assertInertia(fn ($p) => $p->has('cases.data', 0));
    }

    public function test_bulk_approve_sends_one_slack_message_and_skips_handled_cases(): void
    {
        $a = $this->pending();
        $b = $this->pending(['machine_id' => 'M2']);
        $rejected = $this->pending(['review_status' => TroubleCase::REVIEW_REJECTED]);

        $this->actingAs($this->admin)->post('/review/bulk', ['decision' => 'approve', 'ids' => [$a->id, $b->id, $rejected->id]])
            ->assertRedirect()->assertSessionHas('success', '2件を承認して対応履歴に反映しました');

        $this->assertSame(TroubleCase::REVIEW_PUBLISHED, $a->fresh()->review_status);
        $this->assertSame(TroubleCase::REVIEW_PUBLISHED, $b->fresh()->review_status);
        $this->assertSame(TroubleCase::REVIEW_REJECTED, $rejected->fresh()->review_status);
        $this->assertNotNull($a->fresh()->slack_notified_at);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r['text'], '2件登録されました'));
    }

    public function test_bulk_reject_does_not_notify(): void
    {
        $a = $this->pending();
        $this->actingAs($this->admin)->post('/review/bulk', ['decision' => 'reject', 'ids' => [$a->id]])->assertRedirect();
        $this->assertSame(TroubleCase::REVIEW_REJECTED, $a->fresh()->review_status);
        Http::assertNothingSent();
        $this->post('/review/bulk', ['decision' => 'reject', 'ids' => [$a->id]])->assertSessionHas('error');
    }

    public function test_bulk_is_admin_only(): void
    {
        $a = $this->pending();
        $this->actingAs($this->user())->post('/review/bulk', ['decision' => 'approve', 'ids' => [$a->id]])->assertForbidden();
        $this->assertSame(TroubleCase::REVIEW_PENDING, $a->fresh()->review_status);
    }

    public function test_merge_moves_only_missing_links_to_existing_case(): void
    {
        $existing = TroubleCase::factory()->create(['machine_id' => 'M1', 'symptom' => '既存の症状', 'report_url' => null, 'quote_url' => 'https://q/old']);
        $dup = $this->pending(['report_url' => 'https://r/new', 'quote_url' => 'https://q/new']);

        $this->actingAs($this->admin)->post("/review/{$dup->id}", ['decision' => 'merge', 'merge_into' => $existing->id])->assertRedirect();

        $existing->refresh();
        $this->assertSame(['既存の症状', 'https://r/new', 'https://q/old'], [$existing->symptom, $existing->report_url, $existing->quote_url]);
        $this->assertSame(TroubleCase::REVIEW_REJECTED, $dup->fresh()->review_status);
        Http::assertNothingSent();

        // 別の機械の履歴にはまとめられない
        $other = TroubleCase::factory()->create(['machine_id' => 'M2']);
        $this->post("/review/{$dup->id}", ['decision' => 'merge', 'merge_into' => $other->id])->assertNotFound();
    }

    public function test_editing_returns_to_the_same_filtered_page(): void
    {
        $a = $this->pending();
        $this->actingAs($this->admin)->get('/review?machine=M1')->assertOk();
        $this->put("/cases/{$a->id}", ['machine_id' => 'M1', 'date' => '2024-01-01', 'symptom' => '修正'])->assertRedirect('/review?machine=M1');
    }
}
