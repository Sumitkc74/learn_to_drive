<?php

namespace Tests\Feature;

use App\Models\{ClassPackage, DrivingSchool, LessonVehicle, PackageAppointment, PackageSwapRequest, SchoolMembership, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassPackageTest extends TestCase
{
    use RefreshDatabase;

    private function schoolWithInstructor(array $prices = []): DrivingSchool
    {
        $school = DrivingSchool::create(array_merge([
            'name' => 'Nepal Driving Center', 'status' => 'Approved',
            'package_14_price_paisa' => 1500000, 'package_30_price_paisa' => 2800000,
        ], $prices));
        $instructor = User::factory()->create(['name' => 'Sita Tamang', 'is_active' => true]);
        SchoolMembership::create([
            'driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor',
        ]);
        LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'Ba 1 Cha 1234', 'transmission' => 'Manual',
        ]);
        return $school;
    }

    private function startDate(int $daysAhead = 3): string
    {
        return now('Asia/Kathmandu')->addDays($daysAhead)->toDateString();
    }

    public function test_booking_creates_14_daily_appointments(): void
    {
        $school = $this->schoolWithInstructor();
        $learner = User::factory()->create(['is_active' => true]);

        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:00', 'session_minutes' => 60,
        ])->assertSessionHas('success');

        $package = ClassPackage::firstOrFail();
        $this->assertSame(1500000, $package->price_paisa);
        $this->assertSame(14, $package->appointments()->count());
        $first = $package->appointments()->first();
        $this->assertSame('09:00', $first->starts_at->format('H:i'));
        $this->assertSame('10:00', $first->ends_at->format('H:i'));
        $this->assertNotNull($first->instructor_id);
        $this->assertNotNull($first->lesson_vehicle_id);
    }

    public function test_booking_under_24_hours_is_rejected(): void
    {
        $school = $this->schoolWithInstructor();
        $learner = User::factory()->create(['is_active' => true]);

        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(0),
            'daily_time' => '18:30', 'session_minutes' => 30,
        ])->assertSessionHasErrors('start_date');
        $this->assertSame(0, ClassPackage::count());
    }

    public function test_locked_slot_is_rejected_when_capacity_full(): void
    {
        $school = $this->schoolWithInstructor();
        $first = User::factory()->create(['is_active' => true]);
        $second = User::factory()->create(['is_active' => true]);
        $payload = ['days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:00', 'session_minutes' => 60];

        $this->actingAs($first)->post('/learn/schools/'.$school->id.'/packages', $payload)
            ->assertSessionHas('success');
        // Capacity is 1 instructor / 1 vehicle, so the same time is locked.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages', $payload)
            ->assertSessionHasErrors('daily_time');
        $this->assertSame(1, ClassPackage::count());
    }

    public function test_30_minute_session_overlaps_60_minute_booking(): void
    {
        $school = $this->schoolWithInstructor();
        $first = User::factory()->create(['is_active' => true]);
        $second = User::factory()->create(['is_active' => true]);

        $this->actingAs($first)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:00', 'session_minutes' => 60,
        ])->assertSessionHas('success');
        // 09:30 for 30 minutes overlaps the 09:00-10:00 appointment.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:30', 'session_minutes' => 30,
        ])->assertSessionHasErrors('daily_time');
        // 10:00 for 30 minutes does not overlap and books fine.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '10:00', 'session_minutes' => 30,
        ])->assertSessionHas('success');
        $package = ClassPackage::where('user_id', $second->id)->firstOrFail();
        $this->assertSame(30, $package->session_minutes);
        $this->assertSame('10:30', $package->appointments()->first()->ends_at->format('H:i'));
    }

    public function test_unset_price_is_rejected(): void
    {
        $school = $this->schoolWithInstructor(['package_14_price_paisa' => null]);
        $learner = User::factory()->create(['is_active' => true]);

        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:00', 'session_minutes' => 60,
        ])->assertSessionHasErrors('days');
        $this->assertSame(0, ClassPackage::count());
    }

    public function test_school_seats_limit_class_size(): void
    {
        // One instructor/vehicle, but the school allows only... seats=1
        // is the cap either way; seats above availability cannot exceed it.
        $school = $this->schoolWithInstructor();
        $school->update(['class_seats' => 5]);
        $first = User::factory()->create(['is_active' => true]);
        $second = User::factory()->create(['is_active' => true]);
        $payload = ['days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:00', 'session_minutes' => 60];

        $this->actingAs($first)->post('/learn/schools/'.$school->id.'/packages', $payload)
            ->assertSessionHas('success');
        // Seats chosen by the school do not create instructors: the
        // single instructor/vehicle still caps the class at one.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages', $payload)
            ->assertSessionHasErrors('daily_time');
        $this->get('/learn/schools/'.$school->id)->assertOk()->assertSee('Seats per class');
    }

    public function test_school_page_shows_packages_and_locked_time(): void
    {
        $school = $this->schoolWithInstructor();
        $learner = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:00', 'session_minutes' => 60,
        ])->assertSessionHas('success');

        $this->actingAs($learner)
            ->get('/learn/schools/'.$school->id.'?package_days=14&package_minutes=60&package_start='.$this->startDate())
            ->assertOk()
            ->assertSee('Class packages')
            ->assertSee('14-day package')
            ->assertSee('Locked')
            ->assertSee('My packages at this school');
    }

    public function test_operating_window_and_break_exclude_slots(): void
    {
        $school = $this->schoolWithInstructor();
        $school->update(['class_start_time' => '09:00', 'class_end_time' => '12:00',
            'class_breaks' => [['start' => '10:00', 'end' => '10:30']]]);

        // 60-minute starts: 09:00 fits, 09:30 crosses the break,
        // 10:30 and 11:00 fit; nothing before 09:00 is offered.
        $this->get('/learn/schools/'.$school->id.'?package_minutes=60&package_start='.$this->startDate())
            ->assertOk()
            ->assertSee('Class hours')
            ->assertSee('09:00')
            ->assertDontSee('09:30')
            ->assertSee('10:30')
            ->assertDontSee('06:00');

        $learner = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:30', 'session_minutes' => 60,
        ])->assertSessionHasErrors('daily_time');
        $this->assertSame(0, ClassPackage::count());
    }

    public function test_conflict_offers_alternatives_split_and_swap_request(): void
    {
        $school = $this->schoolWithInstructor();
        $first = User::factory()->create(['is_active' => true]);
        $second = User::factory()->create(['is_active' => true]);
        // Existing booking 16:00-16:30 on the only vehicle.
        $this->actingAs($first)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '16:00', 'session_minutes' => 30,
        ])->assertSessionHas('success');

        // Second learner wants 15:30 for an hour: not just rejected.
        $response = $this->actingAs($second)
            ->from('/learn/schools/'.$school->id)
            ->post('/learn/schools/'.$school->id.'/packages', [
                'days' => 14, 'start_date' => $this->startDate(),
                'daily_time' => '15:30', 'session_minutes' => 60,
            ]);
        $response->assertSessionHasErrors('daily_time')
            ->assertSessionHas('package_alternatives');
        $alternatives = session('package_alternatives');
        $this->assertTrue($alternatives['swap_possible']);
        $this->assertTrue($alternatives['other_vehicle_checked']);
        $this->assertFalse($alternatives['other_vehicle_available']);
        $this->assertSame(['15:30', '16:30'], $alternatives['split_times']);
        $this->assertSame('16:30', $alternatives['next_available_time']);

        $this->actingAs($second)->get('/learn/schools/'.$school->id)
            ->assertOk()
            ->assertSee('Request the other learner to move')
            ->assertSee('Another vehicle was checked')
            ->assertSee('Book split session around the existing booking')
            ->assertSee('Book the next available class time')
            ->assertDontSee($first->email);

        // Option 1: request the other learner to move.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages/swap-request', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '15:30', 'session_minutes' => 60,
        ])->assertSessionHas('success');
        $swap = PackageSwapRequest::firstOrFail();
        $this->assertSame($second->id, $swap->requester_id);
        $this->assertSame($first->id, $swap->target_user_id);
        $this->assertSame('Pending', $swap->status);
        $this->assertTrue(DB::table('school_notifications')
            ->where('user_id', $first->id)->where('kind', 'package-swap')->exists());

        // Option 3: split session 15:30-16:00 + 16:30-17:00 daily.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '15:30', 'session_minutes' => 60,
            'allow_split' => 1, 'split_times' => '15:30,16:30',
        ])->assertSessionHas('success');
        $package = ClassPackage::where('user_id', $second->id)->firstOrFail();
        $this->assertSame(28, $package->appointments()->count());
        $dayOne = $package->appointments()->take(2)->get();
        $this->assertSame('15:30', $dayOne[0]->starts_at->format('H:i'));
        $this->assertSame('16:00', $dayOne[0]->ends_at->format('H:i'));
        $this->assertSame('16:30', $dayOne[1]->starts_at->format('H:i'));
        $this->assertSame('17:00', $dayOne[1]->ends_at->format('H:i'));
    }

    // First learner holds 16:00-16:30; second asks them to move so a
    // 15:30 one-hour session fits. Returns [school, first, second, swap].
    private function swapScenario(): array
    {
        $school = $this->schoolWithInstructor();
        $first = User::factory()->create(['name' => 'Aarav Sharma', 'is_active' => true]);
        $second = User::factory()->create(['name' => 'Maya Gurung', 'is_active' => true]);
        $this->actingAs($first)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '16:00', 'session_minutes' => 30,
        ])->assertSessionHas('success');
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages/swap-request', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '15:30', 'session_minutes' => 60,
        ])->assertSessionHas('success');
        return [$school, $first, $second, PackageSwapRequest::firstOrFail()];
    }

    public function test_swap_decline_notifies_requester_and_keeps_booking(): void
    {
        [$school, $first, $second, $swap] = $this->swapScenario();

        $this->actingAs($first)->get('/learn/schools/'.$school->id)
            ->assertOk()->assertSee('Swap requests for you')
            ->assertSee('Accept and move my class')->assertSee('Decline request')
            ->assertDontSee($second->email);
        $this->actingAs($second)->get('/learn/schools/'.$school->id)
            ->assertOk()->assertSee('Your swap requests')->assertSee('Pending');

        $this->actingAs($first)
            ->post('/learn/schools/'.$school->id.'/packages/swap-requests/'.$swap->id.'/decline')
            ->assertSessionHas('success');
        $this->assertSame('Declined', $swap->fresh()->status);
        $package = ClassPackage::where('user_id', $first->id)->firstOrFail();
        $this->assertSame('16:00', $package->daily_time);
        $this->assertTrue(DB::table('school_notifications')
            ->where('user_id', $second->id)->where('kind', 'package-swap')
            ->where('message', 'like', '%declined%')->exists());
        // Already answered: acting again is an error, status unchanged.
        $this->actingAs($first)
            ->post('/learn/schools/'.$school->id.'/packages/swap-requests/'.$swap->id.'/accept')
            ->assertSessionHasErrors('swap');
        $this->assertSame('Declined', $swap->fresh()->status);
    }

    public function test_swap_accept_moves_target_and_frees_slot(): void
    {
        [$school, $first, $second, $swap] = $this->swapScenario();

        $this->actingAs($first)
            ->post('/learn/schools/'.$school->id.'/packages/swap-requests/'.$swap->id.'/accept')
            ->assertSessionHas('success');
        $this->assertSame('Accepted', $swap->fresh()->status);
        $package = ClassPackage::where('user_id', $first->id)->firstOrFail();
        // Next available daily time after 16:00 for a 30-minute session.
        $this->assertSame('16:30', $package->daily_time);
        $this->assertSame(14, $package->appointments()->count());
        foreach ($package->appointments as $appt) {
            $this->assertSame('16:30', $appt->starts_at->format('H:i'));
            $this->assertSame('17:00', $appt->ends_at->format('H:i'));
            $this->assertNotNull($appt->instructor_id);
            $this->assertNotNull($appt->lesson_vehicle_id);
        }
        $this->assertTrue(DB::table('school_notifications')
            ->where('user_id', $second->id)->where('kind', 'package-swap')
            ->where('message', 'like', '%free to book%')->exists());
        $this->assertTrue(DB::table('school_notifications')
            ->where('user_id', $first->id)->where('kind', 'package-swap')
            ->where('message', 'like', '%16:30%')->exists());

        // The freed time now books for the requester.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '15:30', 'session_minutes' => 60,
        ])->assertSessionHas('success');
        $this->actingAs($second)->get('/learn/schools/'.$school->id)
            ->assertOk()->assertSee('Your swap requests')->assertSee('Accepted');
    }

    public function test_only_target_can_answer_swap_request(): void
    {
        [$school, $first, $second, $swap] = $this->swapScenario();
        $third = User::factory()->create(['is_active' => true]);

        foreach ([$second, $third] as $actor) {
            $this->actingAs($actor)
                ->post('/learn/schools/'.$school->id.'/packages/swap-requests/'.$swap->id.'/accept')
                ->assertForbidden();
            $this->actingAs($actor)
                ->post('/learn/schools/'.$school->id.'/packages/swap-requests/'.$swap->id.'/decline')
                ->assertForbidden();
        }
        $this->assertSame('Pending', $swap->fresh()->status);
        $this->assertSame('16:00',
            ClassPackage::where('user_id', $first->id)->firstOrFail()->daily_time);
    }

    public function test_swap_accept_with_no_alternative_stays_pending(): void
    {
        $school = $this->schoolWithInstructor();
        // Only 15:30-17:00 exists; every 30-minute slot ends up taken.
        $school->update(['class_start_time' => '15:30', 'class_end_time' => '17:00']);
        $first = User::factory()->create(['is_active' => true]);
        $blocker = User::factory()->create(['is_active' => true]);
        $second = User::factory()->create(['is_active' => true]);
        $this->actingAs($first)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '16:00', 'session_minutes' => 30,
        ])->assertSessionHas('success');
        foreach (['15:30', '16:30'] as $time) {
            $this->actingAs($blocker)->post('/learn/schools/'.$school->id.'/packages', [
                'days' => 14, 'start_date' => $this->startDate(),
                'daily_time' => $time, 'session_minutes' => 30,
            ])->assertSessionHas('success');
        }
        $swap = PackageSwapRequest::create([
            'requester_id' => $second->id, 'target_user_id' => $first->id,
            'driving_school_id' => $school->id,
            'class_package_id' => ClassPackage::where('user_id', $first->id)->firstOrFail()->id,
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '15:30', 'session_minutes' => 60, 'status' => 'Pending',
        ]);

        $this->actingAs($first)
            ->post('/learn/schools/'.$school->id.'/packages/swap-requests/'.$swap->id.'/accept')
            ->assertSessionHasErrors('swap');
        $this->assertSame('Pending', $swap->fresh()->status);
        $this->assertSame('16:00',
            ClassPackage::where('user_id', $first->id)->firstOrFail()->daily_time);
    }

    public function test_other_vehicle_fits_same_time(): void
    {
        $school = $this->schoolWithInstructor();
        $instructor2 = User::factory()->create(['name' => 'Hari Bahadur', 'is_active' => true]);
        SchoolMembership::create([
            'driving_school_id' => $school->id, 'user_id' => $instructor2->id, 'role' => 'Instructor',
        ]);
        LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor2->id,
            'name' => 'Hyundai i10', 'registration' => 'Ba 2 Cha 5678', 'transmission' => 'Manual',
        ]);
        $first = User::factory()->create(['is_active' => true]);
        $second = User::factory()->create(['is_active' => true]);
        $payload = ['days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:00', 'session_minutes' => 60];

        $this->actingAs($first)->post('/learn/schools/'.$school->id.'/packages', $payload)
            ->assertSessionHas('success');
        // Another vehicle can fit the full session, so it just books.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages', $payload)
            ->assertSessionHas('success');
        $vehicles = PackageAppointment::pluck('lesson_vehicle_id')->unique();
        $this->assertSame(2, $vehicles->count());
    }
}
