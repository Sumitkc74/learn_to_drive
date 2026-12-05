<?php

namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PremiumPayment, PrivateLessonRequest, SchoolMembership, User};
use App\Services\DemoScenarioReset;
use Database\Seeders\DemoScenarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DemoResetAndIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private function seedScenarios(): void
    {
        config(['demo.scenarios_enabled' => true, 'demo.scenarios_password' => null]);
        $this->seed(DemoScenarioSeeder::class);
    }

    public function test_admin_reset_restores_scenarios_and_leaves_real_data_untouched(): void
    {
        $this->seedScenarios();
        $available = DrivingLesson::where('meeting_point', 'like', 'Available course%')->firstOrFail();
        $full = DrivingLesson::where('meeting_point', 'like', 'Full course%')->firstOrFail();
        $proposal = PrivateLessonRequest::where('meeting_point', 'like', 'Private session%')->firstOrFail();

        // A reviewer consumes every scenario and leaves state behind.
        $reviewer = User::factory()->create(['is_active' => true]);
        $this->actingAs($reviewer)->post(route('learn.lessons.book', $available->id))->assertRedirect();
        DB::table('lesson_waitlist')->where('driving_lesson_id', $full->id)
            ->update(['status' => 'Offered', 'held_until' => now()->addHours(20)]);
        $proposal->update(['status' => 'Declined', 'decline_reason' => 'Too much']);
        $demoBooked = User::where('email', 'demo.scenario.booked@example.test')->firstOrFail();
        $demoBooked->forceFill(['premium_until' => now()->addYear()])->save();
        PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $demoBooked->id,
            'gateway' => 'manual', 'live' => false, 'amount_paisa' => 50000, 'access_days' => 0,
            'provider_id' => 'DEMO-REF-1', 'status' => 'Pending']);
        // Ordinary learner data that must survive the reset.
        $school = DrivingSchool::firstOrFail();
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $reviewer->id,
            'role' => 'Student', 'enrollment_status' => 'Active']);
        $reviewerNotifications = DB::table('school_notifications')->where('user_id', $reviewer->id)->count();
        $this->assertGreaterThan(0, $reviewerNotifications);

        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $this->actingAs($admin)->get(route('adminDashboard'))
            ->assertOk()->assertSee('Reset demo data')->assertSee('data-confirm', false);
        $this->actingAs($admin)->post(route('admin.demo-scenarios.reset'))
            ->assertRedirect()->assertSessionHas('success');

        // Fresh predictable slots: +7/+8/+9 days, 09:00 Nepal time.
        $this->assertSame(now('Asia/Kathmandu')->addDays(7)->setTime(9, 0)->second(0)->utc()->format('Y-m-d H:i:s'),
            $available->fresh()->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame(now('Asia/Kathmandu')->addDays(8)->setTime(9, 0)->second(0)->utc()->format('Y-m-d H:i:s'),
            $full->fresh()->starts_at->format('Y-m-d H:i:s'));
        $this->assertFalse($available->fresh()->bookings()->where('status', 'Booked')->exists());
        $this->assertTrue($full->fresh()->bookings()->where('status', 'Booked')
            ->where('learner_id', $demoBooked->id)->exists());
        $waitlist = DB::table('lesson_waitlist')->where('driving_lesson_id', $full->id)->sole();
        $this->assertSame('Waiting', $waitlist->status);
        $this->assertNull($waitlist->held_until);
        $this->assertSame('PriceProposed', $proposal->fresh()->status);
        // Demo account state cleared.
        $this->assertNull($demoBooked->fresh()->premium_until);
        $this->assertSame(0, PremiumPayment::where('user_id', $demoBooked->id)->count());
        $this->assertSame(0, DB::table('school_notifications')->where('user_id', $demoBooked->id)->count());
        // Real school + ordinary learner untouched.
        $this->assertSame($school->name, $school->fresh()->name);
        $this->assertTrue(SchoolMembership::where('user_id', $reviewer->id)
            ->where('enrollment_status', 'Active')->exists());
        $this->assertSame($reviewerNotifications,
            DB::table('school_notifications')->where('user_id', $reviewer->id)->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'demo.scenarios_reset', 'actor_id' => $admin->id]);
    }

    public function test_reset_is_admin_only_and_refuses_when_scenarios_disabled(): void
    {
        $this->seedScenarios();
        $learner = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->post(route('admin.demo-scenarios.reset'))->assertForbidden();

        config(['demo.scenarios_enabled' => false]);
        $this->expectException(\RuntimeException::class);
        app(DemoScenarioReset::class)->reset();
    }

    public function test_reset_refuses_when_demo_account_holds_live_payment(): void
    {
        $this->seedScenarios();
        $demo = User::where('email', 'demo.scenario.booked@example.test')->firstOrFail();
        PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $demo->id,
            'gateway' => 'manual', 'live' => true, 'amount_paisa' => 50000, 'access_days' => 0,
            'provider_id' => 'LIVE-REF-1', 'status' => 'Paid']);

        $this->artisan('demo:reset-scenarios')->assertFailed();
        $this->assertSame(1, PremiumPayment::where('user_id', $demo->id)->count());
    }

    public function test_artisan_reset_reports_what_it_reset(): void
    {
        $this->seedScenarios();
        $this->artisan('demo:reset-scenarios')
            ->expectsOutputToContain('scenario lessons reset: 2')
            ->assertSuccessful();
    }

    private function schoolWithLesson(): array
    {
        $instructor = User::factory()->create(['is_active' => true]);
        $school = DrivingSchool::create(['name' => 'Nepal Driving Center', 'address' => 'Chabahil',
            'status' => 'Approved', 'booking_mode' => 'practice']);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        $vehicle = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'BA-1-CHA-1234', 'transmission' => 'Manual']);
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(3)->setTime(9, 0), 'ends_at' => now()->addDays(3)->setTime(10, 0),
            'price_npr' => 1000, 'meeting_point' => 'Chabahil', 'cancelled' => false]);

        return [$school, $lesson];
    }

    public function test_double_booking_submit_creates_one_booking_and_one_notification(): void
    {
        [, $lesson] = $this->schoolWithLesson();
        $learner = User::factory()->create(['is_active' => true]);

        $this->actingAs($learner)->post(route('learn.lessons.book', $lesson->id))
            ->assertRedirect(route('learn.lessons.bookings'))
            ->assertSessionHas('success', 'Practice booking confirmed');
        // Retry / double-click: returns the existing booking with a notice.
        $this->actingAs($learner)->post(route('learn.lessons.book', $lesson->id))
            ->assertRedirect(route('learn.lessons.bookings'))
            ->assertSessionHas('success', 'You already have this booking.')
            ->assertSessionHasNoErrors();

        $this->assertSame(1, LessonBooking::where('learner_id', $learner->id)->count());
        $this->assertSame(1, DB::table('school_notifications')->where('user_id', $learner->id)
            ->where('message', 'like', 'Practice booking confirmed%')->count());
    }

    public function test_double_enrollment_submit_creates_one_membership_fee_and_notification(): void
    {
        [$school] = $this->schoolWithLesson();
        $learner = User::factory()->create(['is_active' => true]);

        $this->actingAs($learner)->post(route('learn.schools.enroll', $school->id))->assertRedirect();
        $this->actingAs($learner)->post(route('learn.schools.enroll', $school->id))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, SchoolMembership::where('user_id', $learner->id)->count());
        $this->assertSame(1, DB::table('school_notifications')->where('user_id', $learner->id)
            ->where('message', 'like', 'Enrollment confirmed%')->count());
        if (DB::getSchemaBuilder()->hasTable('school_enrollment_fee_ledger')) {
            $this->assertSame(1, DB::table('school_enrollment_fee_ledger')
                ->where('user_id', $learner->id)->count());
        }
    }

    public function test_double_manual_payment_submit_creates_one_payment(): void
    {
        config(['payments.amount_paisa' => 50000, 'payments.days' => 0, 'payments.lifetime' => true,
            'payments.manual.enabled' => true, 'payments.manual.demo' => true,
            'payments.manual.esewa_id' => 'ESEWA-OWNER-1']);
        $learner = User::factory()->create(['is_active' => true]);
        $payload = ['method' => 'esewa', 'sender_name' => 'Asha Rai',
            'sender' => '9800000001', 'reference' => 'TXN-DUP-1'];

        $this->actingAs($learner)->post(route('learn.payments.manual'), $payload)->assertRedirect();
        $payment = PremiumPayment::sole();
        // Same submit again: returns the existing payment, no duplicate.
        $this->actingAs($learner)->post(route('learn.payments.manual'), $payload)
            ->assertRedirect(route('learn.payments.show', $payment));
        $this->assertSame(1, PremiumPayment::count());
    }
}
