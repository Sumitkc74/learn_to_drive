<?php

namespace Tests\Feature;

use App\Models\{DrivingSchool, LessonVehicle, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchoolDetailPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_school_page_shows_instructors_and_vehicles(): void
    {
        $school = DrivingSchool::create([
            'name' => 'Nepal Driving Center', 'address' => 'Chabahil',
            'phone' => '01-1234567', 'status' => 'Approved',
        ]);
        $instructor = User::factory()->create(['name' => 'Sita Tamang', 'is_active' => true]);
        SchoolMembership::create([
            'driving_school_id' => $school->id, 'user_id' => $instructor->id,
            'role' => 'Instructor',
        ]);
        LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'Ba 1 Cha 1234', 'transmission' => 'Manual',
        ]);

        $this->get('/learn/schools/'.$school->id)
            ->assertOk()
            ->assertSee('Nepal Driving Center')
            ->assertSee('Instructors')
            ->assertSee('Sita Tamang')
            ->assertSee('Maruti Suzuki Alto')
            ->assertSee('Ba 1 Cha 1234');
    }

    public function test_unapproved_school_page_is_not_found(): void
    {
        $school = DrivingSchool::create(['name' => 'Pending School', 'status' => 'Pending']);
        $this->get('/learn/schools/'.$school->id)->assertNotFound();
    }

    public function test_schools_popup_links_to_full_details(): void
    {
        $school = DrivingSchool::create(['name' => 'Nepal Driving Center', 'status' => 'Approved']);
        $this->get('/learn/schools')
            ->assertOk()
            ->assertSee('/learn/schools/'.$school->id, false)
            ->assertSee('Full details');
    }
}
