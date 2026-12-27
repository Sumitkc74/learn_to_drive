<?php

namespace Tests\Feature;

use App\Models\{ClassPackage, DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PackageAppointment, SchoolMembership, User};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Slice C: booking-concurrency invariants not already covered by
// SliceBSchoolsBookingTest (last-seat loser, package capacity,
// private-accept overlap, waitlist join) or WaitlistQueueTest
// (offer holds). SQLite has no row locks, so — like Slice B — each
// invariant is exercised sequentially in racing order (the second
// request must lose and leave exactly one winner) and the lock
// order itself is pinned by source position. True parallel
// verification needs PostgreSQL (CI runs this suite there too).
class BookingConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function school(string $name = 'Concurrency Academy'): DrivingSchool
    {
        return DrivingSchool::create([
            'name' => $name, 'address' => 'Baneshwor, Kathmandu',
            'phone' => '01-1234567', 'status' => 'Approved',
            'booking_mode' => 'practice',
            'package_14_price_paisa' => 1000000, 'package_30_price_paisa' => 1800000,
        ]);
    }

    private function slot(DrivingSchool $school, $startsAt): DrivingLesson
    {
        $teacher = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id,
            'user_id' => $teacher->id, 'role' => 'Instructor']);
        $car = LessonVehicle::create(['driving_school_id' => $school->id,
            'instructor_id' => $teacher->id, 'name' => 'Training car',
            'registration' => 'REG-'.$teacher->id, 'transmission' => 'Manual']);
        return DrivingLesson::create(['lesson_vehicle_id' => $car->id,
            'starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHour(),
            'price_npr' => 1500, 'meeting_point' => 'Reception']);
    }

    public function test_cancel_frees_the_unique_claim_for_the_racing_loser(): void
    {
        $slot = $this->slot($this->school(), now()->addDays(2));
        $winner = User::factory()->create(['is_active' => true]);
        $loser = User::factory()->create(['is_active' => true]);

        $this->actingAs($winner)->post(route('learn.lessons.book', $slot))
            ->assertSessionHasNoErrors();
        $this->actingAs($loser)->post(route('learn.lessons.book', $slot))
            ->assertSessionHasErrors('lesson');

        $booking = LessonBooking::where('learner_id', $winner->id)->firstOrFail();
        $this->actingAs($winner)->delete(route('learn.lessons.cancel', $booking))
            ->assertSessionHasNoErrors();
        // The claim is released, not just the status flipped: without
        // active_lesson_id = null the unique index would block every
        // future booking of this lesson forever.
        $this->assertNull($booking->fresh()->active_lesson_id);
        $this->assertSame('Cancelled', $booking->fresh()->status);

        // Double-cancel (double-click / retry) is a no-op, not an
        // error and not a second state change.
        $this->actingAs($winner)->delete(route('learn.lessons.cancel', $booking))
            ->assertSessionHasNoErrors();
        $this->assertSame('Cancelled', $booking->fresh()->status);

        // Now the loser can take the freed seat; exactly one active
        // booking stands and it is theirs.
        $this->actingAs($loser)->post(route('learn.lessons.book', $slot))
            ->assertSessionHasNoErrors();
        $active = LessonBooking::where('status', 'Booked')->get();
        $this->assertCount(1, $active);
        $this->assertSame($loser->id, $active->first()->learner_id);
        $this->assertSame($slot->id, $active->first()->active_lesson_id);
    }

    public function test_learner_cannot_hold_two_partially_overlapping_lessons(): void
    {
        // Partial overlap (starts 30 minutes into the first lesson,
        // different school): an exact-start equality check would miss
        // this; the overlap window must not.
        $start = now()->addDays(2)->startOfHour();
        $first = $this->slot($this->school('Overlap A'), $start);
        $second = $this->slot($this->school('Overlap B'), $start->copy()->addMinutes(30));
        $learner = User::factory()->create(['is_active' => true]);

        $this->actingAs($learner)->post(route('learn.lessons.book', $first))
            ->assertSessionHasNoErrors();
        $this->actingAs($learner)->post(route('learn.lessons.book', $second))
            ->assertSessionHasErrors('lesson');
        $this->assertSame(1, LessonBooking::where('status', 'Booked')->count());
        $this->assertSame($first->id,
            LessonBooking::where('status', 'Booked')->firstOrFail()->driving_lesson_id);
    }

    public function test_package_double_submit_creates_one_package(): void
    {
        $school = $this->school();
        $this->slot($school, now()->addDay()); // instructor/vehicle pair
        $learner = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id,
            'user_id' => $learner->id, 'role' => 'Student',
            'enrollment_status' => 'Active']);
        $payload = ['days' => 14,
            'start_date' => now('Asia/Kathmandu')->addDays(3)->toDateString(),
            'daily_time' => '09:00', 'session_minutes' => 60];

        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', $payload)
            ->assertSessionHas('success');
        // Double-click / resubmit after a slow response: the learner
        // is already busy at that daily time, so the retry is refused
        // and no second package or appointment set appears.
        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', $payload)
            ->assertSessionHasErrors('daily_time');
        $this->assertSame(1, ClassPackage::count());
        $this->assertSame(14, PackageAppointment::where('status', 'Booked')->count());
    }

    public function test_lesson_booking_overlapping_own_package_is_refused(): void
    {
        // Cross-system race: a package appointment and a one-off lesson
        // for the same learner at the same time. Whichever is created
        // second must lose (package-first order here; lesson-first is
        // covered by the package learner-busy check in Slice B).
        $school = $this->school();
        $this->slot($school, now()->addDay()); // instructor/vehicle pair
        $learner = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id,
            'user_id' => $learner->id, 'role' => 'Student',
            'enrollment_status' => 'Active']);
        $startDate = now('Asia/Kathmandu')->addDays(3)->toDateString();
        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $startDate,
            'daily_time' => '09:00', 'session_minutes' => 60,
        ])->assertSessionHas('success');

        // A lesson at another school overlapping day one, 09:00 Nepal.
        $lessonStart = Carbon::parse($startDate.' 09:30', 'Asia/Kathmandu')->utc();
        $lesson = $this->slot($this->school('Elsewhere Academy'), $lessonStart);
        $this->actingAs($learner)->post(route('learn.lessons.book', $lesson))
            ->assertSessionHasErrors('lesson');
        $this->assertSame(0, LessonBooking::where('status', 'Booked')->count());
        $this->assertSame(1, ClassPackage::count());
    }

    public function test_lesson_book_and_cancel_lock_order_is_pinned(): void
    {
        // SQLite cannot prove lock order by running, so pin it in
        // source (same approach as Slice B): booking serializes the
        // learner row before the lesson row; cancelling takes the
        // lesson row before the booking row, then releases the
        // waitlist inside the same transaction. Reversing a pair
        // reopens the overlap race or a deadlock against waitlist
        // release, which locks lesson-then-waitlist.
        $controller = file_get_contents(
            app_path('Http/Controllers/Learner/DrivingLessonController.php'));
        $book = substr($controller, strpos($controller, 'function book('));
        $book = substr($book, 0, strpos($book, 'function cancel('));
        $this->assertLessThan(
            strpos($book, 'DrivingLesson::availableProvider()->lockForUpdate()'),
            strpos($book, 'User::whereKey($request->user()->id)->lockForUpdate()'),
            'book() must lock the user row before the lesson row');

        $cancel = substr($controller, strpos($controller, 'function cancel('));
        $this->assertLessThan(
            strpos($cancel, 'LessonBooking::whereKey($record->id)->lockForUpdate()'),
            strpos($cancel, 'DrivingLesson::whereKey($record->driving_lesson_id)->lockForUpdate()'),
            'cancel() must lock the lesson row before the booking row');
        $this->assertLessThan(
            strpos($cancel, 'LessonWaitlist::released($slot->id)'),
            strpos($cancel, "'active_lesson_id' => null"),
            'cancel() must release the claim before offering the seat');

        $waitlist = file_get_contents(app_path('Services/LessonWaitlist.php'));
        $released = substr($waitlist, strpos($waitlist, 'function releasedLocked'));
        $this->assertLessThan(
            strpos($released, "DB::table('lesson_waitlist')"),
            strpos($released, "DB::table('driving_lessons')->where('id', \$lesson)->lockForUpdate()"),
            'waitlist release must lock the lesson row before waitlist rows');
    }
}
