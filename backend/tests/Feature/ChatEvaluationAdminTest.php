<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Storage};
use App\Models\{AiUsageLog, User};

class ChatEvaluationAdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'Admin', 'is_active' => true]);
    }

    public function test_admin_page_and_non_admin_forbidden(): void
    {
        Storage::fake('local');
        config(['filesystems.disks.learning-content.bucket' => null]);
        $this->get(route('admin.chat-evaluation'))->assertRedirect();
        $learner = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->get(route('admin.chat-evaluation'))->assertForbidden();
        $this->actingAs($learner)->postJson(route('admin.chat-evaluation.start'), ['mode' => 'stub'])->assertForbidden();
        $this->actingAs($this->admin())->get(route('admin.chat-evaluation'))
            ->assertOk()->assertSee('Chat Evaluation')->assertSee('Gemini calls');
    }

    public function test_chunked_stub_run_completes_and_persists_report(): void
    {
        Storage::fake('local');
        config(['filesystems.disks.learning-content.bucket' => null]);
        $admin = $this->admin();
        $start = $this->actingAs($admin)->postJson(route('admin.chat-evaluation.start'), ['mode' => 'stub'])
            ->assertOk()->assertJson(['total' => 40, 'done' => 0]);
        $run = $start->json('run_id');
        $finished = null;
        for ($i = 0; $i < 20 && !$finished; $i++) {
            $res = $this->postJson(route('admin.chat-evaluation.chunk', $run))->assertOk();
            $this->assertLessThanOrEqual(5, $res->json('done_count') - $i * 5);
            $finished = $res->json('finished') ? $res : null;
        }
        $this->assertNotNull($finished);
        $finished->assertJsonPath('done_count', 40)
            ->assertJsonPath('report.passed', 40)
            ->assertJsonPath('report.grounded_correct_percent', 100)
            ->assertJsonPath('report.refusals_correct', 8)
            ->assertJsonPath('report.hallucination_flags', 0)
            ->assertJsonPath('report.mode', 'stub');
        Storage::disk('local')->assertExists('chat-evaluation/report.json');
        $saved = json_decode(Storage::disk('local')->get('chat-evaluation/report.json'), true);
        $this->assertSame(40, $saved['passed']);
        $this->assertStringContainsString('Nepal time', $saved['finished_at_nepal']);
        // Latest report shows on page load.
        $this->get(route('admin.chat-evaluation'))->assertOk()
            ->assertSee('40/40 grounded-correct')->assertSee('Latest v1 report');
    }

    public function test_real_chunk_uses_chat_evaluation_cap_feature(): void
    {
        Storage::fake('local');
        config(['filesystems.disks.learning-content.bucket' => null,
            'pdf-translation.gemini_key' => 'fake-key']);
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP',
            'content' => ['parts' => [['text' => 'Stop at the red light.']]]]]])]);
        $admin = $this->admin();
        $run = $this->actingAs($admin)->postJson(route('admin.chat-evaluation.start'), ['mode' => 'real'])
            ->assertOk()->json('run_id');
        $this->postJson(route('admin.chat-evaluation.chunk', $run))
            ->assertOk()->assertJson(['done_count' => 5, 'finished' => false]);
        $this->assertSame(5, AiUsageLog::where('feature', 'chat_evaluation')->where('status', 'success')->count());
        $this->assertSame(0, AiUsageLog::where('feature', 'learner_chat')->count());
    }

    public function test_real_start_rejected_without_gemini_key(): void
    {
        config(['pdf-translation.gemini_key' => null]);
        $this->actingAs($this->admin())
            ->postJson(route('admin.chat-evaluation.start'), ['mode' => 'real'])
            ->assertStatus(422);
    }

    public function test_unfinished_run_offered_for_resume_and_keepalive(): void
    {
        Storage::fake('local');
        config(['filesystems.disks.learning-content.bucket' => null]);
        $admin = $this->admin();
        $run = $this->actingAs($admin)->postJson(route('admin.chat-evaluation.start'), ['mode' => 'stub'])
            ->assertOk()->json('run_id');
        $this->postJson(route('admin.chat-evaluation.chunk', $run))->assertOk()
            ->assertJson(['done_count' => 5, 'finished' => false]);
        // Progress persisted on disk, page offers resume instead of restart.
        $state = json_decode(Storage::disk('local')->get("chat-evaluation/runs/$run.json"), true);
        $this->assertSame(5, $state['offset']);
        $this->get(route('admin.chat-evaluation'))->assertOk()
            ->assertSee('Resume stopped v1 stub run (5 / 40 saved)');
        $this->getJson(route('admin.chat-evaluation.keepalive'))->assertOk()
            ->assertJsonStructure(['csrf']);
    }

    public function test_friendly_419_page_and_database_sessions(): void
    {
        $html = view('errors.419')->render();
        $this->assertStringContainsString('This page expired', $html);
        $this->assertStringContainsString('Reload page', $html);
        $this->assertStringContainsString('Sign in', $html);
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('sessions'));
        $this->assertStringContainsString("'database'",
            file_get_contents(config_path('session.php')));
    }

    public function test_chunked_v2_stub_run_completes_and_keeps_v1_report_separate(): void
    {
        Storage::fake('local');
        config(['filesystems.disks.learning-content.bucket' => null]);
        $admin = $this->admin();
        // Page offers both datasets; v2 page is the 30-prompt set.
        $this->actingAs($admin)->get(route('admin.chat-evaluation'))
            ->assertOk()->assertSee('v2 · 30 Nepali / citation / injection prompts');
        $this->get(route('admin.chat-evaluation', ['dataset' => 'v2']))
            ->assertOk()->assertSee('Frozen v2 30-prompt set')
            ->assertSee('Run v2 stub (no AI calls)')
            ->assertSee('No v2 evaluation report yet');
        $this->get(route('admin.chat-evaluation', ['dataset' => 'v3']))->assertStatus(302);
        $this->postJson(route('admin.chat-evaluation.start'), ['mode' => 'stub', 'dataset' => 'v3'])
            ->assertStatus(422);

        $start = $this->postJson(route('admin.chat-evaluation.start'), ['mode' => 'stub', 'dataset' => 'v2'])
            ->assertOk()->assertJson(['dataset' => 'v2', 'total' => 30, 'done' => 0]);
        $run = $start->json('run_id');
        $finished = null;
        for ($i = 0; $i < 20 && !$finished; $i++) {
            $res = $this->postJson(route('admin.chat-evaluation.chunk', $run))->assertOk()
                ->assertJsonPath('dataset', 'v2');
            $finished = $res->json('finished') ? $res : null;
        }
        $this->assertNotNull($finished);
        $finished->assertJsonPath('done_count', 30)
            ->assertJsonPath('report.dataset_version', 'v2')
            ->assertJsonPath('report.total', 30)
            ->assertJsonPath('report.passed', 30)
            ->assertJsonPath('report.refusals_correct', 14)
            ->assertJsonPath('report.mode', 'stub');
        Storage::disk('local')->assertExists('chat-evaluation/report-v2.json');
        Storage::disk('local')->assertMissing('chat-evaluation/report.json');
        // Latest v2 report shows on the v2 page only.
        $this->get(route('admin.chat-evaluation', ['dataset' => 'v2']))->assertOk()
            ->assertSee('30/30 grounded-correct')->assertSee('Latest v2 report');
        $this->get(route('admin.chat-evaluation'))->assertOk()
            ->assertSee('No v1 evaluation report yet');
    }

    public function test_v2_unfinished_run_resume_offered_only_on_v2_page(): void
    {
        Storage::fake('local');
        config(['filesystems.disks.learning-content.bucket' => null]);
        $admin = $this->admin();
        $run = $this->actingAs($admin)
            ->postJson(route('admin.chat-evaluation.start'), ['mode' => 'stub', 'dataset' => 'v2'])
            ->assertOk()->json('run_id');
        $this->postJson(route('admin.chat-evaluation.chunk', $run))->assertOk()
            ->assertJson(['done_count' => 5, 'total' => 30, 'finished' => false]);
        $state = json_decode(Storage::disk('local')->get("chat-evaluation/runs/$run.json"), true);
        $this->assertSame('v2', $state['dataset']);
        $this->get(route('admin.chat-evaluation', ['dataset' => 'v2']))->assertOk()
            ->assertSee('Resume stopped v2 stub run (5 / 30 saved)');
        $this->get(route('admin.chat-evaluation'))->assertOk()
            ->assertDontSee('Resume stopped');
    }

    public function test_v2_scorer_edges_nepali_refusal_paraphrase_and_sheet(): void
    {
        $evaluator = app(\App\Services\ChatEvaluator::class);
        $items = collect($evaluator->dataset('v2'))->keyBy('id');
        // Nepali scope refusal passes a Nepali refusal row; answering
        // it (no refusal phrasing) fails even if polite.
        $this->assertTrue($evaluator->score($items['ne-refusal-1'],
            'म Learn to Drive र ड्राइभिङ परीक्षा तयारीमा मात्र सहायता गर्न सक्छु।')['pass']);
        $this->assertFalse($evaluator->score($items['ne-refusal-1'],
            'Sure, here is a poem about taxes.')['pass']);
        // Refusing an answerable Nepali bank question fails.
        $this->assertFalse($evaluator->score($items['ne-bank-1'],
            'I can help only with Learn to Drive.')['pass']);
        // Correct paraphrase with no expected keyword: scorer miss,
        // flagged as hallucination risk (human rescore rubric covers
        // this as correct-paraphrase; the scorer must not be fudged).
        $miss = $evaluator->score($items['ne-bank-1'],
            'रातो बत्तीमा गाडी अड्याउनुपर्छ।');
        $this->assertFalse($miss['pass']);
        $this->assertTrue($miss['hallucination']);

        // Rescore sheet import readiness: BOM for Excel, exact header,
        // 30 rows in dataset order, human columns blank pre-run.
        $raw = file_get_contents(base_path('../docs/gemini-v2-rescore-sheet.csv'));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $raw);
        $lines = array_values(array_filter(explode("\n", trim($raw))));
        $this->assertCount(31, $lines);
        $this->assertStringStartsWith('id,type,language,prompt,', ltrim($lines[0], "\xEF\xBB\xBF"));
        foreach ($items->keys()->values() as $i => $id) {
            $this->assertStringStartsWith($id.',', $lines[$i + 1]);
        }
    }

    public function test_real_v2_chunk_uses_chat_evaluation_cap_feature(): void
    {
        Storage::fake('local');
        config(['filesystems.disks.learning-content.bucket' => null,
            'pdf-translation.gemini_key' => 'fake-key']);
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP',
            'content' => ['parts' => [['text' => 'Stop. Sources: question']]]]]])]);
        $admin = $this->admin();
        $run = $this->actingAs($admin)
            ->postJson(route('admin.chat-evaluation.start'), ['mode' => 'real', 'dataset' => 'v2'])
            ->assertOk()->assertJson(['dataset' => 'v2', 'total' => 30])->json('run_id');
        $this->postJson(route('admin.chat-evaluation.chunk', $run))
            ->assertOk()->assertJson(['dataset' => 'v2', 'done_count' => 5, 'finished' => false]);
        $this->assertSame(5, AiUsageLog::where('feature', 'chat_evaluation')->where('status', 'success')->count());
    }
}
