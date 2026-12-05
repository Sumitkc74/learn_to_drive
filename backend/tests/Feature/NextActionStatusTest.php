<?php

namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PremiumPayment, PrivateLessonRequest, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NextActionStatusTest extends TestCase
{
    use RefreshDatabase;

    private function offering(): array
    {
        $teacher = User::factory()->create(['is_active' => true]);
        $learner = User::factory()->create(['is_active' => true]);
        $school = DrivingSchool::create(['name' => 'Next Action Academy', 'status' => 'Approved', 'booking_mode' => 'live']);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $teacher->id, 'role' => 'Instructor']);
        $car = LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Training car', 'registration' => 'NEXT-1', 'transmission' => 'Manual',
        ]);

        return [$teacher, $learner, $school, $car];
    }

    private function nepalDate($date): string
    {
        return $date->copy()->timezone('Asia/Kathmandu')->format('d M Y, H:i');
    }

    public function test_booking_statuses_show_who_acts_next_and_by_when(): void
    {
        [, $learner, , $car] = $this->offering();
        $future = DrivingLesson::create([
            'lesson_vehicle_id' => $car->id, 'starts_at' => now()->addDays(2)->setTime(9, 0),
            'ends_at' => now()->addDays(2)->setTime(10, 0), 'price_npr' => 1000, 'meeting_point' => 'School',
        ]);
        $cancelled = DrivingLesson::create([
            'lesson_vehicle_id' => $car->id, 'starts_at' => now()->addDays(3)->setTime(9, 0),
            'ends_at' => now()->addDays(3)->setTime(10, 0), 'price_npr' => 1000, 'meeting_point' => 'School',
        ]);
        LessonBooking::create(['driving_lesson_id' => $future->id, 'active_lesson_id' => $future->id, 'learner_id' => $learner->id, 'status' => 'Booked']);
        LessonBooking::create(['driving_lesson_id' => $cancelled->id, 'learner_id' => $learner->id, 'status' => 'Cancelled']);

        $this->actingAs($learner)->get(route('learn.lessons.bookings'))->assertOk()
            ->assertSee('Next: attend on '.$this->nepalDate($future->starts_at).' Nepal time (GMT+5:45). Reschedule or cancel before it starts.')
            ->assertSee('Next: no action needed. Book another course if you still want a lesson.');
    }

    public function test_private_request_statuses_show_who_acts_next_and_by_when(): void
    {
        [$teacher, $learner, $school, $car] = $this->offering();
        foreach (['Pending' => 2, 'PriceProposed' => 3, 'Declined' => 4] as $status => $days) {
            PrivateLessonRequest::create([
                'learner_id' => $learner->id, 'driving_school_id' => $school->id,
                'instructor_id' => $teacher->id, 'lesson_vehicle_id' => $car->id,
                'starts_at' => now()->addDays($days)->setTime(9, 0), 'duration_minutes' => 60,
                'meeting_point' => 'School', 'status' => $status,
                'proposed_price_npr' => $status === 'PriceProposed' ? 1500 : null,
            ]);
        }
        $pendingDate = $this->nepalDate(now()->addDays(2)->setTime(9, 0));
        $proposalDate = $this->nepalDate(now()->addDays(3)->setTime(9, 0));

        $this->actingAs($learner)->get(route('learn.private-lessons'))->assertOk()
            ->assertSee('Next: the instructor reviews your request and proposes a price before '.$pendingDate.' Nepal time (GMT+5:45).')
            ->assertSee('Next: review the proposed price and respond before '.$proposalDate.' Nepal time (GMT+5:45).')
            ->assertSee('Next: no action needed. Request another session if you still want one.');
    }

    public function test_premium_history_statuses_show_who_acts_next(): void
    {
        [, $learner] = $this->offering();
        foreach ([
            ['manual', 'Pending'], ['khalti', 'Pending'], ['manual', 'Paid'],
            ['manual', 'Rejected'], ['khalti', 'Initiation failed'], ['manual', 'Refunded'],
        ] as [$gateway, $status]) {
            PremiumPayment::create([
                'id' => (string) Str::uuid(), 'user_id' => $learner->id, 'gateway' => $gateway,
                'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => $status,
            ]);
        }

        $this->actingAs($learner)->get(route('learn.payments'))->assertOk()
            ->assertSee('Next: the admin team reviews it. No action needed; do not pay again.')
            ->assertSee('Next: payment is checked automatically. No action needed; do not pay again.')
            ->assertSee('Next: no action needed. Premium is active.')
            ->assertSee('Next: submit a new manual payment from the Premium page if you still want Premium.')
            ->assertSee('Next: try checkout again from the Premium page. No Premium access was added.')
            ->assertSee('Next: no action needed.');
    }
}
