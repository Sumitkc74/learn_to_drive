<?php
namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonVehicle, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchoolCourseEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    private function school(): DrivingSchool
    {
        return DrivingSchool::create(['name' => 'Bagmati Driving Center', 'status' => 'Approved']);
    }

    public function test_school_page_with_no_courses_offers_private_session_and_other_schools(): void
    {
        $school = $this->school();
        $this->get(route('learn.lessons', ['school' => $school->id]))->assertOk()
            ->assertSee('No upcoming courses at Bagmati Driving Center right now')
            ->assertSee(route('learn.private-lessons', ['school' => $school->id]))
            ->assertSee('View courses from all schools')
            ->assertDontSee('Try another date or transmission')
            ->assertDontSee('Clear filters');
    }

    public function test_school_page_with_other_filters_keeps_private_session_and_offers_clear_filters(): void
    {
        $school = $this->school();
        $this->get(route('learn.lessons', ['school' => $school->id, 'transmission' => 'Automatic']))->assertOk()
            ->assertSee('No automatic courses match your filters')
            ->assertDontSee('No upcoming courses at Bagmati Driving Center right now')
            ->assertSee(route('learn.private-lessons', ['school' => $school->id]))
            ->assertSee('Clear filters')
            ->assertSee('View courses from all schools')
            ->assertDontSee('Try another date or transmission');
    }

    public function test_school_page_with_manual_filter_shows_manual_message(): void
    {
        $school = $this->school();
        $this->get(route('learn.lessons', ['school' => $school->id, 'transmission' => 'Manual']))->assertOk()
            ->assertSee('No manual courses match your filters')
            ->assertDontSee('No upcoming courses at Bagmati Driving Center right now')
            ->assertSee(route('learn.private-lessons', ['school' => $school->id]))
            ->assertSee('Clear filters');
    }

    public function test_school_page_with_date_filter_shows_match_message(): void
    {
        $school = $this->school();
        $this->get(route('learn.lessons', ['school' => $school->id, 'date' => now()->addDay()->toDateString()]))->assertOk()
            ->assertSee('No courses match your filters')
            ->assertDontSee('No upcoming courses at Bagmati Driving Center right now')
            ->assertSee(route('learn.private-lessons', ['school' => $school->id]))
            ->assertSee('Clear filters');
    }

    public function test_waitlist_view_without_school_shows_waitlist_message(): void
    {
        $this->school();
        $this->get(route('learn.lessons', ['availability' => 'booked']))->assertOk()
            ->assertSee('No booked courses are available to join the waitlist right now.')
            ->assertSee('Clear filters')
            ->assertDontSee('Try another date or transmission');
    }

    public function test_school_waitlist_view_shows_waitlist_message(): void
    {
        $school = $this->school();
        $this->get(route('learn.lessons', ['school' => $school->id, 'availability' => 'booked']))->assertOk()
            ->assertSee('No booked courses are available to join the waitlist right now.')
            ->assertDontSee('No upcoming courses at Bagmati Driving Center right now')
            ->assertSee(route('learn.private-lessons', ['school' => $school->id]))
            ->assertSee('Clear filters')
            ->assertDontSee('Try another date or transmission');
    }

    public function test_filtered_page_without_school_offers_clear_filters(): void
    {
        $this->school();
        $this->get(route('learn.lessons', ['transmission' => 'Automatic']))->assertOk()
            ->assertSee('No course times are available. Try another date or transmission.')
            ->assertSee('Clear filters')
            ->assertDontSee('Request a private session');
    }

    public function test_general_page_with_no_courses_offers_private_session(): void
    {
        $this->school();
        $this->get(route('learn.lessons'))->assertOk()
            ->assertSee('No upcoming courses are available right now')
            ->assertSee(route('learn.private-lessons'))
            ->assertDontSee('Try another date or transmission')
            ->assertDontSee('Clear filters');
    }

    public function test_signed_in_lesson_param_opens_the_confirmation(): void
    {
        $teacher = User::factory()->create(['is_active' => true]);
        $school = $this->school();
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $teacher->id, 'role' => 'Instructor']);
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Swift', 'registration' => 'TEST-'.$teacher->id, 'transmission' => 'Automatic']);
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $car->id,
            'starts_at' => now()->addDays(2)->setTime(9, 0), 'ends_at' => now()->addDays(2)->setTime(10, 0),
            'price_npr' => 1000, 'meeting_point' => 'Bagmati Driving Center, Kathmandu', 'cancelled' => false]);
        $learner = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->get(route('learn.lessons', ['lesson' => $lesson->id]))->assertOk()
            ->assertSee('<details open>', false);
    }
}
