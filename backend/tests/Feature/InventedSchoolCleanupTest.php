<?php

namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, SchoolMembership, User};
use App\Services\InventedSchoolCleanup;
use Database\Seeders\DemoPreviewSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

// Invented demo schools must never be seeded or left in the directory
// beside real sourced listings; cleanup is guarded so real bookings
// or payments always keep their school row.
class InventedSchoolCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_fake_school_is_seeded(): void
    {
        Storage::fake('public');
        Storage::fake('protected-media');
        // DemoPreviewSeeder is the seeder that used to invent schools;
        // DemoScenarioSeeder's no-fake-school rule is covered in
        // DemoScenarioSeederTest.
        $this->seed(DemoPreviewSeeder::class);

        $this->assertSame(0, DrivingSchool::whereIn('name', InventedSchoolCleanup::NAMES)->count());
        // Preview presents as the real sourced schools it copies.
        $preview = DrivingSchool::where('name', 'Nepal Driving Center')->firstOrFail();
        $this->assertSame('Chabahil, Kathmandu', $preview->address);
        $this->assertNotNull($preview->source_url);
        $this->assertNotNull($preview->last_verified_at);
    }

    public function test_cleanup_removes_invented_school_with_only_practice_data(): void
    {
        $fake = DrivingSchool::create(['name' => '[DEMO] Kathmandu Driving Academy',
            'status' => 'Approved', 'booking_mode' => 'practice']);
        $instructor = User::factory()->create(['is_active' => true, 'is_demo' => true]);
        SchoolMembership::create(['driving_school_id' => $fake->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        $vehicle = LessonVehicle::create(['driving_school_id' => $fake->id, 'instructor_id' => $instructor->id,
            'name' => 'Training hatchback', 'registration' => 'DEMO-FAKE-1', 'transmission' => 'Manual']);
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(),
            'price_npr' => 1000, 'meeting_point' => 'Academy reception']);
        $learner = User::factory()->create(['is_active' => true, 'is_demo' => true]);
        $booking = LessonBooking::create(['driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id,
            'learner_id' => $learner->id, 'status' => 'Booked', 'booking_mode' => 'practice']);
        DB::table('school_lesson_payments')->insert(['id' => (string) Str::uuid(),
            'lesson_booking_id' => $booking->id, 'amount_paisa' => 100000, 'gateway' => 'demo',
            'live' => false, 'status' => 'Paid', 'created_at' => now(), 'updated_at' => now()]);
        $real = DrivingSchool::create(['name' => 'Nepal Driving Center', 'status' => 'Approved']);

        $this->assertSame(1, InventedSchoolCleanup::cleanup());
        $this->assertDatabaseMissing('driving_schools', ['id' => $fake->id]);
        $this->assertDatabaseHas('driving_schools', ['id' => $real->id]);
    }

    public function test_cleanup_keeps_invented_school_with_real_booking_or_payment(): void
    {
        foreach (['live-booking', 'live-payment'] as $case) {
            $fake = DrivingSchool::create(['name' => 'Kathmandu Driving Academy',
                'status' => 'Approved', 'booking_mode' => 'practice']);
            $instructor = User::factory()->create(['is_active' => true]);
            $vehicle = LessonVehicle::create(['driving_school_id' => $fake->id, 'instructor_id' => $instructor->id,
                'name' => 'Training hatchback', 'registration' => 'DEMO-FAKE-'.$case, 'transmission' => 'Manual']);
            $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id,
                'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(),
                'price_npr' => 1000, 'meeting_point' => 'Academy reception']);
            $learner = User::factory()->create(['is_active' => true]);
            $booking = LessonBooking::create(['driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id,
                'learner_id' => $learner->id, 'status' => 'Booked',
                'booking_mode' => $case === 'live-booking' ? 'live' : 'practice']);
            if ($case === 'live-payment') {
                DB::table('school_lesson_payments')->insert(['id' => (string) Str::uuid(),
                    'lesson_booking_id' => $booking->id, 'amount_paisa' => 100000, 'gateway' => 'khalti',
                    'live' => true, 'status' => 'Paid', 'created_at' => now(), 'updated_at' => now()]);
            }

            $this->assertSame(0, InventedSchoolCleanup::cleanup(), $case);
            $this->assertDatabaseHas('driving_schools', ['id' => $fake->id]);
        }
    }

    public function test_sample_label_rules_stay_intact_on_detail(): void
    {
        // Listed (non-partner) school: sample staff/cars/prices are
        // hidden from the public and labelled for a demo viewer.
        $school = DrivingSchool::create(['name' => 'Nepal Driving Center', 'address' => 'Chabahil, Kathmandu',
            'phone' => '01-4586995', 'status' => 'Approved', 'booking_mode' => 'practice',
            'source_name' => 'Babal.Review listing', 'last_verified_at' => '2026-12-25']);
        $instructor = User::factory()->create(['name' => 'Sample Instructor Name', 'is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Sample Car Name', 'registration' => 'BA-1-CHA-9999', 'transmission' => 'Manual']);

        $this->get('/learn/schools/'.$school->id)->assertOk()
            ->assertSee('Nepal Driving Center')
            ->assertDontSee('Sample Instructor Name')
            ->assertDontSee('Sample Car Name')
            ->assertDontSee('Sample data, not provided by this school');

        $response = $this->post(route('learn.demo-login.role', 'learner'));
        $this->withCookie('demo_session', $response->getCookie('demo_session')->getValue());
        $this->get('/learn/schools/'.$school->id)->assertOk()
            ->assertSee('Available instructors')
            ->assertSee('Available vehicles')
            ->assertSee('Sample data, not provided by this school')
            ->assertSee('Sample Instructor Name')
            ->assertSee('Sample Car Name');
    }
}
