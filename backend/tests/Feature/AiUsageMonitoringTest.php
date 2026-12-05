<?php
namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Models\User;
use App\Services\AiUsage;
use App\Services\AiUsageLimitException;
use App\Services\ContentAiBudget;
use App\Services\LearnerChat;
use App\Services\PdfTextTranslator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiUsageMonitoringTest extends TestCase
{
    use RefreshDatabase;

    private function geminiOk(string $text = 'Answer'): array
    {
        return [
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => $text]]]]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5, 'totalTokenCount' => 15],
        ];
    }

    public function test_learner_chat_logs_user_model_tokens_and_success(): void
    {
        config(['pdf-translation.gemini_key' => 'test-key', 'premium.chat_model' => 'gemini-3.5-flash']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiOk())]);
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->assertSame('Answer', app(LearnerChat::class)->answer('hello', collect(), collect()));
        $log = AiUsageLog::sole();
        $this->assertSame(['learner_chat', $user->id, 'gemini-3.5-flash', 'success', 15],
            [$log->feature, $log->user_id, $log->model, $log->status, $log->total_tokens]);
        $this->assertSame(now('Asia/Kathmandu')->toDateString(), $log->day->toDateString());
    }

    public function test_global_cap_blocks_before_provider_call_and_logs_blocked(): void
    {
        config(['pdf-translation.gemini_key' => 'test-key', 'premium.chat_model' => 'gemini-3.5-flash',
            'ai-usage.features.learner_chat.global_daily' => 1]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiOk())]);
        $this->actingAs(User::factory()->create());
        app(LearnerChat::class)->answer('one', collect(), collect());
        try {
            app(LearnerChat::class)->answer('two', collect(), collect());
            $this->fail('Expected cap exception');
        } catch (AiUsageLimitException) {
        }
        Http::assertSentCount(1);
        $this->assertSame(1, AiUsageLog::where('status', 'blocked')->count());
    }

    public function test_failed_translation_does_not_burn_cap(): void
    {
        config(['pdf-translation.driver' => 'gemini', 'pdf-translation.gemini_key' => 'test-key',
            'pdf-translation.gemini_model' => 'gemini-3.5-flash',
            'ai-usage.features.translation.per_user_daily' => 1,
            'ai-usage.features.translation.global_daily' => 10]);
        Http::fakeSequence('generativelanguage.googleapis.com/*')
            ->push(['error' => ['message' => 'busy']], 503)
            ->push($this->geminiOk('Translated'));
        $this->actingAs(User::factory()->create(['role' => 'Admin']));
        try {
            app(PdfTextTranslator::class)->translate('Stop', 'en', 'ne');
            $this->fail('Expected provider failure');
        } catch (\RuntimeException) {
        }
        $this->assertSame('Translated', app(PdfTextTranslator::class)->translate('Stop', 'en', 'ne'));
        $this->assertSame(['failed', 'success'], AiUsageLog::orderBy('id')->pluck('status')->all());
    }

    public function test_screening_budget_refund(): void
    {
        config(['content-screening.daily_limit' => 1]);
        $budget = app(ContentAiBudget::class);
        $this->assertTrue($budget->reserve());
        $this->assertFalse($budget->reserve());
        $budget->refund($budget->day());
        $this->assertTrue($budget->reserve());
        $this->assertSame(1, (int) DB::table('content_ai_usage')->value('requests'));
    }

    public function test_admin_usage_page_shows_totals_and_alert_and_is_admin_only(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        config(['ai-usage.features.translation.global_daily' => 10]);
        foreach (range(1, 8) as $i) {
            AiUsageLog::create(['day' => app(AiUsage::class)->day(), 'feature' => 'translation',
                'user_id' => $admin->id, 'provider' => 'gemini', 'model' => 'gemini-3.5-flash',
                'status' => 'success', 'total_tokens' => 15]);
        }
        $this->actingAs(User::factory()->create(['role' => 'User']))
            ->get(route('admin.ai-usage'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.ai-usage'))->assertOk()
            ->assertSee('AI Usage')->assertSee('AI usage alert: translation')
            ->assertSee('gemini-3.5-flash')->assertSee($admin->email);
    }

    public function test_guest_cannot_reach_ai_endpoints(): void
    {
        $this->postJson(route('questionTranslation'))->assertUnauthorized();
        $this->postJson('/admin/ai-chat', ['message' => 'hi'])->assertUnauthorized();
    }
}
