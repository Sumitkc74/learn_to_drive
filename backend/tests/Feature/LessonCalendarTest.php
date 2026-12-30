<?php

namespace Tests\Feature;

use App\Models\DrivingLesson;
use App\Models\DrivingSchool;
use App\Models\LessonBooking;
use App\Models\LessonVehicle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LessonCalendarTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $name, bool $partner = true)
    {
        $school = DrivingSchool::create(['name' => $name, 'status' => 'Approved']);
        if ($partner) {
            $owner = User::factory()->create(['is_active' => true, 'name' => 'Maya Shah', 'email' => strtolower($name).'.owner@academy.org']);
            $school->memberships()->create(['role' => 'Owner', 'user_id' => $owner->id]);
        }
        $teacher = User::factory()->create(['is_active' => true]);
        $school->memberships()->create(['role' => 'Instructor', 'user_id' => $teacher->id]);
        $vehicle = LessonVehicle::create(['name' => $name.' car', 'registration' => $name.'123',
            'instructor_id' => $teacher->id, 'driving_school_id' => $school->id, 'transmission' => 'Manual']);
        $start = now('Asia/Kathmandu')->addMonthNoOverflow()->startOfMonth()->addMinutes(15)->utc();
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id, 'price_npr' => 800,
            'starts_at' => $start, 'ends_at' => $start->copy()->addHour(), 'meeting_point' => 'Office']);

        return [$teacher, $lesson, $school];
    }

    public function test_sample_lessons_are_hidden_from_regular_learners(): void
    {
        [, $lesson] = $this->fixture('Listed', false);
        $date = $lesson->starts_at->copy()->timezone('Asia/Kathmandu')->toDateString();
        $this->actingAs(User::factory()->create(['is_active' => true]))
            ->get(route('learn.calendar', ['scope' => 'browse', 'date' => $date]))->assertOk()->assertDontSee('Listed car');
        $this->getJson('/api/learner/calendar?scope=browse&date='.$date)->assertOk()->assertJsonCount(0, 'data.events');
    }

    public function test_views_and_nepal_month_boundary(): void
    {
        [$teacher,$lesson] = $this->fixture('East');
        $day = $lesson->starts_at->copy()->timezone('Asia/Kathmandu')->toDateString();
        foreach (['month', 'week', 'day', 'agenda'] as $view) {
            $this->actingAs($teacher)->get(route('learn.calendar', ['scope' => 'teach', 'view' => $view, 'date' => $day]))
                ->assertOk()->assertSee('East car')->assertSee('00:15')->assertSee('calendar.css');
        }
        $this->actingAs(User::factory()->create(['role' => 'Admin', 'is_active' => true]))
            ->get(route('admin.lessons.calendar', ['date' => $day]))->assertOk()->assertSee('East car');
    }

    public function test_manager_only_sees_their_school_and_instructors_only_their_own_slots(): void
    {
        [$teacher,$lesson,$school] = $this->fixture('East');
        $this->fixture('West');
        $manager = User::factory()->create(['is_active' => true]);
        $school->memberships()->create(['role' => 'Manager', 'user_id' => $manager->id]);
        $date = $lesson->starts_at->copy()->timezone('Asia/Kathmandu')->toDateString();
        foreach ([[$teacher, 'teach'], [$manager, 'school']] as [$user,$scope]) {
            $this->actingAs($user)->get(route('learn.calendar', compact('date', 'scope')))
                ->assertOk()->assertSee('East car')->assertDontSee('West car');
        }
        $this->actingAs($manager)->getJson('/api/learner/calendar?scope=admin')->assertUnprocessable();
    }

    public function test_offer_holder_and_scope_filters_control_visibility(): void
    {
        [$teacher, $lesson, $school] = $this->fixture('East');
        $this->fixture('West');
        $holder = User::factory()->create(['is_active' => true]);
        $other = User::factory()->create(['is_active' => true]);
        \DB::table('lesson_waitlist')->insert([
            'driving_lesson_id' => $lesson->id, 'user_id' => $holder->id,
            'status' => 'Offered', 'queued_at' => now(), 'held_until' => now()->addHour(),
        ]);
        $args = [
            'scope' => 'browse', 'view' => 'week',
            'date' => $lesson->starts_at->copy()->timezone('Asia/Kathmandu')->toDateString(),
            'school' => $school->id, 'instructor' => $teacher->id, 'car' => $lesson->lesson_vehicle_id, 'status' => 'Available',
        ];
        $this->actingAs($holder)->get(route('learn.calendar', $args))
            ->assertOk()->assertViewHas('events', fn ($events) => $events->pluck('id')->all() === [$lesson->id]);
        $this->actingAs($other)->get(route('learn.calendar', $args))
            ->assertOk()->assertViewHas('events', fn ($events) => $events->isEmpty());
        $this->actingAs($teacher)->get(route('learn.calendar', ['date' => $args['date'], 'scope' => 'teach']))
            ->assertOk()->assertSee('Seat held')->assertDontSee($holder->email);
    }

    public function test_calendar_move_only_offers_the_owners_matching_slots(): void
    {
        [, $lesson] = $this->fixture('East');
        $this->fixture('West');
        $user = User::factory()->create(['is_active' => true]);
        $booking = LessonBooking::create(['driving_lesson_id' => $lesson->id, 'learner_id' => $user->id,
            'active_lesson_id' => $lesson->id, 'status' => 'Booked']);
        foreach ([800, 950] as $i => $price) {
            $copy = $lesson->replicate();
            $copy->price_npr = $price;
            $copy->starts_at = $lesson->starts_at->copy()->addHours(2 + $i);
            $copy->ends_at = $lesson->ends_at->copy()->addHours(2 + $i);
            $copy->save();
        }
        $url = route('learn.calendar', ['reschedule' => $booking->id,
            'date' => $lesson->starts_at->copy()->timezone('Asia/Kathmandu')->toDateString()]);
        $this->actingAs($user)->get($url)->assertOk()->assertSee('Confirm new time')
            ->assertDontSee('Confirm course booking')->assertViewHas('events', fn ($events) => $events->count() === 1
                && $events->first()['price'] == 800 && $events->first()['schoolName'] === 'East');
        $this->actingAs(User::factory()->create(['is_active' => true]))->get($url)->assertNotFound();
    }

    public function test_batch_schedule_is_visible_to_staff_and_enrolled_learners_only(): void
    {
        [$teacher, , $school] = $this->fixture('East');
        $manager = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        $school->memberships()->create(['role' => 'Manager', 'user_id' => $manager->id]);
        $school->memberships()->create(['role' => 'Student', 'user_id' => $student->id]);
        $base = '/api/school-centre/'.$school->id.'/';
        $this->actingAs($manager)->postJson($base.'course', ['title' => 'Basics', 'description' => 'Driving basics'])->assertOk();
        $date = now('Asia/Kathmandu')->addDay()->toDateString();
        $this->postJson($base.'batch', ['school_course_id' => \DB::table('school_courses')->value('id'),
            'instructor_id' => $teacher->id, 'name' => 'Morning class', 'capacity' => 3,
            'starts_on' => $date, 'ends_on' => now('Asia/Kathmandu')->addWeeks(3)->toDateString()])->assertOk();
        $id = \DB::table('school_batches')->value('id');
        $this->postJson($base.'session', ['batch_id' => $id, 'starts_at' => $date.'T09:30',
            'duration' => 45, 'weeks' => 2, 'location' => 'Academy'])->assertOk();
        $this->get(route('learn.calendar', ['scope' => 'school', 'date' => $date]))->assertOk()
            ->assertSee('Schedule class')->assertSee('Cancel class');
        $url = route('learn.calendar', ['date' => $date]);
        $this->actingAs($student)->get($url)->assertOk()->assertDontSee('Morning class');
        $this->postJson($base.'join', ['batch_id' => $id])->assertOk();
        $this->get($url)->assertOk()->assertSee('Morning class')->assertDontSee('Cancel class');
    }

    public function test_mobile_handoff_preserves_scope_and_date(): void
    {
        [$teacher] = $this->fixture('East');
        $url = $this->withToken($teacher->createToken('phone')->plainTextToken)
            ->postJson('/api/mobile/handoff', [
                'destination' => 'calendar', 'calendar_scope' => 'teach', 'calendar_date' => '2030-01-12',
            ])->assertOk()->json('data.url');
        $this->post($url)->assertRedirect(route('learn.calendar', [
            'scope' => 'teach', 'date' => '2030-01-12', 'view' => 'day',
        ]));
    }

    public function test_learner_and_api_only_return_personal_bookings(): void
    {
        [, $lesson] = $this->fixture('East');
        $learner = User::factory()->create(['is_active' => true]);
        $other = User::factory()->create(['is_active' => true]);
        $date = $lesson->starts_at->copy()->timezone('Asia/Kathmandu')->toDateString();
        $this->actingAs($learner)->get(route('learn.calendar', ['scope' => 'browse', 'date' => $date]))
            ->assertOk()->assertSee('Confirm course booking');
        LessonBooking::create(['driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id,
            'learner_id' => $learner->id, 'status' => 'Booked']);
        $this->actingAs($learner)->getJson('/api/learner/calendar?date='.$date)
            ->assertOk()->assertJsonPath('data.events.0.status', 'Booked')->assertJsonMissing(['email' => $learner->email]);
        $this->actingAs($other)->get(route('learn.calendar', ['date' => $date]))
            ->assertOk()->assertDontSee('East car');
        $this->actingAs($other)->getJson('/api/learner/calendar?scope=teach')->assertUnprocessable();
    }
}
