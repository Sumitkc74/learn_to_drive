<?php

namespace Tests\Feature;

use App\Jobs\{CheckSourceRevision, ExtractPdfPage, ScreenImportedContent, TranslatePdfPage};
use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, SchoolMembership, User};
use App\Services\{PremiumGateway, WebPushSender};
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, DB, Http};
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Slice B (backend/testing/production): health probe, API surface
 * trimming, retention pruning, job retry policy, last-seat booking
 * race, and external-service failure behaviour.
 */
class SliceBBackendProdTest extends TestCase
{
    use RefreshDatabase;

    public function test_healthz_is_public_and_leaks_nothing(): void
    {
        $this->getJson('/healthz')->assertOk()->assertExactJson(['status' => 'ok']);
    }

    public function test_api_user_returns_only_safe_fields(): void
    {
        $user = User::factory()->create(['is_active' => true, 'suspension_reason' => 'internal note']);
        $token = $user->createToken('test', ['*'], now()->addDay())->plainTextToken;
        $this->getJson('/api/user')->assertUnauthorized();

        $response = $this->withToken($token)->getJson('/api/user')->assertOk();
        $response->assertJsonMissingPath('suspension_reason')
            ->assertJsonMissingPath('is_seed_admin')
            ->assertJsonMissingPath('password')
            ->assertJsonPath('email', $user->email);

    }

    public function test_retention_prune_deletes_only_expired_operational_rows(): void
    {
        $user = User::factory()->create();
        $user->createToken('expired', ['*'], now()->subDay());
        $user->createToken('live', ['*'], now()->addDay());
        DB::table('failed_jobs')->insert([
            ['uuid' => 'old', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(31)],
            ['uuid' => 'new', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()],
        ]);
        DB::table('premium_chat_turns')->insert([
            ['user_id' => $user->id, 'message' => 'old', 'status' => 'Done', 'created_at' => now()->subDays(181), 'updated_at' => now()],
            ['user_id' => $user->id, 'message' => 'new', 'status' => 'Done', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('school_notifications')->insert([
            ['user_id' => $user->id, 'message' => 'read old', 'read_at' => now()->subDays(181), 'created_at' => now()->subDays(181), 'updated_at' => now()],
            ['user_id' => $user->id, 'message' => 'unread old', 'read_at' => null, 'created_at' => now()->subDays(181), 'updated_at' => now()],
        ]);

        $this->artisan('privacy:prune-retention', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('personal_access_tokens', 2);

        $this->artisan('privacy:prune-retention')->assertSuccessful();
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'live']);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertDatabaseCount('premium_chat_turns', 1);
        $this->assertDatabaseCount('school_notifications', 1);
        $this->assertDatabaseHas('school_notifications', ['message' => 'unread old']);
    }

    public function test_every_job_has_a_retry_policy_and_final_failure_handler(): void
    {
        foreach ([CheckSourceRevision::class, ExtractPdfPage::class, ScreenImportedContent::class, TranslatePdfPage::class] as $job) {
            $this->assertTrue(method_exists($job, 'failed'), $job.' must define failed()');
        }
        $check = new CheckSourceRevision(1);
        $this->assertSame(3, $check->tries);
        $this->assertSame([60, 300], $check->backoff());

        Cache::put('source-revision-queued-1', true, 60);
        $check->failed(new \RuntimeException('boom'));
        $this->assertFalse(Cache::has('source-revision-queued-1'));
    }

    public function test_two_learners_racing_for_the_last_seat_create_one_booking(): void
    {
        $teacher = User::factory()->create(['is_active' => true]);
        $school = DrivingSchool::create(['name' => 'Race Academy', 'status' => 'Approved']);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $teacher->id, 'role' => 'Instructor']);
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Car', 'registration' => 'RACE-'.$teacher->id, 'transmission' => 'Manual']);
        $slot = DrivingLesson::create(['lesson_vehicle_id' => $car->id, 'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHour(), 'price_npr' => 1500, 'meeting_point' => 'Reception']);

        $first = User::factory()->create(['is_active' => true]);
        $second = User::factory()->create(['is_active' => true]);
        $this->actingAs($first)->post(route('learn.lessons.book', $slot))->assertSessionHasNoErrors();
        // The loser of the race gets a plain message, not a 500 or a seat.
        $this->actingAs($second)->post(route('learn.lessons.book', $slot))
            ->assertSessionHasErrors(['lesson' => 'This course is no longer available.']);
        $this->assertDatabaseCount('lesson_bookings', 1);

        // Database backstop: even bypassing the controller, the unique
        // active_lesson_id claim refuses a second active booking.
        $this->expectException(QueryException::class);
        LessonBooking::create(['driving_lesson_id' => $slot->id, 'active_lesson_id' => $slot->id,
            'learner_id' => $second->id, 'booking_mode' => 'live']);
    }

    public function test_external_failures_fail_closed_without_granting_or_crashing(): void
    {
        // Web push with no VAPID keys is a no-op, never an exception.
        config(['services.vapid' => ['public_key' => null, 'private_key' => null, 'subject' => null]]);
        $this->assertSame(0, WebPushSender::notifyUser(1, 'hello'));

        // Payment gateway unreachable / erroring: verify() must not
        // grant Premium and must surface a failure, not a false Paid.
        $user = User::factory()->create();
        $payment = \App\Models\PremiumPayment::create([
            // premium_payments.id is a uuid column: Postgres rejects
            // a readable string id that SQLite happily stored.
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'gateway' => 'khalti', 'status' => 'Pending',
            'amount_paisa' => 50000, 'access_days' => 0, 'provider_id' => 'pidx-1', 'live' => false,
        ]);
        config(['payments.khalti_key' => 'test-key']);
        Http::fake(['*' => Http::response(['detail' => 'down'], 503)]);
        try {
            app(PremiumGateway::class)->verify($payment);
            $this->fail('verify() should throw when the gateway lookup fails');
        } catch (\RuntimeException $e) {
            $this->assertSame('Lookup failed.', $e->getMessage());
        }
        $this->assertSame('Pending', $payment->fresh()->status);
        $this->assertFalse($user->fresh()->hasPremium());
    }
}
