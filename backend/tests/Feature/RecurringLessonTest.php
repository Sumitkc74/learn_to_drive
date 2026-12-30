<?php
namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonSchedule, LessonVehicle, PrivateLessonRequest, User};
use App\Services\RecurringLessonGenerator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecurringLessonTest extends TestCase
{
    use RefreshDatabase;

    private function setupSchool(): array
    {
        $school = DrivingSchool::create(['name' => 'Recurring School', 'status' => 'Approved']);
        $this->makePartner($school);
        $users = [];
        foreach (['Owner', 'Instructor', 'Student', 'Student'] as $role) {
            $u = User::factory()->create(['is_active' => true]);
            $school->memberships()->create(['user_id' => $u->id, 'role' => $role]);
            $users[] = $u;
        }
        [$owner, $teacher, $learner, $other] = $users;
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Car', 'registration' => 'RECUR-1', 'transmission' => 'Manual']);
        return [$school, $owner, $teacher, $learner, $other, $car];
    }

    public function test_schedule_uses_nepal_midnight_and_orders_the_selected_day(): void
    {
        [, , $teacher, , , $car] = $this->setupSchool();
        $day = Carbon::parse('2030-03-15', 'Asia/Kathmandu')->utc();
        foreach ([1440, 1439, 0, -1] as $offset) {
            $start = $day->copy()->addMinutes($offset);
            DrivingLesson::create([
                'lesson_vehicle_id' => $car->id, 'starts_at' => $start,
                'ends_at' => $start->copy()->addHour(), 'price_npr' => 1000,
                'meeting_point' => 'Office',
            ]);
        }
        $this->actingAs($teacher)
            ->get(route('learn.instructor.lessons', ['lesson_date' => '2030-03-15']))
            ->assertOk()
            ->assertViewHas('lessons', fn ($lessons) => $lessons->total() === 2
                && $lessons->first()->starts_at->equalTo($day)
                && $lessons->last()->starts_at->equalTo($day->copy()->addMinutes(1439)));
        $this->get(route('learn.instructor.lessons', ['lesson_date' => '2030-02-30']))
            ->assertSessionHasErrors('lesson_date');
    }

    private function expectedStarts(array $days, string $time): array
    {
        $starts = [];
        $day = now('Asia/Kathmandu')->startOfDay();
        $last = $day->copy()->addDays(RecurringLessonGenerator::HORIZON_DAYS);
        for ($d = $day->copy(); $d->lte($last); $d->addDay()) {
            if (!in_array($d->dayOfWeek, $days, true)) continue;
            $start = Carbon::parse($d->toDateString().' '.$time, 'Asia/Kathmandu')->second(0)->utc();
            if ($start->isFuture()) $starts[] = $start;
        }
        return $starts;
    }

    private function createSchedule(User $teacher, LessonVehicle $car, array $days = [1, 3, 5]): LessonSchedule
    {
        $this->actingAs($teacher)->post(route('learn.instructor.lesson-schedules.store'), [
            'lesson_vehicle_id' => $car->id, 'days' => $days, 'start_time' => '09:00',
            'duration' => 60, 'price_npr' => 1000, 'meeting_point' => 'School',
        ])->assertSessionHasNoErrors();
        return LessonSchedule::firstOrFail();
    }

    public function test_creating_a_schedule_publishes_the_next_four_weeks(): void
    {
        [, , $teacher, , , $car] = $this->setupSchool();
        $schedule = $this->createSchedule($teacher, $car);
        $expected = $this->expectedStarts([1, 3, 5], '09:00');
        $this->assertCount(count($expected), DrivingLesson::where('lesson_schedule_id', $schedule->id)->get());
        $first = $expected[0];
        $this->assertDatabaseHas('driving_lessons', [
            'lesson_schedule_id' => $schedule->id, 'lesson_vehicle_id' => $car->id,
            'starts_at' => $first->toDateTimeString(), 'ends_at' => $first->copy()->addHour()->toDateTimeString(),
            'price_npr' => 1000, 'meeting_point' => 'School', 'cancelled' => false,
        ]);
        // Nepal-time mornings, not UTC mornings.
        $this->assertSame('09:00', $first->copy()->timezone('Asia/Kathmandu')->format('H:i'));
    }

    public function test_generating_twice_creates_no_duplicates(): void
    {
        [, , $teacher, , , $car] = $this->setupSchool();
        $schedule = $this->createSchedule($teacher, $car);
        $count = DrivingLesson::where('lesson_schedule_id', $schedule->id)->count();
        $this->artisan('lessons:generate-recurring')->assertExitCode(0);
        $this->assertSame($count, DrivingLesson::where('lesson_schedule_id', $schedule->id)->count());
    }

    public function test_overlapping_lesson_blocks_that_slot(): void
    {
        [, , $teacher, , , $car] = $this->setupSchool();
        $expected = $this->expectedStarts([1, 3, 5], '09:00');
        $blocked = $expected[0];
        // A one-off lesson already occupies the first pattern slot.
        $this->actingAs($teacher)->post(route('learn.instructor.lessons.store'), [
            'lesson_vehicle_id' => $car->id,
            'starts_at' => $blocked->copy()->timezone('Asia/Kathmandu')->format('Y-m-d\TH:i'),
            'duration' => 60, 'price_npr' => 1000, 'meeting_point' => 'School',
        ])->assertSessionHasNoErrors();
        $schedule = $this->createSchedule($teacher, $car);
        $this->assertSame(count($expected) - 1, DrivingLesson::where('lesson_schedule_id', $schedule->id)->count());
        $this->assertDatabaseMissing('driving_lessons', ['lesson_schedule_id' => $schedule->id, 'starts_at' => $blocked->toDateTimeString()]);
        $this->assertDatabaseHas('driving_lessons', ['lesson_schedule_id' => null, 'starts_at' => $blocked->toDateTimeString()]);
    }

    public function test_private_proposal_blocks_that_generated_slot(): void
    {
        [$school, , $teacher, $learner, , $car] = $this->setupSchool();
        $expected = $this->expectedStarts([1, 3, 5], '09:00');
        $blocked = $expected[0];
        PrivateLessonRequest::create([
            'learner_id' => $learner->id, 'driving_school_id' => $school->id,
            'instructor_id' => $teacher->id, 'lesson_vehicle_id' => $car->id,
            'starts_at' => $blocked, 'duration_minutes' => 60,
            'meeting_point' => 'School', 'status' => 'PriceProposed', 'proposed_price_npr' => 1500,
        ]);
        $schedule = $this->createSchedule($teacher, $car);
        $this->assertSame(count($expected) - 1, DrivingLesson::where('lesson_schedule_id', $schedule->id)->count());
        $this->assertDatabaseMissing('driving_lessons', ['lesson_schedule_id' => $schedule->id, 'starts_at' => $blocked->toDateTimeString()]);
    }

    public function test_pause_stops_generation_and_resume_restarts_it(): void
    {
        [, , $teacher, , , $car] = $this->setupSchool();
        $schedule = $this->createSchedule($teacher, $car);
        $lesson = DrivingLesson::where('lesson_schedule_id', $schedule->id)->firstOrFail();
        $lesson->delete();
        $this->actingAs($teacher)->post(route('learn.instructor.lesson-schedules.toggle', $schedule->id))->assertSessionHasNoErrors();
        $this->assertFalse($schedule->fresh()->active);
        $this->artisan('lessons:generate-recurring')->assertExitCode(0);
        $this->assertDatabaseMissing('driving_lessons', ['id' => $lesson->id]);
        $this->actingAs($teacher)->post(route('learn.instructor.lesson-schedules.toggle', $schedule->id))->assertSessionHasNoErrors();
        $this->assertTrue($schedule->fresh()->active);
        // Resuming re-publishes at once, without waiting for the daily job.
        $this->assertDatabaseHas('driving_lessons', ['lesson_schedule_id' => $schedule->id, 'starts_at' => $lesson->starts_at->toDateTimeString()]);
    }

    public function test_deleting_a_schedule_keeps_existing_lessons(): void
    {
        [, , $teacher, , , $car] = $this->setupSchool();
        $schedule = $this->createSchedule($teacher, $car);
        $count = DrivingLesson::where('lesson_schedule_id', $schedule->id)->count();
        $this->assertGreaterThan(0, $count);
        $this->actingAs($teacher)->delete(route('learn.instructor.lesson-schedules.destroy', $schedule->id))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('lesson_schedules', ['id' => $schedule->id]);
        $this->assertSame($count, DrivingLesson::whereNull('lesson_schedule_id')->where('cancelled', false)->count());
        $this->artisan('lessons:generate-recurring')->assertExitCode(0);
        $this->assertSame($count, DrivingLesson::count());
    }

    public function test_cancelling_one_generated_lesson_leaves_the_rest(): void
    {
        [, , $teacher, , , $car] = $this->setupSchool();
        $schedule = $this->createSchedule($teacher, $car);
        $lessons = DrivingLesson::where('lesson_schedule_id', $schedule->id)->orderBy('starts_at')->get();
        $this->assertGreaterThan(1, $lessons->count());
        $this->actingAs($teacher)->delete(route('learn.instructor.lessons.cancel', $lessons[0]->id))->assertSessionHasNoErrors();
        $this->assertTrue($lessons[0]->fresh()->cancelled);
        $this->assertFalse($lessons[1]->fresh()->cancelled);
    }

    public function test_generated_lessons_appear_on_the_public_list_and_can_be_booked(): void
    {
        [, , $teacher, $learner, , $car] = $this->setupSchool();
        $schedule = $this->createSchedule($teacher, $car);
        $lesson = DrivingLesson::where('lesson_schedule_id', $schedule->id)->orderBy('starts_at')->firstOrFail();
        $this->actingAs($learner)->get(route('learn.lessons'))->assertOk()
            ->assertSee($lesson->starts_at->copy()->timezone('Asia/Kathmandu')->format('d M Y'));
        $this->actingAs($learner)->post(route('learn.lessons.book', $lesson->id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lesson_bookings', ['driving_lesson_id' => $lesson->id, 'learner_id' => $learner->id, 'status' => 'Booked']);
    }

    public function test_schedule_validation(): void
    {
        [, , $teacher, , , $car] = $this->setupSchool();
        $base = ['lesson_vehicle_id' => $car->id, 'start_time' => '09:00', 'duration' => 60, 'price_npr' => 1000, 'meeting_point' => 'School'];
        $this->actingAs($teacher)->post(route('learn.instructor.lesson-schedules.store'), array_merge($base, ['days' => []]))
            ->assertSessionHasErrors('days');
        $this->actingAs($teacher)->post(route('learn.instructor.lesson-schedules.store'), array_merge($base, ['days' => [7]]))
            ->assertSessionHasErrors('days.0');
        $this->actingAs($teacher)->post(route('learn.instructor.lesson-schedules.store'), array_merge($base, ['days' => [1], 'start_time' => '25:00']))
            ->assertSessionHasErrors('start_time');
        $this->assertSame(0, LessonSchedule::count());
    }

    public function test_schedule_for_another_instructors_vehicle_is_rejected(): void
    {
        [, , $teacher] = $this->setupSchool();
        $otherTeacher = User::factory()->create(['is_active' => true]);
        $otherCar = LessonVehicle::create(['driving_school_id' => DrivingSchool::first()->id,
            'instructor_id' => $otherTeacher->id, 'name' => 'Other', 'registration' => 'RECUR-2', 'transmission' => 'Manual']);
        $this->actingAs($teacher)->post(route('learn.instructor.lesson-schedules.store'), [
            'lesson_vehicle_id' => $otherCar->id, 'days' => [1], 'start_time' => '09:00',
            'duration' => 60, 'price_npr' => 1000, 'meeting_point' => 'School',
        ])->assertNotFound();
        $this->assertSame(0, LessonSchedule::count());
    }

    public function test_instructor_page_shows_the_pattern_and_recurring_badge(): void
    {
        [, , $teacher, , , $car] = $this->setupSchool();
        $this->createSchedule($teacher, $car);
        $this->actingAs($teacher)->get(route('learn.instructor.lessons'))->assertOk()
            ->assertSee('Recurring schedule')->assertSee('Mon')->assertSee('Wed')->assertSee('Fri')
            ->assertSee('Recurring')->assertSee('09:00');
    }
}
