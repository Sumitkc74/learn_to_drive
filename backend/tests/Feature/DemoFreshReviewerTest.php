<?php

namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PrivateLessonRequest, SchoolMembership, User};
use Database\Seeders\DemoScenarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DemoFreshReviewerTest extends TestCase
{
    use RefreshDatabase;

    private function seedScenarios(): void
    {
        config(['demo.scenarios_enabled' => true, 'demo.scenarios_password' => null]);
        $this->seed(DemoScenarioSeeder::class);
        // Sample courses on a Listed school are demo-only; make the
        // scenario schools confirmed partners so guests/real learners
        // see them on the course list (SampleSchoolData).
        DrivingSchool::where('status', 'Approved')->get()->each(fn ($s) => $this->makePartner($s));
    }

    public function test_consumed_available_course_is_replaced_for_next_reviewer_without_cancelling_booking(): void
    {
        $this->seedScenarios();
        $available = DrivingLesson::where('scenario_key', 'available')->sole();
        $reviewer = User::factory()->create(['is_active' => true]);
        $this->actingAs($reviewer)->post(route('learn.lessons.book', $available->id))->assertRedirect();
        $this->post(route('learn.logout'));

        // Fresh guest: a new bookable slot appears on the course list,
        // the previous reviewer's booking is untouched.
        $this->get(route('learn.lessons'))->assertOk()
            ->assertSee('Sign in to book this course')
            ->assertSee('Academy reception')
            ->assertDontSee('Available course — Academy reception');
        $next = DrivingLesson::where('scenario_key', 'available')
            ->where('id', '!=', $available->id)->where('cancelled', false)->sole();
        $this->assertTrue($next->starts_at->isFuture());
        $this->assertFalse($next->bookings()->where('status', 'Booked')->exists());
        $this->assertSame('Academy reception', $next->meeting_point);
        $this->assertTrue(LessonBooking::where('driving_lesson_id', $available->id)
            ->where('learner_id', $reviewer->id)->where('status', 'Booked')->exists());

        // Repeat views do not keep creating slots.
        $this->get(route('learn.lessons'))->assertOk();
        $this->assertSame(2, DrivingLesson::where('scenario_key', 'available')->count());
    }

    public function test_admin_reset_collapses_extra_available_slots_to_one_predictable_slot(): void
    {
        $this->seedScenarios();
        $available = DrivingLesson::where('scenario_key', 'available')->sole();
        $reviewer = User::factory()->create(['is_active' => true]);
        $this->actingAs($reviewer)->post(route('learn.lessons.book', $available->id))->assertRedirect();
        $this->post(route('learn.logout'));
        $this->get(route('learn.lessons'))->assertOk();
        $this->assertSame(2, DrivingLesson::where('scenario_key', 'available')->where('cancelled', false)->count());

        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $this->actingAs($admin)->post(route('admin.demo-scenarios.reset'))->assertRedirect();

        $live = DrivingLesson::where('scenario_key', 'available')->where('cancelled', false)->sole();
        $this->assertSame(now('Asia/Kathmandu')->addDays(7)->setTime(9, 0)->second(0)->utc()->format('Y-m-d H:i:s'),
            $live->starts_at->format('Y-m-d H:i:s'));
        $this->assertFalse($live->bookings()->where('status', 'Booked')->exists());
    }

    public function test_past_or_cancelled_available_course_is_restored_on_course_list(): void
    {
        $this->seedScenarios();
        $available = DrivingLesson::where('scenario_key', 'available')->sole();
        $available->forceFill([
            'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour(), 'cancelled' => true,
        ])->save();

        $this->get(route('learn.lessons'))->assertOk()->assertSee('Sign in to book this course');
        $restored = $available->fresh();
        $this->assertFalse($restored->cancelled);
        $this->assertTrue($restored->starts_at->gt(now()->addHours(48)));
    }

    public function test_held_seat_button_matches_holder_other_learner_and_guest(): void
    {
        config(['demo.scenarios_enabled' => false]);
        $instructor = User::factory()->create(['is_active' => true]);
        $school = DrivingSchool::create(['name' => 'Nepal Driving Center', 'address' => 'Chabahil',
            'status' => 'Approved', 'booking_mode' => 'practice']);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        // Partner school: real learners and guests only see courses
        // from a school with a real Owner/Manager; a Listed school's
        // sample courses are demo-only (SampleSchoolData). A factory
        // @example.* address is a test account and would not count.
        $owner = User::factory()->create(['is_active' => true, 'is_demo' => false,
            'name' => 'Nepal Driving Center Owner', 'email' => 'owner@nepal-driving-center.com.np']);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $owner->id, 'role' => 'Owner']);
        $vehicle = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'BA-2-CHA-1234', 'transmission' => 'Manual']);
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(),
            'price_npr' => 1000, 'meeting_point' => 'Chabahil', 'cancelled' => false]);
        $open = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(4), 'ends_at' => now()->addDays(4)->addHour(),
            'price_npr' => 1000, 'meeting_point' => 'Open reception', 'cancelled' => false]);
        $holder = User::factory()->create(['is_active' => true]);
        $other = User::factory()->create(['is_active' => true]);
        DB::table('lesson_waitlist')->insert([
            'driving_lesson_id' => $lesson->id, 'user_id' => $holder->id, 'status' => 'Offered',
            'held_until' => now()->addHours(20), 'queued_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Available = bookable by this viewer: the holder still sees
        // the held seat as Accept seat offer, while other learners
        // and guests do not see the held course at all — only the
        // genuinely open one.
        $this->actingAs($holder)->get(route('learn.lessons'))->assertOk()
            ->assertSee('Accept seat offer')->assertSee('Chabahil')->assertSee('Open reception');
        $this->actingAs($other)->get(route('learn.lessons'))->assertOk()
            ->assertSee('Open reception')->assertSee('Book this course')
            ->assertDontSee('Chabahil')->assertDontSee('Seat held')
            ->assertDontSee('Accept seat offer');
        $this->post(route('learn.logout'));
        $this->get(route('learn.lessons'))->assertOk()
            ->assertSee('Open reception')->assertSee('Sign in to book this course')
            ->assertDontSee('Chabahil')->assertDontSee('Seat held');
    }

    public function test_demo_note_on_home_and_sign_in_only_when_scenarios_enabled(): void
    {
        config(['demo.scenarios_enabled' => true]);
        // Homepage reviewer note removed as redundant; sign-in keeps it.
        $this->get(route('learn.home'))->assertOk()->assertDontSee('Reviewing the demo?');
        $this->get(route('learn.login'))->assertOk()
            ->assertSee('Reviewing the demo?')->assertSee('See bookable practice courses');

        config(['demo.scenarios_enabled' => false]);
        $this->get(route('learn.home'))->assertOk()->assertDontSee('Reviewing the demo?');
        $this->get(route('learn.login'))->assertOk()->assertDontSee('Reviewing the demo?');
    }

    public function test_migration_renames_scenario_meeting_points_and_backfills_keys(): void
    {
        $instructor = User::factory()->create(['is_active' => true]);
        $learner = User::factory()->create(['is_active' => true]);
        $school = DrivingSchool::create(['name' => 'Nepal Driving Center', 'address' => 'Chabahil', 'status' => 'Approved']);
        $vehicle = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Training hatchback', 'registration' => 'DEMO-SCENARIO-1', 'transmission' => 'Manual']);
        $available = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(7), 'ends_at' => now()->addDays(7)->addHour(), 'price_npr' => 1000,
            'meeting_point' => 'Available course — Academy reception', 'cancelled' => false]);
        $proposal = PrivateLessonRequest::create(['learner_id' => $learner->id, 'driving_school_id' => $school->id,
            'instructor_id' => $instructor->id, 'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(9), 'duration_minutes' => 60,
            'meeting_point' => 'Private session — Academy reception', 'status' => 'PriceProposed']);

        $migration = require database_path('migrations/2026_12_05_000030_scenario_key_and_meeting_point.php');
        $migration->up();

        $this->assertSame('Academy reception', $available->fresh()->meeting_point);
        $this->assertSame('available', $available->fresh()->scenario_key);
        $this->assertSame('Academy reception', $proposal->fresh()->meeting_point);
        $this->assertSame('private', $proposal->fresh()->scenario_key);
    }
}
