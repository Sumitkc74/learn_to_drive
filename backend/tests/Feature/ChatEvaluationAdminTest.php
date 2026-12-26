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
            ->assertSee('40/40 grounded-correct')->assertSee('Latest report');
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
            ->assertSee('Resume stopped stub run (5 / 40 saved)');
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
}
