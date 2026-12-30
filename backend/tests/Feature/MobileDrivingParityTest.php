<?php

namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, Question, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobileDrivingParityTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $school = DrivingSchool::create(['name' => 'Nepal Driving Center', 'status' => 'Approved',
            'package_14_price_paisa' => 1500000, 'package_30_price_paisa' => 2800000]);
        $this->makePartner($school);
        $instructor = User::factory()->create(['name' => 'Sita Tamang', 'is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        $vehicle = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'Ba 1 Cha', 'transmission' => 'Manual']);
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(),
            'price_npr' => 1000, 'meeting_point' => 'Academy reception']);
        return [$school, $lesson];
    }

    public function test_guest_courses_schools_and_samples(): void
    {
        [$school, $lesson] = $this->fixture();
        for ($i = 0; $i < 7; $i++) {
            Question::create(['question' => 'Q'.$i, 'option1' => 'a', 'option2' => 'b', 'option3' => 'c',
                'option4' => 'd', 'correctOption' => 'A', 'status' => 'Published', 'language' => 'en']);
        }
        $this->getJson('/api/learner/courses')->assertOk()
            ->assertJsonPath('data.timezone', 'Asia/Kathmandu')
            ->assertJsonPath('data.courses.0.id', $lesson->id)
            ->assertJsonPath('data.courses.0.meeting_point', 'Academy reception')
            ->assertJsonPath('data.courses.0.seat_held', false);
        $this->getJson('/api/learner/schools')->assertOk()
            ->assertJsonPath('data.schools.0.id', $school->id);
        $this->getJson('/api/learner/schools/'.$school->id.'?package_days=30&package_minutes=30')->assertOk()
            ->assertJsonPath('data.package_days', 30)
            ->assertJsonPath('data.instructors.0.name', 'Sita Tamang')
            ->assertJsonPath('data.vehicles.0.name', 'Maruti Suzuki Alto');
        $this->getJson('/api/learner/sample-questions?language=en')->assertOk()
            ->assertJsonCount(5, 'data.questions');
        $this->getJson('/api/configuration')->assertOk()
            ->assertJsonPath('data.timezone', 'Asia/Kathmandu');
    }

    public function test_booking_is_idempotent_and_held_seat_state_is_personal(): void
    {
        [, $lesson] = $this->fixture();
        $learner = User::factory()->create(['is_active' => true]);
        Sanctum::actingAs($learner);
        $this->postJson('/api/learner/courses/'.$lesson->id.'/book')->assertOk()
            ->assertJsonPath('message', 'Practice booking confirmed');
        $this->postJson('/api/learner/courses/'.$lesson->id.'/book')->assertOk()
            ->assertJsonPath('message', 'You already have this booking.');
        $this->assertSame(1, LessonBooking::count());
        $this->getJson('/api/learner/bookings')->assertOk()
            ->assertJsonPath('data.bookings.0.label', 'Practice booking confirmed');

        // Offer holder vs everyone else.
        $holder = User::factory()->create(['is_active' => true]);
        $other = User::factory()->create(['is_active' => true]);
        $lesson2 = DrivingLesson::create(['lesson_vehicle_id' => $lesson->lesson_vehicle_id,
            'starts_at' => now()->addDays(4), 'ends_at' => now()->addDays(4)->addHour(),
            'price_npr' => 1000, 'meeting_point' => 'Chabahil']);
        DB::table('lesson_waitlist')->insert(['driving_lesson_id' => $lesson2->id, 'user_id' => $holder->id,
            'status' => 'Offered', 'held_until' => now()->addHours(5), 'queued_at' => now(),
            'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs($holder);
        $this->getJson('/api/learner/courses')->assertOk()
            ->assertJsonPath('data.courses.0.id', $lesson2->id)
            ->assertJsonPath('data.courses.0.seat_held', true)
            ->assertJsonPath('data.courses.0.held_for_me', true);
        // Available excludes held seats for non-holders and guests,
        // same as web (the first lesson is booked, the second held).
        Sanctum::actingAs($other);
        $this->getJson('/api/learner/courses')->assertOk()
            ->assertJsonCount(0, 'data.courses');
        $this->postJson('/api/learner/courses/'.$lesson2->id.'/book')->assertStatus(422);
        auth()->forgetGuards();
        $this->getJson('/api/learner/courses')->assertOk()
            ->assertJsonCount(0, 'data.courses');
    }

    public function test_enroll_and_package_booking_via_api(): void
    {
        [$school] = $this->fixture();
        $learner = User::factory()->create(['is_active' => true]);
        Sanctum::actingAs($learner);
        $this->postJson('/api/learner/schools/'.$school->id.'/enroll')->assertOk();
        $this->postJson('/api/learner/schools/'.$school->id.'/enroll')->assertOk();
        $start = now('Asia/Kathmandu')->addDays(10)->toDateString();
        $this->postJson('/api/learner/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $start, 'daily_time' => '09:00', 'session_minutes' => 30,
        ])->assertOk();
        $this->getJson('/api/learner/schools/'.$school->id)->assertOk()
            ->assertJsonPath('data.enrollment.active', true)
            ->assertJsonPath('data.my_packages.0.days', 14)
            ->assertJsonCount(14, 'data.my_packages.0.appointments');
    }
}
