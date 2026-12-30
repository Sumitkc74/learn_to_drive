<?php

namespace Tests\Feature;

use App\Models\{AiUsageLog, PremiumChatTurn, User};
use App\Services\{AiUsage, Monitoring};
use App\Support\AiFailureReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Storage};
use Tests\TestCase;

/**
 * AI failure diagnostics + historical v2 reconciliation panel.
 *
 * New failures store only a plain-English category; historical raw
 * provider messages are reclassified at display time so neither a
 * real admin nor the read-only demo admin sees raw provider detail,
 * and failures recorded without a reason say so plainly.
 */
class AiFailureDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(bool $demo = false): User
    {
        return User::factory()->create([
            'role' => 'Admin', 'is_active' => true, 'is_demo' => $demo,
        ]);
    }

    public function test_failure_categories_are_plain_english_and_secret_free(): void
    {
        $cases = [
            'Gemini HTTP 429 RESOURCE_EXHAUSTED for asha@example.org key AIzaSyFAKEKEY1234567890'
                => 'AI quota or rate limit reached (HTTP 429). Try again later.',
            'cURL error 28: Operation timed out after 60002 milliseconds'
                => 'The AI request timed out. Try again.',
            'Chat unavailable (HTTP 503, finishReason , blockReason )'
                => 'The AI provider was unavailable (HTTP 503). Try again later.',
            'Empty response.'
                => 'The AI provider returned an invalid response. Try again.',
            'Chat unavailable (HTTP 200, finishReason MAX_TOKENS, blockReason none).'
                => 'The AI provider returned an invalid response (HTTP 200). Try again.',
            'Chat is not configured.'
                => 'The AI service is not configured on this server.',
            'Something odd happened upstream'
                => 'The AI request failed for an unknown reason.',
            'Daily AI limit reached for this feature. Try again tomorrow (Nepal time).'
                => 'Daily AI limit reached for this feature. Try again tomorrow (Nepal time).',
            'Chat unavailable (HTTP 503, finishReason , blockReason ) (after 1 retry).'
                => 'The AI provider was unavailable (HTTP 503) (after 1 retry). Try again later.',
        ];
        foreach ($cases as $raw => $expected) {
            $this->assertSame($expected, AiFailureReason::fromMessage($raw), $raw);
            $this->assertStringNotContainsString('asha@example.org', AiFailureReason::fromMessage($raw));
            $this->assertStringNotContainsString('AIzaSyFAKEKEY', AiFailureReason::fromMessage($raw));
        }
        // Historical rows: no reason recorded, and raw reasons shown
        // only as their category.
        $this->assertSame('No reason was recorded for this older failure.',
            AiFailureReason::display(null));
        $this->assertSame('No reason was recorded for this older failure.',
            AiFailureReason::display('  '));
        $this->assertSame('The AI request timed out. Try again.',
            AiFailureReason::display('Timeout for asha@example.org'));
    }

    public function test_scrub_removes_emails_keys_tokens_phones_and_query_strings(): void
    {
        $scrubbed = AiFailureReason::scrub(
            'Failed for asha@example.org / 9812345678 with Bearer abc.def-123 '
            .'api_key=AIzaSyFAKEKEY1234567890 see https://example.org/x?key=secretvalue'
        );
        foreach (['asha@example.org', '9812345678', 'abc.def-123',
                  'AIzaSyFAKEKEY', 'secretvalue'] as $secret) {
            $this->assertStringNotContainsString($secret, $scrubbed);
        }
        $clean = app(Monitoring::class)->sanitize([
            'message' => 'Provider rejected asha@example.org token=supersecretvalue',
        ]);
        $this->assertStringNotContainsString('asha@example.org', $clean['message']);
        $this->assertStringNotContainsString('supersecretvalue', $clean['message']);
    }

    public function test_new_failures_store_only_the_category(): void
    {
        $log = AiUsageLog::create([
            'day' => now('Asia/Kathmandu')->toDateString(), 'feature' => 'learner_chat',
            'provider' => 'gemini', 'model' => 'gemini-test', 'status' => 'pending',
        ]);
        app(AiUsage::class)->finish($log, false, null, 12,
            'HTTP 429 quota exceeded for asha@example.org AIzaSyFAKEKEY1234567890');
        $this->assertSame('AI quota or rate limit reached (HTTP 429). Try again later.',
            $log->fresh()->error);

        config(['pdf-translation.gemini_key' => 'fake-key']);
        Http::fake(['*' => Http::response([], 503)]);
        $learner = User::factory()->create(['is_active' => true, 'role' => 'PremiumUser']);
        $this->actingAs($learner)
            ->post(route('learn.premium.message'), ['message' => 'Explain a concept'])
            ->assertSessionHas('error');
        $turn = PremiumChatTurn::where('status', 'Failed')->firstOrFail();
        $this->assertSame('The AI provider was unavailable (HTTP 503) (after 1 retry). Try again later.',
            $turn->error);
        $this->assertSame($turn->error,
            AiUsageLog::where('status', 'failed')->latest('id')->value('error'));
    }

    public function test_dashboard_and_ai_usage_reclassify_historical_failures(): void
    {
        $learner = User::factory()->create([
            'name' => 'Asha Secretname', 'email' => 'asha.secret@example.org',
            'is_active' => true,
        ]);
        PremiumChatTurn::create([
            'user_id' => $learner->id, 'message' => 'My private question',
            'status' => 'Failed',
            'error' => 'Chat unavailable (HTTP 503) for asha.secret@example.org AIzaSyFAKEKEY1234567890',
        ]);
        PremiumChatTurn::create([
            'user_id' => $learner->id, 'message' => 'Older private question',
            'status' => 'Failed', 'error' => null,
        ]);
        AiUsageLog::create([
            'day' => now('Asia/Kathmandu')->toDateString(), 'feature' => 'learner_chat',
            'user_id' => $learner->id, 'provider' => 'gemini', 'model' => 'gemini-test',
            'status' => 'failed',
            'error' => 'HTTP 429 quota for asha.secret@example.org AIzaSyFAKEKEY1234567890',
        ]);
        AiUsageLog::create([
            'day' => now('Asia/Kathmandu')->toDateString(), 'feature' => 'learner_chat',
            'user_id' => $learner->id, 'provider' => 'gemini', 'model' => 'gemini-test',
            'status' => 'failed', 'error' => null,
        ]);

        // Dashboard lists are visitor-copy only for a demo admin
        // (DemoPrivacy / DemoAdminPrivacyTest): the real learner's
        // failures never reach the demo dashboard at all. The demo
        // admin's own visitor-copy failures do, reclassified and
        // with the message hidden — a legacy demo admin without a
        // demo session scopes to itself.
        $demoAdmin = $this->admin(demo: true);
        PremiumChatTurn::create([
            'user_id' => $demoAdmin->id, 'message' => 'Demo private question',
            'status' => 'Failed',
            'error' => 'Chat unavailable (HTTP 503) for asha.secret@example.org AIzaSyFAKEKEY1234567890',
        ]);
        PremiumChatTurn::create([
            'user_id' => $demoAdmin->id, 'message' => 'Older demo private question',
            'status' => 'Failed', 'error' => null,
        ]);

        foreach ([$demoAdmin, $this->admin()] as $viewer) {
            $this->actingAs($viewer)->get(route('adminDashboard'))->assertOk()
                ->assertSee('The AI provider was unavailable (HTTP 503). Try again later.')
                ->assertSee('No reason was recorded for this older failure.')
                ->assertDontSee('AIzaSyFAKEKEY')
                ->assertDontSee('Chat unavailable (HTTP 503) for');
            $this->get(route('admin.ai-usage'))->assertOk()
                ->assertSee('AI quota or rate limit reached (HTTP 429). Try again later.')
                ->assertSee('No reason was recorded for this older failure.')
                ->assertDontSee('AIzaSyFAKEKEY')
                ->assertDontSee('HTTP 429 quota for');
        }
        // Demo view hides every learner's own words and identity:
        // the real learner is absent from the dashboard list, and
        // masked on the AI usage page.
        $this->actingAs($demoAdmin)->get(route('adminDashboard'))->assertOk()
            ->assertSee('Message hidden in demo view.')
            ->assertDontSee('My private question')
            ->assertDontSee('Demo private question')
            ->assertDontSee('Asha Secretname')
            ->assertDontSee('asha.secret@example.org');
        $this->get(route('admin.ai-usage'))->assertOk()
            ->assertDontSee('Asha Secretname')
            ->assertDontSee('asha.secret@example.org');
    }

    public function test_historical_v2_reconciliation_panel_and_empty_history(): void
    {
        Storage::fake('local');
        config(['filesystems.disks.learning-content.bucket' => null]);

        // Demo read-only admin sees the panel, with no run controls.
        $this->actingAs($this->admin(demo: true))
            ->get(route('admin.chat-evaluation', ['dataset' => 'v2']))->assertOk()
            ->assertSee('Historical v2 reconciliation (29 Dec 2026)')
            ->assertSee('not a fresh run')
            ->assertSee('never blended')
            ->assertSee('Automatic keyword scorer (original)')
            ->assertSee('18/30')
            ->assertSee('Refusals 7/14')
            ->assertSee('Hallucination flags 11')
            ->assertSee('Human review (single-rater, not independent)')
            ->assertSee('28/30')
            ->assertSee('Improved offline scorer')
            ->assertSee('25/30')
            ->assertSee('18 full / 6 partial / 6 not correct')
            ->assertSee('Blind rubric re-score (same agent, not independent)')
            ->assertSee('Factual correctness')
            ->assertSee('27/30')
            ->assertSee('26/30 + 1 partial')
            ->assertSee('22/30 + 4 partial')
            ->assertSee('3/6 + 1 partial')
            ->assertSee('No archived v2 reports yet.')
            ->assertSee('No v2 evaluation report yet.')
            ->assertDontSee('id="runReal"', false);

        // The v2 panel never appears on the v1 page.
        $this->actingAs($this->admin())->get(route('admin.chat-evaluation'))->assertOk()
            ->assertDontSee('Historical v2 reconciliation')
            ->assertSee('No archived v1 reports yet.')
            ->assertSee('No v1 evaluation report yet.');
    }

    public function test_evaluation_report_row_errors_are_categorized(): void
    {
        Storage::fake('local');
        config(['filesystems.disks.learning-content.bucket' => null]);
        Storage::disk('local')->put('chat-evaluation/report.json', json_encode([
            'dataset_version' => 'v1', 'mode' => 'real-gemini', 'model' => 'gemini-test',
            'total' => 1, 'passed' => 0, 'grounded_correct_percent' => 0,
            'refusals_correct' => 0, 'refusals_total' => 0, 'hallucination_flags' => 1,
            'finished_at_nepal' => '27 Dec 2026 08:53 Nepal time',
            'rows' => [[
                'id' => 'bank-1', 'type' => 'bank', 'language' => 'en',
                'prompt' => 'Prompt', 'answer' => '',
                'error' => 'HTTP 429 quota for asha@example.org AIzaSyFAKEKEY1234567890',
                'pass' => false, 'hallucination' => true,
            ]],
        ]));
        $this->actingAs($this->admin(demo: true))->get(route('admin.chat-evaluation'))
            ->assertOk()
            ->assertSee('AI quota or rate limit reached (HTTP 429). Try again later.')
            ->assertDontSee('AIzaSyFAKEKEY')
            ->assertDontSee('asha@example.org');
    }
}
