<?php

namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Models\User;
use App\Services\AiHealth;
use App\Services\Monitoring;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AI health consistency: configured vs degraded from recorded
 * failures, identical on Health, Settings and Chat Evaluation.
 */
class AiHealthConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private function log(string $status, $at, string $provider = 'gemini'): void
    {
        AiUsageLog::create([
            'day' => now('Asia/Kathmandu')->toDateString(),
            'feature' => 'learner_chat', 'provider' => $provider,
            'model' => 'gemini-test', 'status' => $status,
            'error' => $status === 'failed' ? 'HTTP 503 from provider' : null,
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'Admin', 'is_active' => true]);
    }

    public function test_not_configured_even_with_recorded_failures(): void
    {
        config(['pdf-translation.gemini_key' => null]);
        $this->log('failed', now()->subHour());
        $status = app(AiHealth::class)->status();
        $this->assertSame('not_configured', $status['state']);
        $this->assertSame('Not configured', $status['label']);
    }

    public function test_configured_with_no_calls_is_configured_but_unproven(): void
    {
        config(['pdf-translation.gemini_key' => 'fake-key']);
        $status = app(AiHealth::class)->status();
        $this->assertSame('configured', $status['state']);
        $this->assertStringContainsString('unproven', $status['detail']);
    }

    public function test_latest_failure_degrades_every_admin_surface(): void
    {
        config(['pdf-translation.gemini_key' => 'fake-key']);
        $this->log('success', now()->subHours(3));
        $this->log('failed', now()->subHour());

        $status = app(AiHealth::class)->status();
        $this->assertSame('degraded', $status['state']);
        $this->assertSame(1, $status['failures_24h']);
        $this->assertSame(1, $status['successes_24h']);

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.health'))->assertOk()
            ->assertSee('Gemini (study chat / translation)')
            ->assertSee('Degraded — configured, recent failures')
            ->assertDontSee('fake-key');
        $this->get(route('appSettings'))->assertOk()
            ->assertSee('Degraded — configured, recent failures');
        $this->get(route('admin.chat-evaluation'))->assertOk()
            ->assertSee('Degraded — configured, recent failures');
    }

    public function test_success_after_failure_recovers_and_blocked_never_degrades(): void
    {
        config(['pdf-translation.gemini_key' => 'fake-key']);
        $this->log('failed', now()->subHours(2));
        $this->log('success', now()->subHour());
        $this->log('blocked', now()->subMinutes(5));
        $this->assertSame('configured', app(AiHealth::class)->status()['state']);
    }

    public function test_failure_outside_window_and_other_providers_do_not_degrade(): void
    {
        config(['pdf-translation.gemini_key' => 'fake-key']);
        $this->log('failed', now()->subHours(25));
        $this->log('failed', now()->subMinutes(10), 'local');
        $this->assertSame('configured', app(AiHealth::class)->status()['state']);
    }

    public function test_external_gemini_failure_newer_than_success_degrades(): void
    {
        config(['pdf-translation.gemini_key' => 'fake-key']);
        $this->log('success', now()->subHours(2));
        $dir = sys_get_temp_dir().'/ltd-ai-health-'.uniqid();
        mkdir($dir);
        config(['logging.channels.external.path' => $dir.'/external.log',
            'logging.channels.external.driver' => 'single']);
        app()->forgetInstance('log');
        try {
            app(Monitoring::class)->externalFailure('gemini', 'premium_chat', new \RuntimeException('Provider down'));
            $this->assertSame('degraded', app(AiHealth::class)->status()['state']);
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }
}
