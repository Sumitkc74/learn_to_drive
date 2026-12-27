<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use App\Models\{User,Question,LearnerPracticeAttempt};

/**
 * Security slice added Dec 27, 2026 after auditing what the suite
 * already covered: login rate limits (ApiAuthenticationTest,
 * BrowserBoundaryTest), daily AI caps (LearnerPremiumTest,
 * AuditFixAuthTest) and guest AI access (AiUsageMonitoringTest)
 * existed, but nothing asserted session-id regeneration
 * (fixation defence), the per-minute AI throttles, or the
 * learner/API auth guards below.
 */
class SecurityRateSessionGuardTest extends TestCase
{
    use RefreshDatabase;

    private function fakeGemini(): void
    {
        config(['pdf-translation.gemini_key' => 'fake-key', 'premium.daily_chat_limit' => 100]);
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP',
            'content' => ['parts' => [['text' => 'Check both sides before crossing.']]]]]])]);
    }

    // ---- Session fixation / regeneration ----

    public function test_login_regenerates_the_session_id(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->get('/learn/login')->assertOk();
        $before = session()->getId();
        $this->assertNotEmpty($before);

        $this->post('/learn/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($before, session()->getId(),
            'Pre-login session id must not survive sign-in (fixation).');
    }

    public function test_registration_regenerates_the_session_id(): void
    {
        $this->get('/learn/register')->assertOk();
        $before = session()->getId();

        $this->post('/learn/register', [
            'name' => 'New Learner', 'email' => 'new-learner@example.test',
            'phoneNumber' => '9800000000', 'password' => 'password123',
            'password_confirmation' => 'password123', 'terms' => 1, 'age' => 1,
        ])->assertRedirect();

        $this->assertAuthenticated();
        $this->assertNotSame($before, session()->getId());
    }

    public function test_logout_invalidates_the_session_and_csrf_token(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->actingAs($user)->get('/learn/account')->assertOk();
        $beforeId = session()->getId();
        $beforeToken = session()->token();

        $this->post('/learn/logout')->assertRedirect(route('learn.home'));

        $this->assertGuest();
        $this->assertNotSame($beforeId, session()->getId());
        $this->assertNotSame($beforeToken, session()->token());
        $this->get('/learn/account')->assertRedirect(route('learn.login'));
    }

    public function test_password_change_regenerates_session_and_revokes_api_tokens(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->createToken('phone');
        $this->actingAs($user)->get('/learn/settings')->assertOk();
        $before = session()->getId();

        $this->put(route('learn.settings.password'), [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect(route('learn.settings'));

        $this->assertNotSame($before, session()->getId());
        $this->assertCount(0, $user->fresh()->tokens);
    }

    // ---- Per-minute AI rate limits (daily caps are covered elsewhere) ----

    public function test_premium_web_chat_is_throttled_per_minute(): void
    {
        $this->fakeGemini();
        $user = User::factory()->create(['is_active' => true, 'role' => 'PremiumUser']);
        $this->actingAs($user);
        for ($i = 1; $i <= 5; $i++) {
            $this->post(route('learn.premium.message'), ['message' => 'Help '.$i])->assertRedirect();
        }
        $this->post(route('learn.premium.message'), ['message' => 'One too many'])
            ->assertStatus(429);
    }

    public function test_premium_api_chat_is_throttled_per_minute(): void
    {
        $this->fakeGemini();
        Sanctum::actingAs(User::factory()->create(['is_active' => true, 'role' => 'PremiumUser']));
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/learner/chat', ['message' => 'Help '.$i])->assertOk();
        }
        $this->postJson('/api/learner/chat', ['message' => 'One too many'])->assertStatus(429);
    }

    public function test_admin_ai_chat_is_throttled_per_minute(): void
    {
        $this->fakeGemini();
        $this->actingAs(User::factory()->create(['is_active' => true, 'role' => 'Admin']));
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/admin/ai-chat', ['message' => 'Explain traffic signs '.$i])->assertOk();
        }
        $this->postJson('/admin/ai-chat', ['message' => 'One too many'])->assertStatus(429);
    }

    public function test_practice_explain_is_throttled_per_minute(): void
    {
        $user = User::factory()->create(['is_active' => true, 'role' => 'PremiumUser']);
        $q = Question::create(['question' => 'Sample question', 'option1' => 'One', 'option2' => 'Two',
            'option3' => 'Three', 'option4' => 'Four', 'correctOption' => 'A',
            'explanation' => 'Stored why', 'status' => 'Published', 'category' => 'General', 'difficulty' => 'Easy']);
        $attempt = LearnerPracticeAttempt::create(['user_id' => $user->id, 'mode' => 'practice',
            'completed_at' => now(), 'expires_at' => now()->addHour(), 'score' => 0,
            'questions' => [['id' => $q->id, 'hash' => 'x', 'text' => $q->question,
                'options' => ['A' => 'One', 'B' => 'Two', 'C' => 'Three', 'D' => 'Four'],
                'correct' => 'A', 'explanation' => 'Stored why', 'image_url' => null]],
            'answers' => [$q->id => 'B']]);
        $this->actingAs($user);
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson(route('learn.practice.explain', $attempt), ['question_id' => $q->id])->assertOk();
        }
        $this->postJson(route('learn.practice.explain', $attempt), ['question_id' => $q->id])
            ->assertStatus(429);
    }

    public function test_registration_is_throttled_per_ip(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/learn/register', ['email' => 'not-an-email'])->assertRedirect();
        }
        $this->post('/learn/register', ['email' => 'not-an-email'])->assertStatus(429);
    }

    // ---- Auth guards ----

    public function test_guest_is_redirected_from_learner_pages(): void
    {
        foreach (['/learn/account', '/learn/settings', '/learn/premium/chat', '/learn/support'] as $page) {
            $this->get($page)->assertRedirect(route('learn.login'));
        }
        $this->post(route('learn.premium.message'), ['message' => 'hi'])
            ->assertRedirect(route('learn.login'));
    }

    public function test_guest_is_rejected_from_learner_api(): void
    {
        $this->getJson('/api/learner/account')->assertUnauthorized();
        $this->getJson('/api/learner/bookings')->assertUnauthorized();
        $this->getJson('/api/learner/chat')->assertUnauthorized();
        $this->postJson('/api/learner/chat', ['message' => 'hi'])->assertUnauthorized();
        $this->postJson('/api/learner/practice', ['count' => 5])->assertUnauthorized();
    }

    public function test_non_admin_cannot_use_admin_ai_chat(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true, 'role' => 'PremiumUser']))
            ->postJson('/admin/ai-chat', ['message' => 'hi'])->assertForbidden();
    }

    public function test_suspended_learner_session_is_ended(): void
    {
        $user = User::factory()->create(['is_active' => false]);
        $this->actingAs($user)->get('/learn/account')
            ->assertRedirect(route('learn.login'));
        $this->assertGuest();
    }
}
