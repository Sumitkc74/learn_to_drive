<?php
namespace Tests\Feature;

use App\Models\{DemoSession, DrivingSchool, User};
use App\Services\DemoSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Review 25 (3): demo isolation under cross-session use, repeated /
 * simultaneous reset, tab role-switching and expiry. True parallel
 * requests cannot run in one PHPUnit process; the simultaneous-reset
 * case is covered by the session-row lock in
 * DemoSessionService::reset() plus the sequential double-reset and
 * stale-model reset assertions here.
 */
class Review25DemoConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function listedSchool(): void
    {
        DrivingSchool::create(['name' => 'Real Listed School', 'address' => 'Chabahil, Kathmandu',
            'status' => 'Approved', 'booking_mode' => 'practice']);
    }

    /** Enter demo as a fresh visitor; returns [session, cookie token]. */
    private function enterDemo(string $role = 'learner'): array
    {
        $this->withCookie('demo_session', '');
        $response = $this->post(route('learn.demo-login.role', $role))->assertRedirect();
        $token = $response->getCookie('demo_session')->getValue();
        $this->withCookie('demo_session', $token);
        return [DemoSession::latest('id')->firstOrFail(), $token];
    }

    public function test_reset_of_one_session_leaves_other_session_untouched(): void
    {
        $this->listedSchool();
        [$first, $firstToken] = $this->enterDemo();
        $firstUserIds = $first->users()->pluck('id')->all();
        $firstSchoolId = $first->school_id;

        [$second] = $this->enterDemo();
        $secondUserIds = $second->users()->pluck('id')->all();

        // Reset the first visitor's copy (its cookie + its user).
        $this->withCookie('demo_session', $firstToken);
        $this->actingAs(User::find($firstUserIds[0]));
        $this->post(route('learn.demo.reset'))->assertRedirect();

        $this->assertSame(5, $first->fresh()->users()->count());
        $this->assertEmpty(array_intersect($firstUserIds, $first->fresh()->users()->pluck('id')->all()),
            'reset replaces the graph');
        $this->assertSame($secondUserIds, $second->fresh()->users()->pluck('id')->all(),
            'other visitor graph untouched');
        $this->assertNotSame($firstSchoolId, $first->fresh()->school_id);
        $this->assertSame(2, DemoSession::count());
    }

    public function test_cookie_of_other_session_cannot_reset_your_copy(): void
    {
        $this->listedSchool();
        [$first, $firstToken] = $this->enterDemo();
        [$second] = $this->enterDemo();
        $secondUserIds = $second->users()->pluck('id')->all();

        // Signed in as session two's user, cookie of session one.
        $this->withCookie('demo_session', $firstToken);
        $this->actingAs($second->userForRole('learner'));
        $this->post(route('learn.demo.reset'))->assertForbidden();
        $this->assertSame($secondUserIds, $second->fresh()->users()->pluck('id')->all());
        $this->assertSame(5, $first->fresh()->users()->count());
    }

    public function test_double_reset_and_stale_model_reset_keep_single_graph(): void
    {
        $this->listedSchool();
        [$session] = $this->enterDemo();
        $expiry = $session->expires_at;
        $service = app(DemoSessionService::class);

        // Two resets back to back (the second tab's request landing
        // after the first), the second via a stale model instance.
        $stale = DemoSession::find($session->id);
        $service->reset($session);
        $service->reset($stale);

        $fresh = $session->fresh();
        $this->assertSame(5, $fresh->users()->count(), 'no duplicate role users');
        $this->assertSame(1, DrivingSchool::where('demo_session_id', $session->id)->count(),
            'no duplicate clone schools');
        $this->assertTrue($fresh->expires_at->equalTo($expiry), 'reset keeps original expiry');
        $this->assertSame(1, DemoSession::count());
    }

    public function test_tab_role_switch_reuses_same_graph_and_other_visitor_is_separate(): void
    {
        $this->listedSchool();
        [$session] = $this->enterDemo('learner');
        $userIds = $session->users()->pluck('id')->all();
        foreach (['owner', 'instructor', 'premium', 'admin', 'learner'] as $role) {
            $this->post(route('learn.demo.switch', $role))->assertRedirect();
            $this->assertSame($session->id, auth()->user()->demo_session_id);
            $this->assertSame($role, auth()->user()->demo_role);
        }
        $this->assertSame($userIds, $session->fresh()->users()->pluck('id')->all(),
            'switching tabs/roles never re-seeds the graph');
        $this->assertSame('learner', $session->fresh()->last_role);
    }

    public function test_expired_cookie_graph_deleted_on_next_entry_and_reset_refused(): void
    {
        $this->listedSchool();
        [$session, $token] = $this->enterDemo();
        $session->forceFill(['expires_at' => now()->subMinute()])->save();

        // Service-level reset of an expired graph is refused, not revived.
        try {
            app(DemoSessionService::class)->reset($session->fresh());
            $this->fail('expired demo reset was not refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('expired', $e->getMessage());
        }

        // Re-entering with the expired cookie deletes the old graph
        // immediately and starts a fresh 24-hour copy.
        $this->withCookie('demo_session', $token);
        $response = $this->post(route('learn.demo-login.role', 'learner'))->assertRedirect();
        $this->assertNotSame($token, $response->getCookie('demo_session')->getValue());
        $this->assertSame(1, DemoSession::count(), 'expired graph deleted, not left for the hourly prune');
        $this->assertSame(5, User::where('is_demo', true)->count());
        $this->assertTrue(DemoSession::sole()->expires_at->isAfter(now()->addHours(23)));
    }

    public function test_exit_with_real_account_or_other_cookie_deletes_nothing_of_theirs(): void
    {
        $this->listedSchool();
        [$first, $firstToken] = $this->enterDemo();
        [$second] = $this->enterDemo();

        // Real user + stale demo cookie: exit must not log them out
        // or delete the demo graph.
        $real = User::factory()->create(['is_active' => true]);
        $this->withCookie('demo_session', $firstToken);
        $this->actingAs($real);
        $this->post(route('learn.demo.exit'))->assertRedirect(route('learn.demo'));
        $this->assertAuthenticatedAs($real);
        $this->assertSame(2, DemoSession::count());

        // Demo user of session two + cookie of session one: exit
        // deletes their own graph only.
        $this->actingAs($second->userForRole('learner'));
        $this->post(route('learn.demo.exit'))->assertRedirect(route('learn.demo'));
        $this->assertGuest();
        $this->assertNull(DemoSession::find($second->id));
        $this->assertNotNull(DemoSession::find($first->id), 'other visitor graph untouched');
    }
}
