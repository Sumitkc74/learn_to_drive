<?php

namespace Tests\Feature;

use App\Models\DrivingLesson;
use App\Models\DrivingSchool;
use App\Models\LessonBooking;
use App\Models\LessonVehicle;
use App\Models\Question;
use App\Models\SchoolMembership;
use App\Models\SupportTicket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Review-25 track B (UI/demo/admin): demo phone prompt, sample
 * activity labelling, role walkthroughs, calendar next-upcoming and
 * filter preservation, and demo-admin dashboard/sidebar scope.
 */
class DemoCalendarUiTest extends TestCase
{
    use RefreshDatabase;

    private function listedSchool(): DrivingSchool
    {
        $school = DrivingSchool::create(['name' => 'Real Listed School', 'address' => 'Chabahil, Kathmandu', 'phone' => '01-1234567', 'status' => 'Approved', 'booking_mode' => 'practice', 'package_14_price_paisa' => 800000, 'package_30_price_paisa' => 1500000, 'source_name' => 'Directory', 'source_url' => 'https://example.com/school']);
        $instructor = User::factory()->create(['name' => 'Sample Instructor Name', 'is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        $vehicle = LessonVehicle::create(['name' => 'Sample Car Name', 'registration' => 'BA1PA1111', 'instructor_id' => $instructor->id, 'driving_school_id' => $school->id, 'transmission' => 'Manual']);
        DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id, 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(), 'price_npr' => 1000, 'meeting_point' => 'Chabahil', 'cancelled' => false]);

        return $school;
    }

    private function enterDemo(string $role = 'learner')
    {
        $response = $this->post(route('learn.demo-login.role', $role));
        $this->withCookie('demo_session', $response->getCookie('demo_session')->getValue());

        return $response;
    }

    public function test_phone_number_prompt_is_suppressed_for_demo_learners_only(): void
    {
        $this->listedSchool();
        $this->enterDemo('learner')->assertRedirect(route('learn.account'));
        $this->assertTrue(blank(auth()->user()->phoneNumber));
        $this->get(route('learn.account'))->assertOk()->assertDontSee('Add your phone number');
        $this->get(route('learn.settings'))->assertOk()->assertDontSee('Add your phone number');

        $real = User::factory()->create(['is_active' => true, 'phoneNumber' => null]);
        $this->actingAs($real)->get(route('learn.account'))->assertOk()->assertSee('Add your phone number');
    }

    public function test_seeded_practice_history_is_labelled_sample_activity(): void
    {
        $this->listedSchool();
        $this->enterDemo('learner');
        $this->get(route('learn.account'))->assertOk()
            ->assertSee('Sample activity')
            ->assertSee('The sessions already here when you opened the demo were added to show history, streaks and review.')
            ->assertSee('This includes sample sessions added for the demo.');

        $real = User::factory()->create(['is_active' => true]);
        $this->actingAs($real)->get(route('learn.account'))->assertOk()->assertDontSee('Sample activity');
    }

    public function test_demo_page_has_role_walkthroughs_and_reset_lifetime_copy(): void
    {
        $this->listedSchool();
        $this->get(route('learn.demo'))->assertOk()
            ->assertSee('Open My learning to see the sample practice history and review plan.')
            ->assertSee('Book the available sample course, then find it in My calendar.')
            ->assertSee('Ask the AI study assistant a question')
            ->assertSee('Open the school dashboard for your sample school.')
            ->assertSee('Open the teaching calendar and try publishing a lesson time.')
            ->assertSee('Notice changes are disabled: this role is read-only and real details stay hidden.')
            ->assertSee('Resetting the demo gives you a fresh copy but keeps the time left');

        $this->enterDemo('learner');
        $this->get(route('learn.account'))->assertOk()
            ->assertSee('Reset keeps the time left');
    }

    /** @return array{0: User, 1: DrivingSchool, 2: User, 3: LessonVehicle} */
    private function calendarFixture(): array
    {
        $school = DrivingSchool::create(['name' => 'East', 'status' => 'Approved']);
        $owner = User::factory()->create(['is_active' => true, 'name' => 'Maya Shah', 'email' => 'east.owner@academy.org']);
        $school->memberships()->create(['role' => 'Owner', 'user_id' => $owner->id]);
        $teacher = User::factory()->create(['is_active' => true]);
        $school->memberships()->create(['role' => 'Instructor', 'user_id' => $teacher->id]);
        $vehicle = LessonVehicle::create(['name' => 'East car', 'registration' => 'EAST123',
            'instructor_id' => $teacher->id, 'driving_school_id' => $school->id, 'transmission' => 'Manual']);
        $learner = User::factory()->create(['is_active' => true]);

        return [$learner, $school, $teacher, $vehicle];
    }

    private function bookedLesson(User $learner, LessonVehicle $vehicle, string $nepalStart): DrivingLesson
    {
        $start = CarbonImmutable::parse($nepalStart, 'Asia/Kathmandu')->utc();
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id, 'price_npr' => 800,
            'starts_at' => $start, 'ends_at' => $start->addHour(), 'meeting_point' => 'Office']);
        LessonBooking::create(['driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id,
            'learner_id' => $learner->id, 'status' => 'Booked']);

        return $lesson;
    }

    public function test_calendar_midnight_and_month_boundary_belong_to_nepal_date(): void
    {
        [$learner, , , $vehicle] = $this->calendarFixture();
        $lateJan = $this->bookedLesson($learner, $vehicle, '2027-01-31 23:59');
        $midnightFeb = $this->bookedLesson($learner, $vehicle, '2027-02-01 00:00');

        // January month view ends at Nepal midnight: the 23:59 lesson
        // is in, the 00:00 next-month lesson is not.
        $this->actingAs($learner)->get(route('learn.calendar', ['scope' => 'mine', 'view' => 'month', 'date' => '2027-01-31']))
            ->assertOk()
            ->assertViewHas('events', fn ($events) => $events->pluck('id')->all() === [$lateJan->id]);
        // February month and the midnight day itself include it.
        foreach (['month', 'day', 'agenda'] as $view) {
            $this->actingAs($learner)->get(route('learn.calendar', ['scope' => 'mine', 'view' => $view, 'date' => '2027-02-01']))
                ->assertOk()
                ->assertViewHas('events', fn ($events) => $events->pluck('id')->all() === [$midnightFeb->id])
                ->assertSee('00:00');
        }
        // The day before does not claim the midnight lesson.
        $this->actingAs($learner)->get(route('learn.calendar', ['scope' => 'mine', 'view' => 'day', 'date' => '2027-01-31']))
            ->assertOk()
            ->assertViewHas('events', fn ($events) => $events->pluck('id')->all() === [$lateJan->id]);
    }

    public function test_calendar_highlights_and_opens_next_upcoming_and_preserves_filters_across_views(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-31 23:30', 'Asia/Kathmandu'));
        [$learner, $school, $teacher, $vehicle] = $this->calendarFixture();
        $this->bookedLesson($learner, $vehicle, '2027-01-31 23:59');
        $this->bookedLesson($learner, $vehicle, '2027-02-01 00:00');

        $filters = ['scope' => 'mine', 'date' => '2027-01-31',
            'school' => $school->id, 'instructor' => $teacher->id,
            'car' => $vehicle->id, 'status' => 'Booked'];
        $content = $this->actingAs($learner)
            ->get(route('learn.calendar', $filters + ['view' => 'month']))
            ->assertOk()
            ->assertSee('Next upcoming')
            ->assertSee('Open next upcoming')
            ->assertSee('cal-next-summary', false)
            ->assertSee('cal-next-cell', false)
            ->assertSee('1 upcoming in this view')
            ->getContent();
        // Open-next link goes to that day and keeps every filter.
        $this->assertStringContainsString('view=day', $content);
        foreach (['school='.$school->id, 'instructor='.$teacher->id, 'car='.$vehicle->id, 'status=Booked'] as $param) {
            $this->assertStringContainsString($param, $content);
        }
        // Every view switch keeps the filters too.
        foreach (['week', 'day', 'agenda'] as $view) {
            $this->assertStringContainsString('view='.$view, $content);
        }
        $week = $this->actingAs($learner)
            ->get(route('learn.calendar', $filters + ['view' => 'week']))
            ->assertOk()->assertSee('cal-next-tag', false)->getContent();
        $this->assertStringContainsString('status=Booked', $week);
    }

    public function test_demo_admin_dashboard_explains_restrictions_and_trims_revenue(): void
    {
        $this->listedSchool();
        $real = User::factory()->create(['is_active' => true]);
        SupportTicket::create(['user_id' => $real->id, 'type' => 'Complaint', 'status' => 'New',
            'subject' => 'Real ticket', 'message' => 'Real message']);
        Question::create(['question' => 'Draft?', 'option1' => 'A', 'option2' => 'B', 'option3' => 'C', 'option4' => 'D',
            'correctOption' => 'A', 'explanation' => 'Wait.', 'status' => 'Draft', 'category' => 'General', 'difficulty' => 'Easy']);
        DrivingSchool::create(['name' => 'Pending Real School', 'status' => 'Pending']);

        $this->enterDemo('admin')->assertRedirect(route('adminDashboard'));
        $this->get(route('adminDashboard'))->assertOk()
            ->assertSee('Figures below describe your demo copy and its sample activity only.')
            ->assertSee('Import alerts describe real content operations, so they are hidden in the demo.')
            ->assertSee('The real content review queue is hidden in the demo')
            ->assertSee('Content readiness counts real questions waiting for checks, so they are hidden in the demo.')
            ->assertSee('System health describes the real server, worker and storage, so it is hidden in the demo.')
            ->assertSee('Link-check results describe real tutorials and notices, so they are hidden in the demo.')
            ->assertSee('Accounts in your demo copy')
            ->assertSee('Simulated payments (demo)')
            ->assertSee('Demo money')
            ->assertSee('Simulated only')
            ->assertDontSee('currently unavailable')
            ->assertDontSee('Revenue breakdown')
            ->assertDontSee('Total platform revenue')
            // Sidebar badges are demo-scoped: real queue counts (new
            // ticket, draft question, pending school) must not show.
            ->assertDontSee('waiting"', false);

        $this->get(route('adminAnalytics'))->assertOk()
            ->assertSee('Demo sample activity')
            ->assertSee('Demo copy only')
            ->assertDontSee('Demo, test and admin/owner accounts are not counted in any number on this page.');

        // A real admin still gets the full dashboard and real badges.
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertSee('Total users')
            ->assertSee('Revenue breakdown')
            ->assertSee('waiting"', false);
    }
}
