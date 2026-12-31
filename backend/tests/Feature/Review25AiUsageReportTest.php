<?php
namespace Tests\Feature;

use App\Models\{AiUsageLog, User};
use App\Services\AiUsageReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Review 25 (6): latency/retry/cost aggregates from existing logs. */
class Review25AiUsageReportTest extends TestCase
{
    use RefreshDatabase;

    private function log(array $overrides = []): AiUsageLog
    {
        return AiUsageLog::create(array_merge([
            'day' => now('Asia/Kathmandu')->toDateString(), 'feature' => 'learner_chat',
            'provider' => 'gemini', 'model' => 'gemini-test', 'status' => 'success',
            'attempts' => 1, 'input_chars' => 10, 'prompt_tokens' => 100,
            'completion_tokens' => 50, 'total_tokens' => 150, 'duration_ms' => 1000,
        ], $overrides));
    }

    public function test_aggregates_latency_retries_tokens_and_unknown_cost(): void
    {
        config(['ai-usage.pricing' => []]);
        $this->log(['duration_ms' => 1000, 'attempts' => 1]);
        $this->log(['duration_ms' => 3000, 'attempts' => 2]); // one retry
        $this->log(['status' => 'failed', 'duration_ms' => 2000, 'attempts' => 2,
            'prompt_tokens' => null, 'completion_tokens' => null, 'total_tokens' => null]);
        $this->log(['status' => 'blocked', 'duration_ms' => null, 'attempts' => 1,
            'prompt_tokens' => null, 'completion_tokens' => null, 'total_tokens' => null]);
        $this->log(['feature' => 'translation', 'duration_ms' => 500]);
        $this->log(['day' => now('Asia/Kathmandu')->subDays(30)->toDateString()]); // outside window

        $report = app(AiUsageReport::class)->report(7);
        $t = $report['totals'];
        $this->assertSame(5, $t['calls']);
        $this->assertSame(3, $t['success']);
        $this->assertSame(1, $t['failed']);
        $this->assertSame(1, $t['blocked']);
        $this->assertSame(0.75, $t['success_rate']);
        $this->assertSame(4, $t['latency_ms']['samples']);
        $this->assertSame(1625, $t['latency_ms']['avg']);
        $this->assertSame(3000, $t['latency_ms']['p95']);
        $this->assertSame(3000, $t['latency_ms']['max']);
        $this->assertSame(7, $t['provider_attempts']);
        $this->assertSame(2, $t['retries']);
        $this->assertSame(450, $t['total_tokens']);
        $this->assertSame(150, $t['tokens_per_success']);
        $this->assertNull($t['estimated_cost_usd'], 'no configured price: cost is unknown, never invented');
        $this->assertSame(0.0, $t['cost_coverage']);
        $this->assertCount(2, $report['by_feature']);
        $this->assertCount(1, $report['by_day']);

        $chatOnly = app(AiUsageReport::class)->report(7, 'learner_chat');
        $this->assertSame(4, $chatOnly['totals']['calls']);
    }

    public function test_cost_uses_only_configured_pricing_with_coverage(): void
    {
        // $1 per 1M input, $2 per 1M output for the test model only.
        config(['ai-usage.pricing' => ['gemini-test' => [1.0, 2.0]]]);
        $this->log(['prompt_tokens' => 1_000_000, 'completion_tokens' => 500_000, 'total_tokens' => 1_500_000]);
        $this->log(['model' => 'unpriced-model']);
        $t = app(AiUsageReport::class)->report(7)['totals'];
        $this->assertSame(2.0, $t['estimated_cost_usd']); // 1*1 + 0.5*2
        $this->assertSame(0.5, $t['cost_coverage'], 'half the token rows had no configured price');
    }

    public function test_admin_json_report_and_command_spend_no_quota(): void
    {
        $this->log();
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $learner = User::factory()->create(['role' => 'User', 'is_active' => true]);
        $this->actingAs($learner)->getJson(route('admin.ai-usage.report'))->assertForbidden();
        $this->actingAs($admin)->getJson(route('admin.ai-usage.report', ['days' => 7]))
            ->assertOk()->assertJsonPath('totals.calls', 1)
            ->assertJsonPath('totals.estimated_cost_usd', null);
        $this->actingAs($admin)->get(route('admin.ai-usage'))->assertOk()
            ->assertViewHas('aiReport', fn ($report) => $report['totals']['calls'] === 1);
        $this->artisan('ai:usage-report', ['--days' => 7])->assertSuccessful()
            ->expectsOutputToContain('unknown (no AI_PRICING_JSON configured)');
    }
}
