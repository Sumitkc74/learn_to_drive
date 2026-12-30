<?php

namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, GovernmentNoticeImport, LessonVehicle, Notice, User};
use Database\Seeders\DemoScenarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CourseOverlapNoticeDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_repairs_overlapping_practice_courses_for_same_instructor_and_vehicle(): void
    {
        $school = DrivingSchool::create(['name' => 'ABC Driving and Pre-Test Center', 'status' => 'Approved', 'address' => 'Mahendra Pul Road, Pokhara']);
        $instructor = User::factory()->create(['name' => 'Ramesh Gurung', 'is_active' => true]);
        $vehicle = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Suzuki Alto', 'registration' => 'GA-1-CHA-5101', 'transmission' => 'Manual']);
        // The reported clash: 10:30-11:30 against 11:00-12:00, 1 Jan 2027.
        $start = Carbon::parse('2027-01-01 11:00', 'Asia/Kathmandu')->utc();
        DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id, 'starts_at' => $start,
            'ends_at' => $start->copy()->addHour(), 'price_npr' => 1000,
            'meeting_point' => $school->address, 'scenario_key' => 'practice-course']);
        DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id, 'starts_at' => $start->copy()->subMinutes(30),
            'ends_at' => $start->copy()->addMinutes(30), 'price_npr' => 1200,
            'meeting_point' => $school->address, 'scenario_key' => 'practice-course-2']);

        $seeder = new DemoScenarioSeeder;
        $method = new \ReflectionMethod($seeder, 'ensurePracticeCourses');
        $method->invoke($seeder);

        $lessons = DrivingLesson::where('cancelled', false)->with('vehicle')->orderBy('starts_at')->get();
        $this->assertCount(2, $lessons);
        [$a, $b] = [$lessons[0], $lessons[1]];
        $this->assertFalse($a->starts_at < $b->ends_at && $b->starts_at < $a->ends_at,
            'Practice courses still overlap for the same instructor/vehicle');
    }

    public function test_notice_list_shows_original_publication_date_not_import_date(): void
    {
        $import = GovernmentNoticeImport::create([
            'source_name' => 'Department of Transport Management, Nepal',
            'source_url' => 'https://dotm.gov.np/notice/licences-ready', 'source_domain' => 'dotm.gov.np',
            'title' => 'Licences ready', 'content_hash' => 'hash-licences-ready', 'status' => 'Approved',
            // Imported 25 Nov 2026; originally published 2083-02-01 BS
            // (mid-May 2026). publish_at carries the import date, as on
            // the live rows approved before source dates were captured.
            'fetched_at' => Carbon::parse('2026-11-25', 'Asia/Kathmandu')->utc(),
            'source_published_at' => Carbon::parse('2026-05-15', 'Asia/Kathmandu')->utc(),
        ]);
        Notice::create([
            'title' => 'Licences ready', 'description' => 'Details',
            'nepaliTitle' => 'सूचना', 'nepaliDescription' => 'विवरण',
            'status' => 'Published', 'government_notice_import_id' => $import->id,
            'source_name' => $import->source_name,
            'publish_at' => Carbon::parse('2026-11-25', 'Asia/Kathmandu')->utc(),
        ]);

        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertSee('Originally published · 15 May 2026')
            ->assertDontSee('Published · 25 Nov 2026');
    }
}
