<?php

namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PracticeJourneyTest extends TestCase
{
    use RefreshDatabase;

    private function schoolWithLesson(string $bookingMode = 'practice'): array
    {
        $instructor = User::factory()->create(['is_active' => true, 'name' => 'Sita Tamang']);
        $school = DrivingSchool::create([
            'name' => 'Nepal Driving Center', 'address' => 'Chabahil, Kathmandu',
            'status' => 'Approved', 'booking_mode' => $bookingMode, 'phone' => '01-5551234',
        ]);
        $this->makePartner($school);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        $vehicle = LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'DEMO-SCENARIO-1', 'transmission' => 'Manual',
        ]);
        $lesson = DrivingLesson::create([
            'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(3)->setTime(9, 0), 'ends_at' => now()->addDays(3)->setTime(10, 0),
            'price_npr' => 1000, 'meeting_point' => 'Chabahil, Kathmandu', 'cancelled' => false,
        ]);

        return [$school, $instructor, $vehicle, $lesson];
    }

    public function test_enrollment_simulated_payment_activates_premium_and_notifies(): void
    {
        [$school] = $this->schoolWithLesson();
        $learner = User::factory()->create(['is_active' => true]);
        $this->assertFalse($learner->hasPremium());

        $this->actingAs($learner)->get(route('learn.schools'))
            ->assertOk()
            ->assertSee('Practice mode. This action updates your account and notifications. Payments are simulated, and practice bookings do not reserve a real seat or contact a school.')
            ->assertSee('Enroll and simulate payment');

        $this->actingAs($learner)->post(route('learn.schools.enroll', $school->id))->assertRedirect();

        $this->assertDatabaseHas('school_memberships', [
            'driving_school_id' => $school->id, 'user_id' => $learner->id,
            'role' => 'Student', 'enrollment_status' => 'Active',
        ]);
        $this->assertTrue($learner->fresh()->hasPremium());
        $notification = DB::table('school_notifications')->where('user_id', $learner->id)->sole();
        $this->assertStringContainsString('Practice enrollment confirmed at Nepal Driving Center', $notification->message);
        $this->assertSame(route('learn.account'), $notification->link);

        $this->actingAs($learner)->get(route('learn.account'))
            ->assertOk()
            ->assertSee('Nepal Driving Center')
            ->assertSee('Enrollment')
            ->assertSee('Active')
            ->assertSee('Premium access')
            ->assertSee('Included while enrollment is active');

        // Premium lasts only while enrollment is active.
        SchoolMembership::where('user_id', $learner->id)->update(['enrollment_status' => 'Ended']);
        $this->assertFalse($learner->fresh()->hasPremium());
    }

    public function test_booking_notification_opens_confirmed_booking_with_details(): void
    {
        [, , , $lesson] = $this->schoolWithLesson();
        $learner = User::factory()->create(['is_active' => true]);

        $this->actingAs($learner)->get(route('learn.lessons'))
            ->assertOk()
            ->assertSee('Practice mode. This action updates your account and notifications.');

        $this->actingAs($learner)->post(route('learn.lessons.book', $lesson->id))
            ->assertRedirect(route('learn.lessons.bookings'))
            ->assertSessionHas('success', 'Practice booking confirmed');

        $booking = LessonBooking::where('learner_id', $learner->id)->sole();
        $notification = DB::table('school_notifications')->where('user_id', $learner->id)->sole();
        $this->assertStringContainsString('Practice booking confirmed at Nepal Driving Center with Sita Tamang', $notification->message);
        $this->assertStringContainsString('Status: Practice booking confirmed. Payments are simulated', $notification->message);
        $this->assertSame(route('learn.lessons.bookings').'#booking-'.$booking->id, $notification->link);

        $this->actingAs($learner)->get(route('learn.lessons.bookings'))
            ->assertOk()->assertSee('Practice booking confirmed')->assertSee('Nepal Driving Center')
            ->assertSee('Practice mode. This action updates your account and notifications.')
            ->assertDontSee('Next: attend on')->assertDontSee('Arrange payment directly')
            ->assertDontSee('01-5551234')->assertDontSee('DEMO-SCENARIO-1');
    }

    public function test_waitlist_shows_in_account_and_offer_links_to_acceptance(): void
    {
        [, , , $lesson] = $this->schoolWithLesson();
        $booked = User::factory()->create(['is_active' => true]);
        $waiter = User::factory()->create(['is_active' => true]);
        LessonBooking::create(['driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id,
            'learner_id' => $booked->id, 'status' => 'Booked']);

        $this->actingAs($waiter)->post(route('learn.lessons.waitlist', $lesson->id), ['action' => 'join'])
            ->assertRedirect();
        $this->actingAs($waiter)->get(route('learn.lessons.bookings'))
            ->assertOk()->assertSee('Waitlisted')->assertSee('Nepal Driving Center');

        $booking = LessonBooking::where('learner_id', $booked->id)->sole();
        $this->actingAs($booked)->delete(route('learn.lessons.cancel', $booking->id))->assertRedirect();

        $offer = DB::table('school_notifications')->where('user_id', $waiter->id)
            ->where('kind', 'waitlist-offer')->sole();
        $this->assertStringContainsString('Nepal time to accept it.', $offer->message);
        $this->assertSame(route('learn.lessons', ['lesson' => $lesson->id]).'#lesson-'.$lesson->id, $offer->link);

        $this->actingAs($waiter)->get(route('learn.lessons.bookings'))
            ->assertOk()->assertSee('Seat offered')->assertSee('Accept this seat');

        // The holder sees the held seat in Available as an offer to
        // accept; guests and other learners do not see it there at
        // all, since they cannot book it.
        $this->actingAs($waiter)->get(route('learn.lessons'))
            ->assertOk()->assertSee('Accept seat offer')
            ->assertSee('This seat is held for you until');
        auth()->logout();
        $this->get(route('learn.lessons'))
            ->assertOk()->assertDontSee('This seat is held for the next learner in line until')
            ->assertDontSee('Seat held')->assertDontSee('Sign in to book this course')
            ->assertDontSee('Arrange payment directly with the school after booking.');
        $other = User::factory()->create(['is_active' => true]);
        $this->actingAs($other)->get(route('learn.lessons'))
            ->assertOk()->assertDontSee('This seat is held for the next learner in line until')
            ->assertDontSee('Seat held')->assertDontSee('Accept seat offer');
        $this->actingAs($waiter)->post(route('learn.lessons.book', $lesson->id))
            ->assertRedirect(route('learn.lessons.bookings'));
        $this->actingAs($waiter)->get(route('learn.lessons.bookings'))
            ->assertOk()->assertSee('Practice booking confirmed')->assertDontSee('<strong>Waitlisted</strong>', false);
    }

    public function test_live_booking_mode_hides_practice_notice(): void
    {
        $this->schoolWithLesson('live');
        $learner = User::factory()->create(['is_active' => true]);

        $this->actingAs($learner)->get(route('learn.lessons'))
            ->assertOk()
            ->assertDontSee('Practice mode. This action updates your account and notifications.');
        $this->actingAs($learner)->get(route('learn.schools'))
            ->assertOk()
            ->assertDontSee('Practice mode. This action updates your account and notifications.');
    }
}
