<?php
namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, User};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WaitlistQueueTest extends TestCase
{
    use RefreshDatabase;

    private function setupSchool(): array
    {
        $school = DrivingSchool::create(['name' => 'Queue School', 'status' => 'Approved']);
        $this->makePartner($school);
        $users = [];
        foreach (['Owner', 'Instructor', 'Student', 'Student', 'Student', 'Student'] as $role) {
            $u = User::factory()->create(['is_active' => true]);
            $school->memberships()->create(['user_id' => $u->id, 'role' => $role]);
            $users[] = $u;
        }
        [$owner, $teacher, $booker, $first, $second, $third] = $users;
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Car', 'registration' => 'QUEUE-1', 'transmission' => 'Manual']);
        $slots = [];
        foreach ([1, 2, 3] as $i) $slots[] = DrivingLesson::create(['lesson_vehicle_id' => $car->id,
            'starts_at' => now()->addDays($i), 'ends_at' => now()->addDays($i)->addHour(),
            'price_npr' => 1000, 'meeting_point' => 'School']);
        return [$school, $owner, $teacher, $booker, $first, $second, $third, $slots];
    }

    private function bookAndWait(array $setup, bool $secondWaits = true): array
    {
        [, , , $booker, $first, $second, , $slots] = $setup;
        $this->actingAs($booker)->post(route('learn.lessons.book', $slots[0]->id))->assertRedirect();
        $this->actingAs($first)->post(route('learn.lessons.waitlist', $slots[0]->id), ['action' => 'join'])->assertSessionHasNoErrors();
        if ($secondWaits) $this->actingAs($second)->post(route('learn.lessons.waitlist', $slots[0]->id), ['action' => 'join'])->assertSessionHasNoErrors();
        return $setup;
    }

    private function cancelBooking(User $booker): void
    {
        $booking = LessonBooking::where('learner_id', $booker->id)->where('status', 'Booked')->firstOrFail();
        $this->actingAs($booker)->delete(route('learn.lessons.cancel', $booking->id))->assertSessionHasNoErrors();
    }

    private function offerMessage(User $user): string
    {
        $until = Carbon::parse(DB::table('lesson_waitlist')->where('user_id', $user->id)->value('held_until'))
            ->timezone('Asia/Kathmandu')->format('d M Y H:i');
        return 'A lesson on your waitlist is available. You have until '.$until.' Nepal time to accept it.';
    }

    private function expireHold(User $user): void
    {
        DB::table('lesson_waitlist')->where('user_id', $user->id)->update(['held_until' => now()->subHour()]);
    }

    public function test_last_seat_race_loser_waits_and_is_offered_after_winner_cancels(): void
    {
        $setup = $this->setupSchool();
        [, , , , $winner, $loser, , $slots] = $setup;
        // Both learners go for the same last seat: exactly one booking
        // is made and the other learner is turned away, not double-booked.
        $this->actingAs($winner)->post(route('learn.lessons.book', $slots[0]->id))->assertSessionHasNoErrors();
        $this->actingAs($loser)->post(route('learn.lessons.book', $slots[0]->id))->assertSessionHasErrors('lesson');
        $this->assertSame(1, LessonBooking::where('driving_lesson_id', $slots[0]->id)->where('status', 'Booked')->count());
        $this->assertDatabaseMissing('lesson_bookings', ['learner_id' => $loser->id, 'status' => 'Booked']);
        // The loser joins the waitlist; when the winner cancels, the
        // seat is offered to the loser with the 24h hold.
        $this->actingAs($loser)->post(route('learn.lessons.waitlist', $slots[0]->id), ['action' => 'join'])->assertSessionHasNoErrors();
        $this->cancelBooking($winner);
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $loser->id, 'status' => 'Offered']);
        $this->assertDatabaseHas('school_notifications', ['user_id' => $loser->id, 'message' => $this->offerMessage($loser)]);
        $this->actingAs($loser)->post(route('learn.lessons.book', $slots[0]->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lesson_bookings', ['driving_lesson_id' => $slots[0]->id, 'learner_id' => $loser->id, 'status' => 'Booked']);
    }

    public function test_release_offers_earliest_joiner_first_with_a_24h_hold(): void
    {
        $setup = $this->setupSchool();
        [, , , $booker, $first, $second] = $setup;
        $this->bookAndWait($setup);
        $this->cancelBooking($booker);
        // Only the earliest joiner is offered, with a hold of about 24h.
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $first->id, 'status' => 'Offered']);
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $second->id, 'status' => 'Waiting']);
        $until = Carbon::parse(DB::table('lesson_waitlist')->where('user_id', $first->id)->value('held_until'));
        $this->assertTrue($until->greaterThan(now()->addHours(23)) && $until->lte(now()->addHours(24)));
        $this->assertDatabaseHas('school_notifications', ['user_id' => $first->id, 'message' => $this->offerMessage($first)]);
        $this->assertDatabaseMissing('school_notifications', ['user_id' => $second->id, 'kind' => 'waitlist-offer']);
    }

    public function test_hold_blocks_other_learners_but_not_the_holder(): void
    {
        $setup = $this->setupSchool();
        [, , , $booker, $first, $second, , $slots] = $setup;
        $this->bookAndWait($setup);
        $this->cancelBooking($booker);
        $this->actingAs($second)->post(route('learn.lessons.book', $slots[0]->id))->assertSessionHasErrors('lesson');
        $this->assertDatabaseMissing('lesson_bookings', ['learner_id' => $second->id, 'status' => 'Booked']);
        $this->actingAs($first)->post(route('learn.lessons.book', $slots[0]->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lesson_bookings', ['driving_lesson_id' => $slots[0]->id, 'learner_id' => $first->id, 'status' => 'Booked']);
        $this->assertDatabaseMissing('lesson_waitlist', ['user_id' => $first->id]);
    }

    public function test_expired_hold_advances_to_the_next_learner(): void
    {
        $setup = $this->setupSchool();
        [, , , $booker, $first, $second] = $setup;
        $this->bookAndWait($setup);
        $this->cancelBooking($booker);
        $this->expireHold($first);
        $this->artisan('waitlist:advance-expired-holds')->assertExitCode(0);
        // The first learner goes to the back of the queue, unnotified a
        // second time; the second learner is offered instead.
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $first->id, 'status' => 'Waiting']);
        $this->assertNull(DB::table('lesson_waitlist')->where('user_id', $first->id)->value('held_until'));
        $this->assertSame(1, DB::table('school_notifications')->where('user_id', $first->id)->where('kind', 'waitlist-offer')->count());
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $second->id, 'status' => 'Offered']);
        $this->assertDatabaseHas('school_notifications', ['user_id' => $second->id, 'message' => $this->offerMessage($second)]);
    }

    public function test_viewing_bookings_advances_an_expired_hold_without_the_scheduler(): void
    {
        $setup = $this->setupSchool();
        [, , , $booker, $first, $second] = $setup;
        $this->bookAndWait($setup);
        $this->cancelBooking($booker);
        $this->expireHold($first);
        // No artisan command: opening the bookings page advances it.
        $this->actingAs($second)->get(route('learn.lessons.bookings'))->assertOk();
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $first->id, 'status' => 'Waiting']);
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $second->id, 'status' => 'Offered']);
        $this->assertDatabaseHas('school_notifications', ['user_id' => $second->id, 'message' => $this->offerMessage($second)]);
    }

    public function test_lone_waiter_hold_lapses_and_the_seat_opens(): void
    {
        $setup = $this->setupSchool();
        [, , , $booker, $first, $second, , $slots] = $setup;
        $this->bookAndWait($setup, secondWaits: false);
        $this->cancelBooking($booker);
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $first->id, 'status' => 'Offered']);
        $this->expireHold($first);
        $this->artisan('waitlist:advance-expired-holds')->assertExitCode(0);
        // No one else is waiting, so the hold lapses without a new
        // offer and the seat opens to everyone, including a learner
        // who never joined the waitlist.
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $first->id, 'status' => 'Waiting']);
        $this->assertDatabaseMissing('lesson_waitlist', ['status' => 'Offered']);
        $this->actingAs($second)->post(route('learn.lessons.book', $slots[0]->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lesson_bookings', ['driving_lesson_id' => $slots[0]->id, 'learner_id' => $second->id, 'status' => 'Booked']);
    }

    public function test_second_freeing_reoffers_the_earlier_waiter(): void
    {
        $setup = $this->setupSchool();
        [, , , $booker, $first, $second, , $slots] = $setup;
        $this->bookAndWait($setup);
        $this->cancelBooking($booker);
        $this->expireHold($first);
        $this->artisan('waitlist:advance-expired-holds')->assertExitCode(0);
        $this->actingAs($second)->post(route('learn.lessons.book', $slots[0]->id))->assertSessionHasNoErrors();
        $this->actingAs($second)->delete(route('learn.lessons.cancel', LessonBooking::where('learner_id', $second->id)->firstOrFail()->id))
            ->assertSessionHasNoErrors();
        // The seat freed a second time, and the earlier waiter — who
        // missed their first offer — is offered again and notified again.
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $first->id, 'status' => 'Offered']);
        $this->assertSame(2, DB::table('school_notifications')->where('user_id', $first->id)->where('kind', 'waitlist-offer')->count());
    }

    public function test_leaving_with_an_offer_advances_the_queue(): void
    {
        $setup = $this->setupSchool();
        [, , , $booker, $first, $second, , $slots] = $setup;
        $this->bookAndWait($setup);
        $this->cancelBooking($booker);
        $this->actingAs($first)->post(route('learn.lessons.waitlist', $slots[0]->id), ['action' => 'leave'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('lesson_waitlist', ['user_id' => $first->id]);
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $second->id, 'status' => 'Offered']);
        $this->assertDatabaseHas('school_notifications', ['user_id' => $second->id, 'message' => $this->offerMessage($second)]);
    }

    public function test_position_shows_in_the_booked_list(): void
    {
        $setup = $this->setupSchool();
        [, , , , $first, $second] = $setup;
        $this->bookAndWait($setup);
        $this->actingAs($first)->get(route('learn.lessons', ['availability' => 'booked']))->assertOk()
            ->assertSee('You are number 1 in the waitlist queue.');
        $this->actingAs($second)->get(route('learn.lessons', ['availability' => 'booked']))->assertOk()
            ->assertSee('You are number 2 in the waitlist queue.');
    }

    public function test_held_seat_shows_in_the_available_list(): void
    {
        $setup = $this->setupSchool();
        [, , , $booker, $first] = $setup;
        $this->bookAndWait($setup, secondWaits: false);
        $this->cancelBooking($booker);
        $until = Carbon::parse(DB::table('lesson_waitlist')->where('user_id', $first->id)->value('held_until'))
            ->timezone('Asia/Kathmandu')->format('d M Y H:i');
        $this->actingAs($first)->get(route('learn.lessons'))->assertOk()
            ->assertSee('This seat is held for you until '.$until.' Nepal time.');
    }

    public function test_reschedule_respects_an_active_hold(): void
    {
        $setup = $this->setupSchool();
        [, , , $booker, $first, , $third, $slots] = $setup;
        $this->bookAndWait($setup, secondWaits: false);
        $this->cancelBooking($booker);
        $this->actingAs($third)->post(route('learn.lessons.book', $slots[2]->id))->assertRedirect();
        $booking = LessonBooking::where('learner_id', $third->id)->firstOrFail();
        $this->actingAs($third)->post(route('learn.lessons.reschedule.save', $booking->id), ['lesson_id' => $slots[0]->id])
            ->assertSessionHasErrors('lesson_id');
        $this->assertSame($slots[2]->id, $booking->fresh()->driving_lesson_id);
    }

    public function test_instructor_cancel_notifies_the_offered_learner(): void
    {
        $setup = $this->setupSchool();
        [, , $teacher, $booker, $first, , , $slots] = $setup;
        $this->bookAndWait($setup, secondWaits: false);
        $this->cancelBooking($booker);
        $this->actingAs($teacher)->delete(route('learn.instructor.lessons.cancel', $slots[0]->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $first->id, 'status' => 'Cancelled']);
        $this->assertDatabaseHas('school_notifications', ['user_id' => $first->id, 'message' => 'A lesson on your waitlist was cancelled by the instructor.']);
    }

    public function test_same_day_cancellation_offer_ends_at_lesson_start_not_24h(): void
    {
        $setup = $this->setupSchool();
        [, , , $booker, $first, , , $slots] = $setup;
        // Lesson starts in 2 hours: a seat opening now cannot be held
        // for 24 hours, booking closes at the start time.
        $startsAt = now()->addHours(2);
        $slots[0]->update(['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHour()]);
        $this->bookAndWait($setup, false);
        $this->cancelBooking($booker);
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $first->id, 'status' => 'Offered']);
        $until = Carbon::parse(DB::table('lesson_waitlist')->where('user_id', $first->id)->value('held_until'));
        $this->assertSame($startsAt->format('Y-m-d H:i:s'), $until->format('Y-m-d H:i:s'), "held_until {$until} should equal lesson start {$startsAt}");
        $this->assertDatabaseHas('school_notifications', ['user_id' => $first->id, 'message' => $this->offerMessage($first)]);
        // The holder can still accept before the lesson starts.
        $this->actingAs($first)->post(route('learn.lessons.book', $slots[0]->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lesson_bookings', ['driving_lesson_id' => $slots[0]->id, 'learner_id' => $first->id, 'status' => 'Booked']);
    }
}
