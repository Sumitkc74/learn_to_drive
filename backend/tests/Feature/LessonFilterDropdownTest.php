<?php
namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonVehicle, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LessonFilterDropdownTest extends TestCase
{
    use RefreshDatabase;

    private function course(string $schoolName, string $carName, string $instructorName, bool $upcoming = true): array
    {
        $teacher = User::factory()->create(['is_active' => true, 'name' => $instructorName]);
        $school = DrivingSchool::create(['name' => $schoolName, 'status' => 'Approved']);
        $this->makePartner($school);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $teacher->id, 'role' => 'Instructor']);
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => $carName, 'registration' => 'BA-'.$teacher->id, 'transmission' => 'Manual']);
        $starts = $upcoming ? now()->addDays(2) : now()->subDays(2);
        DrivingLesson::create(['lesson_vehicle_id' => $car->id, 'starts_at' => $starts->copy()->setTime(9, 0),
            'ends_at' => $starts->copy()->setTime(10, 0), 'price_npr' => 1000,
            'meeting_point' => 'School reception', 'cancelled' => false]);
        return [$school, $car, $teacher];
    }

    public function test_dropdowns_list_cars_and_instructors_scoped_by_institute(): void
    {
        [$bagmati] = $this->course('Bagmati Driving Center', 'Swift', 'Ram Sharma');
        $this->course('Kantipur Driving School', 'Alto', 'Sita Tamang');
        // No upcoming course: must not appear as an option.
        $this->course('Valley Top Driving School', 'Creta', 'Hari Bahadur', upcoming: false);

        $this->get('/learn/driving-lessons')->assertOk()
            ->assertSee('<select name="car">', false)
            ->assertSee('<select name="instructor">', false)
            ->assertSee('Swift — Bagmati Driving Center')
            ->assertSee('Alto — Kantipur Driving School')
            ->assertSee('Ram Sharma')
            ->assertSee('Sita Tamang')
            ->assertDontSee('Creta')
            ->assertDontSee('Hari Bahadur');

        $this->get('/learn/driving-lessons?school='.$bagmati->id)->assertOk()
            ->assertSee('>Swift</option>', false)
            ->assertSee('Ram Sharma')
            ->assertDontSee('Alto')
            ->assertDontSee('Sita Tamang');
    }

    public function test_filtering_by_car_and_instructor_id_keeps_selection(): void
    {
        [, $swift, $ram] = $this->course('Bagmati Driving Center', 'Swift', 'Ram Sharma');
        $this->course('Kantipur Driving School', 'Alto', 'Sita Tamang');

        $this->get('/learn/driving-lessons?car='.$swift->id)->assertOk()
            ->assertSee('value="'.$swift->id.'" selected', false)
            ->assertDontSee('<span>Sita Tamang</span>', false);

        $this->get('/learn/driving-lessons?instructor='.$ram->id)->assertOk()
            ->assertSee('value="'.$ram->id.'" selected', false)
            ->assertDontSee('Alto · Manual');
    }

    public function test_old_name_search_still_works_and_invalid_id_is_safe(): void
    {
        $this->course('Bagmati Driving Center', 'Swift', 'Ram Sharma');
        $this->course('Kantipur Driving School', 'Alto', 'Sita Tamang');

        $this->get('/learn/driving-lessons?car=Swift')->assertOk()->assertDontSee('<span>Sita Tamang</span>', false);
        $this->get('/learn/driving-lessons?instructor=Ram')->assertOk()->assertDontSee('Alto · Manual');
        $this->get('/learn/driving-lessons?car=999999')->assertOk()->assertDontSee('<span>Ram Sharma</span>', false);
        $this->get('/learn/driving-lessons?instructor=999999')->assertOk()->assertDontSee('Swift · Manual');
    }
}
