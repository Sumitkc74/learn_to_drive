<?php
namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, SchoolMembership, User};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingCalendarTest extends TestCase
{
    use RefreshDatabase;

    private DrivingSchool $school;
    private LessonVehicle $car;

    protected function setUp(): void
    {
        parent::setUp();
        // Mid-month in Nepal so past, available, full and empty days
        // all fall inside the rendered month.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00', 'Asia/Kathmandu'));
        $teacher = User::factory()->create(['is_active' => true, 'name' => 'Ram Sharma']);
        $this->school = DrivingSchool::create(['name' => 'Bagmati Driving Center', 'status' => 'Approved']);
        $this->makePartner($this->school);
        SchoolMembership::create(['driving_school_id' => $this->school->id, 'user_id' => $teacher->id, 'role' => 'Instructor']);
        $this->car = LessonVehicle::create(['driving_school_id' => $this->school->id, 'instructor_id' => $teacher->id,
            'name' => 'Swift', 'registration' => 'BA-'.$teacher->id, 'transmission' => 'Manual']);
    }

    private function course(string $nepalDate, string $time = '09:00', int $price = 1000): DrivingLesson
    {
        $starts = Carbon::parse($nepalDate.' '.$time, 'Asia/Kathmandu');
        return DrivingLesson::create(['lesson_vehicle_id' => $this->car->id,
            'starts_at' => $starts->copy()->utc(), 'ends_at' => $starts->copy()->addHour()->utc(),
            'price_npr' => $price, 'meeting_point' => 'School reception', 'cancelled' => false]);
    }

    public function test_calendar_marks_available_full_empty_and_past_days(): void
    {
        $this->course('2026-12-17', '09:00');
        $this->course('2026-12-17', '11:00');
        $full = $this->course('2026-12-18', '09:00');
        $learner = User::factory()->create();
        LessonBooking::create(['driving_lesson_id' => $full->id, 'active_lesson_id' => $full->id,
            'learner_id' => $learner->id, 'status' => 'Booked']);
        $this->course('2026-12-14', '09:00'); // yesterday: past, never bookable

        $this->get('/learn/driving-lessons?school='.$this->school->id)->assertOk()
            ->assertSee('booking-calendar', false)
            ->assertSee('data-date="2026-12-17" data-status="available"', false)
            ->assertSee('data-date="2026-12-18" data-status="full"', false)
            ->assertSee('data-date="2026-12-19" data-status="unavailable"', false)
            ->assertSee('data-date="2026-12-14" data-status="past"', false)
            // BS date alongside AD (17 Dec 2026 = 2 Poush 2083 BS).
            ->assertSee('2 Poush 2083 BS')
            // Available day links to that day's slots; a full day opens
            // the waitlist view for that day.
            ->assertSee('date=2026-12-17', false)
            ->assertSee('date=2026-12-18', false)
            ->assertSee('availability=booked', false)
            // Past and empty days are not links, and there is no way
            // back to a past month; next month is reachable.
            ->assertDontSee('date=2026-12-14', false)
            ->assertDontSee('date=2026-12-19', false)
            ->assertDontSee('month=2026-11', false)
            ->assertSee('month=2027-01', false);
    }

    public function test_selecting_a_day_shows_only_that_days_slots(): void
    {
        $this->course('2026-12-17', '09:00', 1111);
        $this->course('2026-12-19', '09:00', 2222);

        $this->get('/learn/driving-lessons?school='.$this->school->id.'&date=2026-12-17')->assertOk()
            ->assertSee('Rs 1,111')
            ->assertDontSee('Rs 2,222')
            ->assertSee('Showing courses on 17 Dec 2026 · 2 Poush 2083 BS')
            ->assertSee('aria-current="date"', false);
    }

    public function test_past_days_are_not_bookable(): void
    {
        $this->course('2026-12-14', '09:00', 3333);

        // Asking for the past day directly lists no slot to book, and
        // asking for a past month clamps back to the current month.
        $this->get('/learn/driving-lessons?school='.$this->school->id.'&date=2026-12-14')->assertOk()
            ->assertDontSee('Rs 3,333')
            ->assertDontSee('Sign in to book this course');
        $this->get('/learn/driving-lessons?school='.$this->school->id.'&month=2026-11')->assertOk()
            ->assertSee('December 2026')
            ->assertDontSee('November 2026');
    }

    public function test_next_month_navigation_shows_that_months_availability(): void
    {
        $this->course('2027-01-05', '09:00');

        $this->get('/learn/driving-lessons?school='.$this->school->id.'&month=2027-01')->assertOk()
            ->assertSee('January 2027')
            ->assertSee('data-date="2027-01-05" data-status="available"', false)
            ->assertSee('month=2026-12', false)
            ->assertSee('month=2027-02', false);
    }

    public function test_calendar_renders_in_nepali_with_bs_dates(): void
    {
        $this->course('2026-12-17', '09:00');

        $this->withSession(['learner_locale' => 'ne'])
            ->get('/learn/driving-lessons?school='.$this->school->id)->assertOk()
            ->assertSee('अर्को महिना')
            ->assertSee('त्यस दिनका कोर्स समय हेर्न दिन छान्नुहोस्।')
            ->assertSee('पुस');
    }
}
