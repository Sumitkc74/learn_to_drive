<?php

namespace Tests\Feature;

use App\Models\{ClassPackage, DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PrivateLessonRequest, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BookingModeSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private function practiceSchool(): array
    {
        $owner = User::factory()->create(['is_active' => true, 'name' => 'School Owner']);
        $instructor = User::factory()->create(['is_active' => true, 'name' => 'Sita Tamang']);
        $school = DrivingSchool::create([
            'name' => 'Nepal Driving Center', 'address' => 'Chabahil, Kathmandu',
            'status' => 'Approved', 'booking_mode' => 'practice', 'phone' => '01-5551234',
            'package_14_price_paisa' => 800000, 'package_30_price_paisa' => 1500000,
            'enrollment_fee_paisa' => 10000,
        ]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $owner->id, 'role' => 'Owner']);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        $vehicle = LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'Ba 1 Cha 1234', 'transmission' => 'Manual',
        ]);

        return [$school, $owner, $instructor, $vehicle];
    }

    private function lesson(LessonVehicle $vehicle, int $daysAhead): DrivingLesson
    {
        return DrivingLesson::create([
            'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays($daysAhead)->setTime(9, 0),
            'ends_at' => now()->addDays($daysAhead)->setTime(10, 0),
            'price_npr' => 1000, 'meeting_point' => 'Chabahil, Kathmandu', 'cancelled' => false,
        ]);
    }

    public function test_practice_records_stay_practice_after_school_flips_live(): void
    {
        [$school, $owner, $instructor, $vehicle] = $this->practiceSchool();
        $lesson = $this->lesson($vehicle, 3);
        $learner = User::factory()->create(['is_active' => true]);

        // Practice enrollment, booking and package.
        $this->actingAs($learner)->post(route('learn.schools.enroll', $school->id))->assertRedirect();
        $this->actingAs($learner)->post(route('learn.lessons.book', $lesson->id))->assertRedirect();
        $this->actingAs($learner)->post(route('learn.schools.packages', $school->id), [
            'days' => 14,
            'start_date' => now('Asia/Kathmandu')->addDays(5)->toDateString(),
            'daily_time' => '11:00', 'session_minutes' => 60,
        ])->assertSessionHas('success');

        $membership = SchoolMembership::where('user_id', $learner->id)->sole();
        $booking = LessonBooking::where('learner_id', $learner->id)->sole();
        $package = ClassPackage::where('user_id', $learner->id)->sole();
        $this->assertSame('practice', $membership->booking_mode);
        $this->assertSame('practice', $booking->booking_mode);
        $this->assertSame('practice', $package->booking_mode);

        // Practice booking did not notify the instructor; staff saw a
        // clearly labelled practice enrollment.
        $this->assertSame(0, DB::table('school_notifications')->where('user_id', $instructor->id)->count());
        $this->assertDatabaseHas('school_notifications', [
            'user_id' => $owner->id,
            'message' => 'Practice enrollment: '.$learner->name.' enrolled at Nepal Driving Center.',
        ]);

        // Flip to live: old records stay practice everywhere.
        $school->update(['booking_mode' => 'live']);
        $this->assertTrue($booking->fresh()->isPracticeBooking());
        $this->assertTrue($membership->fresh()->isPracticeBooking());
        $this->assertTrue($package->fresh()->isPracticeBooking());

        config(['schools.payments_enabled' => true, 'payments.khalti_key' => 'test-secret']);
        $this->actingAs($learner)->get(route('learn.lessons.bookings'))
            ->assertOk()
            ->assertSee('Practice booking confirmed')
            ->assertSee('Practice mode. This action updates your account and notifications.')
            ->assertDontSee('Pay online')
            ->assertDontSee('Arrange payment directly')
            ->assertDontSee('01-5551234');
        $this->actingAs($learner)->get(route('learn.account'))
            ->assertOk()->assertSee('Practice enrollment');
        $this->actingAs($learner)->get(route('learn.schools.show', $school->id))
            ->assertOk()->assertSee('Practice package');

        // Checkout rejects the practice booking server-side.
        $this->actingAs($learner)->post(route('learn.lesson-payment.checkout', $booking->id), ['gateway' => 'khalti'])
            ->assertUnprocessable();
        $this->assertDatabaseCount('school_lesson_payments', 0);

        // A new live booking is stored live and notifies the instructor.
        $liveLesson = $this->lesson($vehicle, 4);
        $liveLearner = User::factory()->create(['is_active' => true]);
        $this->actingAs($liveLearner)->post(route('learn.lessons.book', $liveLesson->id))
            ->assertRedirect()->assertSessionHas('success', 'Driving lesson booked.');
        $liveBooking = LessonBooking::where('learner_id', $liveLearner->id)->sole();
        $this->assertSame('live', $liveBooking->booking_mode);
        $this->assertDatabaseHas('school_notifications', [
            'user_id' => $instructor->id,
            'message' => 'A learner booked your driving lesson. Check your lesson schedule.',
        ]);
        $this->actingAs($liveLearner)->get(route('learn.lessons.bookings'))
            ->assertOk()->assertSee('Confirmed')->assertSee('01-5551234');
    }

    public function test_live_paid_enrollment_requires_verified_payment(): void
    {
        [$school] = $this->practiceSchool();
        $school->update(['booking_mode' => 'live']);
        $learner = User::factory()->create(['is_active' => true]);

        $this->actingAs($learner)->post(route('learn.schools.enroll', $school->id))
            ->assertSessionHasErrors('school');
        $this->assertDatabaseMissing('school_memberships', ['user_id' => $learner->id]);
        $this->assertFalse($learner->fresh()->hasPremium());

        // A free live enrollment needs no payment and stores live mode.
        $school->update(['enrollment_fee_paisa' => 0]);
        $this->actingAs($learner)->post(route('learn.schools.enroll', $school->id))->assertRedirect();
        $membership = SchoolMembership::where('user_id', $learner->id)->sole();
        $this->assertSame('live', $membership->booking_mode);
        $this->assertSame('Active', $membership->enrollment_status);
    }

    public function test_practice_private_request_stays_practice_after_flip(): void
    {
        [$school, , $instructor, $vehicle] = $this->practiceSchool();
        $learner = User::factory()->create(['is_active' => true]);
        $start = now('Asia/Kathmandu')->addDays(3)->setTime(13, 0);

        $this->actingAs($learner)->post(route('learn.private-lessons.store'), [
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => $start->format('Y-m-d\TH:i'),
            'duration' => 60, 'meeting_point' => 'Chabahil, Kathmandu',
        ])->assertRedirect();

        $request = PrivateLessonRequest::sole();
        $this->assertSame('practice', $request->booking_mode);
        $this->assertDatabaseHas('school_notifications', [
            'user_id' => $instructor->id,
            'message' => 'Practice request: a learner requested a simulated private session. No real seat is reserved.',
        ]);

        $school->update(['booking_mode' => 'live']);
        $request->update(['status' => 'PriceProposed', 'proposed_price_npr' => 1500]);
        $this->actingAs($learner)->post(route('learn.private-lessons.accept-price', $request->id))
            ->assertRedirect();

        $booking = LessonBooking::where('learner_id', $learner->id)->sole();
        $this->assertSame('practice', $booking->booking_mode);
        $this->assertDatabaseHas('school_notifications', [
            'user_id' => $instructor->id,
            'message' => 'Practice booking: the learner accepted your proposed price for the simulated private session.',
        ]);
    }
}
