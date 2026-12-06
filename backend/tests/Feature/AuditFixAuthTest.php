<?php

namespace Tests\Feature;

use App\Models\PremiumChatTurn;
use App\Models\PremiumPayment;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\LoginLockout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditFixAuthTest extends TestCase
{
    use RefreshDatabase;

    // Finding 6: suspended admin loses an existing web session.
    public function test_suspended_admin_is_signed_out_of_admin_pages(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => false]);

        $this->actingAs($admin)->get(route('adminDashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_suspension_rotates_remember_token_and_revokes_api_tokens(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $user = User::factory()->create(['remember_token' => 'old-remember-token']);
        $user->createToken('mobile');

        $this->actingAs($admin)->patch(route('suspendUser', $user->id))->assertRedirect();

        $user->refresh();
        $this->assertFalse($user->is_active);
        $this->assertNotSame('old-remember-token', $user->remember_token);
        $this->assertCount(0, $user->tokens);
    }

    // Finding 7: legacy password reset matches the hardened learner flow.
    public function test_legacy_forgot_password_does_not_reveal_accounts_and_skips_suspended(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'known@example.test', 'is_active' => true]);
        $suspended = User::factory()->create(['email' => 'suspended@example.test', 'is_active' => false]);
        $generic = 'If an active account matches that email, a password reset link has been sent. Check your inbox and spam folder.';

        $this->post('/password/email', ['email' => 'unknown@example.test'])
            ->assertSessionHas('status', $generic);
        Notification::assertNothingSent();

        $this->post('/password/email', ['email' => 'SUSPENDED@example.test'])
            ->assertSessionHas('status', $generic);
        Notification::assertNothingSent();

        // Differently-cased address still reaches the real account.
        $this->post('/password/email', ['email' => 'Known@Example.Test'])
            ->assertSessionHas('status', $generic);
        Notification::assertSentTo($user, ResetPassword::class);
        Notification::assertNotSentTo($suspended, ResetPassword::class);
    }

    public function test_legacy_reset_requires_eight_chars_active_account_and_revokes_tokens(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->createToken('mobile');
        $token = Password::broker()->createToken($user);

        $this->post('/password/reset', [
            'token' => $token, 'email' => $user->email,
            'password' => 'short12', 'password_confirmation' => 'short12',
        ])->assertSessionHasErrors('password');

        $this->post('/password/reset', [
            'token' => $token, 'email' => strtoupper($user->email),
            'password' => 'new-password-123', 'password_confirmation' => 'new-password-123',
        ])->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
        $this->assertCount(0, $user->fresh()->tokens);

        $suspended = User::factory()->create(['is_active' => false]);
        $suspendedToken = Password::broker()->createToken($suspended);
        $this->post('/password/reset', [
            'token' => $suspendedToken, 'email' => $suspended->email,
            'password' => 'new-password-456', 'password_confirmation' => 'new-password-456',
        ])->assertSessionHasErrors('email');
        $this->assertFalse(Hash::check('new-password-456', $suspended->fresh()->password));
    }

    // Finding 15: delete guard + safe cleanup + orphan ticket reply.
    public function test_admin_anonymizes_user_with_premium_payments(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $user = User::factory()->create();
        PremiumPayment::create([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'gateway' => 'manual',
            'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Pending',
        ]);

        $this->actingAs($admin)->delete(route('deleteUser', $user->id))
            ->assertSessionHas('success');
        $this->assertSame('Deleted user', $user->fresh()->name);
    }

    public function test_admin_delete_cleans_tokens_and_orphan_ticket_reply_does_not_500(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $user = User::factory()->create();
        $user->createToken('mobile');
        $ticket = SupportTicket::create([
            'user_id' => $user->id, 'type' => 'Complaint',
            'subject' => 'Help', 'message' => 'Broken', 'status' => 'New',
        ]);

        $this->actingAs($admin)->delete(route('deleteUser', $user->id))
            ->assertRedirect('/admin/users');
        $this->assertNull($user->fresh());
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);
        $this->assertNotNull($ticket->fresh());

        // Replying to the former user's ticket must not try to notify
        // the deleted account (notifications foreign key).
        $this->post(route('support.update', $ticket), ['status' => 'In Progress', 'message' => 'We checked.'])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseCount('school_notifications', 0);
    }

    // Finding 16: admin email/phone edit clears verification.
    public function test_admin_edit_clears_verification_only_when_value_changes(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $user = User::factory()->create([
            'email' => 'before@example.test', 'phoneNumber' => '9812345678',
            'email_verified_at' => now(), 'phone_verified_at' => now(),
        ]);

        // Case-only email change keeps verification, stores lowercase.
        $this->actingAs($admin)->post(route('updateUser', $user->id), [
            'name' => $user->name, 'email' => 'BEFORE@example.test',
            'phoneNumber' => '9812345678', 'role' => 'User',
        ])->assertRedirect('/admin/users');
        $user->refresh();
        $this->assertSame('before@example.test', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNotNull($user->phone_verified_at);

        $this->post(route('updateUser', $user->id), [
            'name' => $user->name, 'email' => 'After@Example.Test',
            'phoneNumber' => '9898765432', 'role' => 'User',
        ])->assertRedirect('/admin/users');
        $user->refresh();
        $this->assertSame('after@example.test', $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->phone_verified_at);
    }

    // Finding 19 + 40: API registration gate and email normalization.
    public function test_api_registration_requires_terms_and_age_and_lowercases_email(): void
    {
        $data = [
            'name' => 'Api Learner', 'email' => 'ApiLearner@Example.Test',
            'phoneNumber' => '9812345678',
            'password' => 'safe-password', 'password_confirmation' => 'safe-password',
        ];

        $this->postJson('/api/auth/register', $data)
            ->assertStatus(400)->assertJsonStructure(['terms', 'age']);
        $this->assertNull(User::findByEmailInsensitive('apilearner@example.test'));

        $this->postJson('/api/auth/register', $data + ['terms' => true, 'age' => true])
            ->assertOk()->assertJsonPath('data.user.email', 'apilearner@example.test');
        $this->assertSame('apilearner@example.test', User::findByEmailInsensitive('APILEARNER@example.test')->email);
    }

    // Finding 20: admin profile guards.
    public function test_admin_profile_email_requires_current_password(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'email_verified_at' => now()]);

        $this->actingAs($admin)->patch(route('profile.email.update'), ['email' => 'moved@example.test'])
            ->assertSessionHasErrors('current_password');
        $this->assertNotSame('moved@example.test', $admin->fresh()->email);

        $this->patch(route('profile.email.update'), [
            'email' => 'Moved@Example.Test', 'current_password' => 'password',
        ])->assertRedirect()->assertSessionHas('success');
        $admin->refresh();
        $this->assertSame('moved@example.test', $admin->email);
        $this->assertNull($admin->email_verified_at);
    }

    public function test_admin_profile_password_revokes_tokens_and_rotates_remember_token(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'remember_token' => 'old-remember-token']);
        $admin->createToken('mobile');

        $this->actingAs($admin)->patch(route('profile.password.update'), [
            'current_password' => 'password',
            'password' => 'new-password-123', 'password_confirmation' => 'new-password-123',
        ])->assertRedirect()->assertSessionHas('success');

        $admin->refresh();
        $this->assertTrue(Hash::check('new-password-123', $admin->password));
        $this->assertNotSame('old-remember-token', $admin->remember_token);
        $this->assertCount(0, $admin->tokens);
    }

    // Finding 21: failed learner turns are refunded; admin chat is capped.
    public function test_failed_premium_chat_turn_does_not_burn_daily_quota(): void
    {
        config(['pdf-translation.gemini_key' => 'fake-key', 'premium.daily_chat_limit' => 1]);
        $user = User::factory()->create(['role' => 'PremiumUser', 'is_active' => true]);
        PremiumChatTurn::create(['user_id' => $user->id, 'message' => 'earlier', 'status' => 'Failed']);
        $this->mock(\App\Services\LearnerChat::class)
            ->shouldReceive('answer')->once()->andReturn('A helpful answer');

        $this->actingAs($user)->postJson(route('learn.premium.message'), ['message' => 'Explain signs'])
            ->assertOk()->assertJsonPath('answer', 'A helpful answer');

        // The completed turn does count against the limit of 1.
        $this->postJson(route('learn.premium.message'), ['message' => 'One more'])
            ->assertUnprocessable()->assertJsonValidationErrors('message');
    }

    public function test_admin_chat_daily_cap_and_failure_refund(): void
    {
        config(['premium.admin_daily_chat_limit' => 1]);
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $calls = 0;
        $this->mock(\App\Services\LearnerChat::class)
            ->shouldReceive('answer')->twice()
            ->andReturnUsing(function () use (&$calls) {
                if (++$calls === 1) {
                    throw new \RuntimeException('provider down');
                }

                return 'Admin answer';
            });

        $this->actingAs($admin)->postJson(route('admin.ai-chat.send'), ['message' => 'Explain moderation workflows'])
            ->assertStatus(503);
        // The failed turn was refunded, so the next one still fits.
        $this->postJson(route('admin.ai-chat.send'), ['message' => 'Explain moderation workflows'])
            ->assertOk();
        // Cap of 1 reached.
        $this->postJson(route('admin.ai-chat.send'), ['message' => 'Explain moderation workflows'])
            ->assertStatus(429);
    }

    // Finding 48: admin chat history is bound to the admin account.
    public function test_admin_chat_history_does_not_leak_across_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $otherAdmin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $this->mock(\App\Services\LearnerChat::class)
            ->shouldReceive('answer')->once()->andReturn('Private admin answer');

        $this->actingAs($admin)
            ->withSession(['admin_ai_chat_history' => [['role' => 'user', 'text' => 'LEGACY_UNBOUND_TEXT']]])
            ->postJson(route('admin.ai-chat.send'), ['message' => 'SECRET_HISTORY_TEXT'])
            ->assertOk()
            ->assertJsonCount(2, 'history')
            ->assertDontSee('LEGACY_UNBOUND_TEXT');

        $this->actingAs($otherAdmin)->get(route('adminDashboard'))
            ->assertOk()
            ->assertDontSee('SECRET_HISTORY_TEXT')
            ->assertDontSee('Private admin answer');
    }

    // Finding 40 + 50: normalization, insensitive login, duplicate guard.
    public function test_email_case_normalization_across_register_and_login(): void
    {
        $user = User::factory()->create(['email' => 'Mixed@Example.Test', 'is_active' => true]);
        $this->assertSame('mixed@example.test', $user->fresh()->email);

        $this->postJson('/api/auth/login', ['email' => 'MIXED@example.test', 'password' => 'password'])
            ->assertOk();

        $this->post('/learn/register', [
            'name' => 'Copy', 'email' => 'MIXED@EXAMPLE.TEST', 'phoneNumber' => '9812345678',
            'password' => 'safe-password', 'password_confirmation' => 'safe-password',
            'terms' => '1', 'age' => '1',
        ])->assertSessionHasErrors('email');
        $this->assertSame(1, User::whereRaw('LOWER(email) = ?', ['mixed@example.test'])->count());
    }

    public function test_google_finish_normalizes_email_and_rejects_case_variant_duplicate(): void
    {
        $data = [
            'name' => 'Google Learner', 'phoneNumber' => '9812345678',
            'password' => 'safe-password', 'password_confirmation' => 'safe-password',
            'terms' => '1', 'age' => '1',
        ];

        $this->withSession(['google_signup' => [
            'id' => 'google-1', 'email' => 'GoogleUser@Example.Test',
            'name' => 'Google Learner', 'expires' => time() + 600,
        ]])->post('/learn/auth/google/finish', $data)->assertRedirect(route('learn.account'));
        $this->assertSame('googleuser@example.test', User::where('google_id', 'google-1')->firstOrFail()->email);
        $this->post('/learn/logout');

        $this->withSession(['google_signup' => [
            'id' => 'google-2', 'email' => 'GOOGLEUSER@example.test',
            'name' => 'Copy', 'expires' => time() + 600,
        ]])->post('/learn/auth/google/finish', $data)
            ->assertRedirect(route('learn.login'))->assertSessionHas('error');
        $this->assertSame(1, User::whereRaw('LOWER(email) = ?', ['googleuser@example.test'])->count());
    }

    public function test_email_normalization_migration_guards_case_variant_duplicates(): void
    {
        $insert = fn (string $email) => DB::table('users')->insert([
            'name' => 'Legacy', 'email' => $email, 'password' => 'x',
            'phoneNumber' => '9812345678', 'role' => 'User', 'profileImage' => 'image',
        ]);
        $insert('Legacy@Example.Test');
        $insert('legacy@example.test');

        $migration = require database_path('migrations/2026_12_05_000020_normalize_user_emails.php');
        try {
            $migration->up();
            $this->fail('Migration should refuse case-variant duplicates.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('legacy@example.test', $e->getMessage());
        }

        DB::table('users')->where('email', 'legacy@example.test')->delete();
        $migration->up();
        $this->assertDatabaseHas('users', ['email' => 'legacy@example.test']);
        $this->assertDatabaseMissing('users', ['email' => 'Legacy@Example.Test']);
    }

    // Finding 40 (support): guarded transitions and reply status.
    public function test_admin_support_transitions_require_reply_where_guarded(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $user = User::factory()->create();
        $ticket = SupportTicket::create([
            'user_id' => $user->id, 'type' => 'Complaint',
            'subject' => 'Help', 'message' => 'Broken', 'status' => 'New',
        ]);

        $this->actingAs($admin)->post(route('support.update', $ticket), ['status' => 'Resolved'])
            ->assertSessionHasErrors('message');
        $this->assertSame('New', $ticket->fresh()->status);

        $this->post(route('support.update', $ticket), ['status' => 'Resolved', 'message' => 'Fixed now.'])
            ->assertRedirect();
        $this->assertSame('Resolved', $ticket->fresh()->status);

        $this->post(route('support.update', $ticket), ['status' => 'New'])
            ->assertSessionHasErrors('message');
        $this->assertSame('Resolved', $ticket->fresh()->status);

        $this->post(route('support.update', $ticket), ['status' => 'In Progress', 'message' => 'Reopening to check.'])
            ->assertRedirect();
        $this->assertSame('In Progress', $ticket->fresh()->status);
    }

    public function test_learner_reply_preserves_in_progress_and_reopens_resolved(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $inProgress = SupportTicket::create([
            'user_id' => $user->id, 'type' => 'Complaint',
            'subject' => 'A', 'message' => 'Broken', 'status' => 'In Progress',
        ]);
        $resolved = SupportTicket::create([
            'user_id' => $user->id, 'type' => 'Complaint',
            'subject' => 'B', 'message' => 'Broken', 'status' => 'Resolved',
        ]);

        $this->actingAs($user)->post('/learn/support/'.$inProgress->id, ['message' => 'More detail'])
            ->assertRedirect();
        $this->assertSame('In Progress', $inProgress->fresh()->status);

        $this->postJson('/api/support-tickets/'.$inProgress->id.'/replies', ['message' => 'Still broken'])
            ->assertOk();
        $this->assertSame('In Progress', $inProgress->fresh()->status);

        $this->post('/learn/support/'.$resolved->id, ['message' => 'It came back'])
            ->assertRedirect();
        $this->assertSame('New', $resolved->fresh()->status);
    }

    public function test_api_content_report_requires_content_reference(): void
    {
        $user = User::factory()->create(['is_active' => true]);

        $this->actingAs($user)->postJson('/api/support-tickets', [
            'type' => 'Content report', 'subject' => 'Wrong image', 'message' => 'Please check',
        ])->assertUnprocessable()->assertJsonValidationErrors(['content_type', 'content_id']);

        $this->postJson('/api/support-tickets', [
            'type' => 'Complaint', 'subject' => 'Slow page', 'message' => 'Please check',
        ])->assertCreated()->assertJsonPath('data.status', 'New');
    }

    // Finding 49: escalating per-account lockout.
    public function test_login_lockout_escalates_and_clears_on_success(): void
    {
        $email = 'lockout@example.test';
        for ($i = 0; $i < 5; $i++) {
            LoginLockout::recordFailure($email);
        }
        $this->assertGreaterThan(0, LoginLockout::lockedFor('LOCKOUT@example.test'));
        $this->assertLessThanOrEqual(60, LoginLockout::lockedFor($email));

        for ($i = 0; $i < 5; $i++) {
            LoginLockout::recordFailure($email);
        }
        $this->assertGreaterThan(60, LoginLockout::lockedFor($email));

        LoginLockout::clear($email);
        $this->assertSame(0, LoginLockout::lockedFor($email));
    }

    public function test_locked_account_cannot_sign_in_with_correct_password(): void
    {
        $apiUser = User::factory()->create(['is_active' => true]);
        for ($i = 0; $i < 5; $i++) {
            LoginLockout::recordFailure($apiUser->email);
        }
        $this->postJson('/api/auth/login', ['email' => $apiUser->email, 'password' => 'password'])
            ->assertStatus(429);

        $webUser = User::factory()->create(['is_active' => true]);
        for ($i = 0; $i < 5; $i++) {
            LoginLockout::recordFailure($webUser->email);
        }
        $this->post('/learn/login', ['email' => $webUser->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
