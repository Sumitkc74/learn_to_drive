<?php

namespace Tests\Feature;

use App\Models\{ClassPackage, DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PackageAppointment, PackageSwapRequest, PrivateLessonRequest, SchoolMembership, User};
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
        $this->makePartner($school);
        $instructor = User::factory()->create(['name' => 'Sita Tamang', 'is_active' => true]);
        SchoolMembership::create([
            'driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor',
        ]);
        LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'Ba '.random_int(1000, 999999).' Cha', 'transmission' => 'Manual',
        ]);
        return $school;
    }

    private function learner(DrivingSchool $school, array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['is_active' => true], $attrs));
        SchoolMembership::create([
            'driving_school_id' => $school->id, 'user_id' => $user->id,
            'role' => 'Student', 'enrollment_status' => 'Active',
        ]);
        return $user;
    }

    private function startDate(int $daysAhead = 3): string
    {
        return now('Asia/Kathmandu')->addDays($daysAhead)->toDateString();
    }

    public function test_booking_creates_14_daily_appointments(): void
    {
        $school = $this->schoolWithInstructor();
        $learner = $this->learner($school);

        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:00', 'session_minutes' => 60,
        ])->assertSessionHas('success');

        $package = ClassPackage::firstOrFail();
        $this->assertSame(1500000, $package->price_paisa);
        $this->assertSame(14, $package->appointments()->count());
        $first = $package->appointments()->first();
        $this->assertSame('09:00', $first->starts_at->copy()->timezone('Asia/Kathmandu')->format('H:i'));
        // Stored in UTC like every other booking system (09:00 NPT = 03:15 UTC).
        $this->assertSame('03:15', $first->starts_at->copy()->utc()->format('H:i'));
        $this->assertSame('10:00', $first->ends_at->copy()->timezone('Asia/Kathmandu')->format('H:i'));
        $this->assertNotNull($first->instructor_id);
        $this->assertNotNull($first->lesson_vehicle_id);
    }

    public function test_booking_under_24_hours_is_rejected(): void
    {
        $school = $this->schoolWithInstructor();
        $learner = $this->learner($school);

        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(0),
            'daily_time' => '18:30', 'session_minutes' => 30,
        ])->assertSessionHasErrors('start_date');
        $this->assertSame(0, ClassPackage::count());
    }

    public function test_locked_slot_is_rejected_when_capacity_full(): void
    {
        $school = $this->schoolWithInstructor();
        $first = $this->learner($school);
        $second = $this->learner($school);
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
        $first = $this->learner($school);
        $second = $this->learner($school);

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
        $this->assertSame('10:30', $package->appointments()->first()->ends_at->copy()->timezone('Asia/Kathmandu')->format('H:i'));
    }

    public function test_unset_price_is_rejected(): void
    {
        $school = $this->schoolWithInstructor(['package_14_price_paisa' => null]);
        $learner = $this->learner($school);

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
        $first = $this->learner($school);
        $second = $this->learner($school);
        $payload = ['days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:00', 'session_minutes' => 60];

        $this->actingAs($first)->post('/learn/schools/'.$school->id.'/packages', $payload)
            ->assertSessionHas('success');
        // Seats chosen by the school do not create instructors: the
        // single instructor/vehicle still caps the class at one.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages', $payload)
            ->assertSessionHasErrors('daily_time');
        $this->get('/learn/schools/'.$school->id)->assertOk()->assertSee('seat per class');
    }

    public function test_school_page_shows_packages_and_locked_time(): void
    {
        $school = $this->schoolWithInstructor();
        $learner = $this->learner($school);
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
            ->assertSee('09:00–12:00')
            ->assertSee('09:00')
            ->assertDontSee('09:30')
            ->assertSee('10:30')
            ->assertDontSee('06:00');

        $learner = $this->learner($school);
        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '09:30', 'session_minutes' => 60,
        ])->assertSessionHasErrors('daily_time');
        $this->assertSame(0, ClassPackage::count());
    }

    public function test_conflict_offers_alternatives_split_and_swap_request(): void
    {
        $school = $this->schoolWithInstructor();
        $first = $this->learner($school);
        $second = $this->learner($school);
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
        $this->assertSame('15:30', $dayOne[0]->starts_at->copy()->timezone('Asia/Kathmandu')->format('H:i'));
        $this->assertSame('16:00', $dayOne[0]->ends_at->copy()->timezone('Asia/Kathmandu')->format('H:i'));
        $this->assertSame('16:30', $dayOne[1]->starts_at->copy()->timezone('Asia/Kathmandu')->format('H:i'));
        $this->assertSame('17:00', $dayOne[1]->ends_at->copy()->timezone('Asia/Kathmandu')->format('H:i'));
    }

    // First learner holds 16:00-16:30; second asks them to move so a
    // 15:30 one-hour session fits. Returns [school, first, second, swap].
    private function swapScenario(): array
    {
        $school = $this->schoolWithInstructor();
        $first = $this->learner($school, ['name' => 'Aarav Sharma']);
        $second = $this->learner($school, ['name' => 'Maya Gurung']);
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
            $this->assertSame('16:30', $appt->starts_at->copy()->timezone('Asia/Kathmandu')->format('H:i'));
            $this->assertSame('17:00', $appt->ends_at->copy()->timezone('Asia/Kathmandu')->format('H:i'));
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
        $third = $this->learner($school);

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
        $first = $this->learner($school);
        $blocker = $this->learner($school);
        $second = $this->learner($school);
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
        $first = $this->learner($school);
        $second = $this->learner($school);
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

    private function instructorOf(DrivingSchool $school): User
    {
        return User::findOrFail(SchoolMembership::where('driving_school_id', $school->id)
            ->where('role', 'Instructor')->value('user_id'));
    }

    private function bookPackage(User $learner, DrivingSchool $school, string $time = '09:00', int $minutes = 60)
    {
        return $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => $time, 'session_minutes' => $minutes,
        ]);
    }

    public function test_enrollment_required_and_instructor_cannot_book_own_school(): void
    {
        $school = $this->schoolWithInstructor();
        $outsider = User::factory()->create(['is_active' => true]);
        $this->bookPackage($outsider, $school)->assertSessionHasErrors('days');
        $this->bookPackage($this->instructorOf($school), $school)->assertSessionHasErrors('days');
        $this->assertSame(0, ClassPackage::count());
    }

    public function test_cancel_package_frees_future_sessions(): void
    {
        $school = $this->schoolWithInstructor();
        $first = $this->learner($school);
        $second = $this->learner($school);
        $this->bookPackage($first, $school)->assertSessionHas('success');
        $package = ClassPackage::firstOrFail();

        // Another learner cannot cancel it.
        $this->actingAs($second)
            ->post('/learn/schools/'.$school->id.'/packages/'.$package->id.'/cancel')
            ->assertNotFound();
        $this->actingAs($first)
            ->post('/learn/schools/'.$school->id.'/packages/'.$package->id.'/cancel')
            ->assertSessionHas('success');
        $this->assertSame('Cancelled', $package->fresh()->status);
        $this->assertSame(0, $package->appointments()->where('status', 'Booked')->count());
        // The freed time books for someone else.
        $this->bookPackage($second, $school)->assertSessionHas('success');
    }

    public function test_completed_package_status_on_read_and_command(): void
    {
        $school = $this->schoolWithInstructor();
        $learner = $this->learner($school);
        $package = ClassPackage::create([
            'user_id' => $learner->id, 'driving_school_id' => $school->id, 'days' => 14,
            'start_date' => now('Asia/Kathmandu')->subDays(20)->toDateString(),
            'daily_time' => '09:00', 'session_minutes' => 60,
            'price_paisa' => 0, 'status' => 'Active',
        ]);
        PackageAppointment::create([
            'class_package_id' => $package->id,
            'appointment_date' => now('Asia/Kathmandu')->subDay()->toDateString(),
            'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour(),
            'status' => 'Booked',
        ]);
        $this->actingAs($learner)->get('/learn/schools/'.$school->id)
            ->assertOk()->assertSee('Completed');
        $this->assertSame('Completed', $package->fresh()->status);
    }

    public function test_published_lesson_and_class_session_block_package(): void
    {
        $school = $this->schoolWithInstructor();
        $instructor = $this->instructorOf($school);
        $vehicle = LessonVehicle::where('driving_school_id', $school->id)->firstOrFail();
        $start = \Carbon\Carbon::parse($this->startDate().' 09:00', 'Asia/Kathmandu')->utc();
        DrivingLesson::create([
            'lesson_vehicle_id' => $vehicle->id, 'starts_at' => $start,
            'ends_at' => $start->copy()->addHour(), 'price_npr' => 1000,
            'meeting_point' => 'Chabahil',
        ]);
        $learner = $this->learner($school);
        $this->bookPackage($learner, $school)->assertSessionHasErrors('daily_time');
        $this->assertSame(0, ClassPackage::count());

        // A class session for the same instructor blocks 11:00 too.
        $courseId = DB::table('school_courses')->insertGetId([
            'driving_school_id' => $school->id, 'title' => 'Theory',
            'description' => 'Theory', 'created_at' => now(), 'updated_at' => now()]);
        $batchId = DB::table('school_batches')->insertGetId([
            'school_course_id' => $courseId, 'instructor_id' => $instructor->id,
            'name' => 'Batch A', 'starts_on' => $this->startDate(),
            'ends_on' => $this->startDate(20), 'capacity' => 10,
            'created_at' => now(), 'updated_at' => now()]);
        $classStart = \Carbon\Carbon::parse($this->startDate().' 11:00', 'Asia/Kathmandu')->utc();
        DB::table('school_class_sessions')->insert([
            'school_batch_id' => $batchId, 'starts_at' => $classStart,
            'ends_at' => $classStart->copy()->addHour(), 'location' => 'Room 1',
            'created_at' => now(), 'updated_at' => now()]);
        $this->bookPackage($learner, $school, '11:00')->assertSessionHasErrors('daily_time');
        $this->assertSame(0, ClassPackage::count());
    }

    public function test_package_blocks_private_request_publish_and_lesson_booking(): void
    {
        $school = $this->schoolWithInstructor();
        $instructor = $this->instructorOf($school);
        $vehicle = LessonVehicle::where('driving_school_id', $school->id)->firstOrFail();
        $learner = $this->learner($school);
        $this->bookPackage($learner, $school)->assertSessionHas('success');

        // Private request overlapping the package appointment.
        $other = $this->learner($school);
        $this->actingAs($other)->post('/learn/private-lessons', [
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => $this->startDate().'T09:30', 'duration' => 60,
            'meeting_point' => 'Chabahil',
        ])->assertSessionHasErrors('starts_at');
        $this->assertSame(0, PrivateLessonRequest::count());

        // Instructor publishing a lesson over their package session.
        $this->actingAs($instructor)->post('/learn/instructor/lessons', [
            'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => $this->startDate().'T09:30', 'duration' => 60,
            'price_npr' => 1000, 'meeting_point' => 'Chabahil',
        ])->assertSessionHasErrors('starts_at');

        // Learner booking a published lesson over their own package.
        $instructor2 = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id,
            'user_id' => $instructor2->id, 'role' => 'Instructor']);
        $vehicle2 = LessonVehicle::create(['driving_school_id' => $school->id,
            'instructor_id' => $instructor2->id, 'name' => 'Hyundai i10',
            'registration' => 'Ba 2 Cha 9999', 'transmission' => 'Manual']);
        $start = \Carbon\Carbon::parse($this->startDate().' 09:30', 'Asia/Kathmandu')->utc();
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle2->id,
            'starts_at' => $start, 'ends_at' => $start->copy()->addHour(),
            'price_npr' => 1000, 'meeting_point' => 'Chabahil']);
        $this->actingAs($learner)->post('/learn/driving-lessons/'.$lesson->id.'/book')
            ->assertSessionHasErrors('lesson');
        $this->assertSame(0, LessonBooking::count());

        // Recurring generation skips the package-blocked slot.
        $schedule = \App\Models\LessonSchedule::create([
            'instructor_id' => $instructor->id, 'lesson_vehicle_id' => $vehicle->id,
            'active' => true,
            'days_of_week' => [\Carbon\Carbon::parse($this->startDate(), 'Asia/Kathmandu')->dayOfWeek],
            'start_time' => '09:00', 'duration_minutes' => 60,
            'price_npr' => 1000, 'meeting_point' => 'Chabahil']);
        \App\Services\RecurringLessonGenerator::generateFor($schedule);
        $this->assertSame(0, DrivingLesson::where('lesson_schedule_id', $schedule->id)
            ->where('starts_at', \Carbon\Carbon::parse($this->startDate().' 09:00', 'Asia/Kathmandu')->utc())
            ->count());
    }

    public function test_own_overlapping_package_rejected(): void
    {
        $school = $this->schoolWithInstructor();
        $learner = $this->learner($school);
        $this->bookPackage($learner, $school)->assertSessionHas('success');
        $this->bookPackage($learner, $school, '09:30', 30)->assertSessionHasErrors('daily_time');
        $this->assertSame(1, ClassPackage::count());
    }

    public function test_split_validation_rejects_scattered_or_invalid_halves(): void
    {
        $school = $this->schoolWithInstructor();
        $first = $this->learner($school);
        $second = $this->learner($school);
        $this->bookPackage($first, $school, '16:00', 30)->assertSessionHas('success');
        $base = ['days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '15:30', 'session_minutes' => 60, 'allow_split' => 1];
        // Halves scattered far from the requested time.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages',
            $base + ['split_times' => '06:00,18:00'])->assertSessionHasErrors('split_times');
        // Duplicate halves.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages',
            $base + ['split_times' => '15:30,15:30'])->assertSessionHasErrors('split_times');
        // A 30-minute session cannot split.
        $this->actingAs($second)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => $this->startDate(), 'daily_time' => '15:30',
            'session_minutes' => 30, 'allow_split' => 1, 'split_times' => '15:30,16:30',
        ])->assertSessionHasErrors('split_times');
        $this->assertSame(1, ClassPackage::count());
    }

    public function test_swap_requires_full_slot_dedupes_and_expires(): void
    {
        $school = $this->schoolWithInstructor();
        $learner = $this->learner($school);
        // Nothing booked: the slot is not locked, no swap request.
        $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages/swap-request', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '15:30', 'session_minutes' => 60,
        ])->assertSessionHasErrors('daily_time');
        $this->assertSame(0, PackageSwapRequest::count());

        [$school2, $first, $second, $swap] = $this->swapScenario();
        $this->actingAs($second)->post('/learn/schools/'.$school2->id.'/packages/swap-request', [
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '15:30', 'session_minutes' => 60,
        ])->assertSessionHasErrors('daily_time');
        $this->assertSame(1, PackageSwapRequest::count());

        // Past start date expires on read.
        $swap->update(['start_date' => now('Asia/Kathmandu')->subDay()->toDateString()]);
        $this->actingAs($first)->get('/learn/schools/'.$school2->id)
            ->assertOk()->assertDontSee('Swap requests for you');
        $this->assertSame('Expired', $swap->fresh()->status);
    }

    public function test_swap_accept_holds_freed_slot_and_declines_siblings(): void
    {
        [$school, $first, $second, $swap] = $this->swapScenario();
        $third = $this->learner($school);
        $sibling = PackageSwapRequest::create([
            'requester_id' => $third->id, 'target_user_id' => $first->id,
            'driving_school_id' => $school->id, 'class_package_id' => $swap->class_package_id,
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '15:30', 'session_minutes' => 60, 'status' => 'Pending',
        ]);
        $this->actingAs($first)
            ->post('/learn/schools/'.$school->id.'/packages/swap-requests/'.$swap->id.'/accept')
            ->assertSessionHas('success');
        $this->assertSame('Declined', $sibling->fresh()->status);
        $this->assertNotNull($swap->fresh()->held_until);

        // A third learner cannot take the held slot; the requester can.
        $fourth = $this->learner($school);
        $this->bookPackage($fourth, $school, '15:30')->assertSessionHasErrors('daily_time');
        $this->bookPackage($second, $school, '15:30')->assertSessionHas('success');
        $this->assertNull($swap->fresh()->held_until);
    }

    public function test_swap_accept_reverifies_conflict_and_24h_notice(): void
    {
        [$school, $first, $second, $swap] = $this->swapScenario();
        // Package already moved away: request is moot.
        $package = ClassPackage::where('user_id', $first->id)->firstOrFail();
        $package->update(['daily_time' => '18:00']);
        foreach ($package->appointments as $appt) {
            $appt->update(['starts_at' => $appt->starts_at->copy()->addHours(2),
                'ends_at' => $appt->ends_at->copy()->addHours(2)]);
        }
        $this->actingAs($first)
            ->post('/learn/schools/'.$school->id.'/packages/swap-requests/'.$swap->id.'/accept')
            ->assertSessionHasErrors('swap');
        $this->assertSame('Expired', $swap->fresh()->status);

        // Sessions within 24 hours do not move; request stays Pending.
        $school2 = $this->schoolWithInstructor();
        $target = $this->learner($school2);
        $requester = $this->learner($school2);
        $soon = ClassPackage::create([
            'user_id' => $target->id, 'driving_school_id' => $school2->id, 'days' => 14,
            'start_date' => now('Asia/Kathmandu')->addDay()->toDateString(),
            'daily_time' => '16:00', 'session_minutes' => 30,
            'price_paisa' => 0, 'status' => 'Active']);
        $instructor = $this->instructorOf($school2);
        $vehicle = LessonVehicle::where('driving_school_id', $school2->id)->firstOrFail();
        for ($i = 0; $i < 14; $i++) {
            $date = now('Asia/Kathmandu')->addDays(1 + $i)->toDateString();
            $start = \Carbon\Carbon::parse($date.' 16:00', 'Asia/Kathmandu')->utc();
            PackageAppointment::create(['class_package_id' => $soon->id,
                'appointment_date' => $date, 'starts_at' => $start,
                'ends_at' => $start->copy()->addMinutes(30),
                'instructor_id' => $instructor->id, 'lesson_vehicle_id' => $vehicle->id,
                'status' => 'Booked']);
        }
        // Force the first session inside 24 hours.
        $soon->appointments()->orderBy('starts_at')->first()
            ->update(['starts_at' => now()->addHours(2), 'ends_at' => now()->addHours(2)->addMinutes(30)]);
        $pending = PackageSwapRequest::create([
            'requester_id' => $requester->id, 'target_user_id' => $target->id,
            'driving_school_id' => $school2->id, 'class_package_id' => $soon->id,
            'days' => 14, 'start_date' => $this->startDate(),
            'daily_time' => '15:30', 'session_minutes' => 60, 'status' => 'Pending']);
        $this->actingAs($target)
            ->post('/learn/schools/'.$school2->id.'/packages/swap-requests/'.$pending->id.'/accept')
            ->assertSessionHasErrors('swap');
        $this->assertSame('Pending', $pending->fresh()->status);
    }

    public function test_effective_seats_and_vehicle_owner_pairing(): void
    {
        $school = $this->schoolWithInstructor();
        $school->update(['class_seats' => 5]);
        $instructor = $this->instructorOf($school);
        // Second vehicle belongs to the same instructor; a second
        // instructor has no vehicle. Only one pair can run.
        LessonVehicle::create(['driving_school_id' => $school->id,
            'instructor_id' => $instructor->id, 'name' => 'Second Alto',
            'registration' => 'Ba 3 Cha 1111', 'transmission' => 'Manual']);
        $instructor2 = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id,
            'user_id' => $instructor2->id, 'role' => 'Instructor']);
        $this->get('/learn/schools/'.$school->id)->assertOk()
            ->assertSee('1 seat per class');
        $first = $this->learner($school);
        $second = $this->learner($school);
        $this->bookPackage($first, $school)->assertSessionHas('success');
        $this->bookPackage($second, $school)->assertSessionHasErrors('daily_time');
        $appt = PackageAppointment::firstOrFail();
        $this->assertSame($instructor->id, $appt->instructor_id);
        $this->assertSame($instructor->id, $appt->vehicle->instructor_id);
    }

    public function test_admin_window_validation(): void
    {
        $school = $this->schoolWithInstructor();
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $url = route('admin.schools.update', $school);
        $base = ['name' => $school->name, 'status' => 'Approved'];
        // Non half-hour start.
        $this->actingAs($admin)->patch($url, $base + ['class_start_time' => '06:15'])
            ->assertSessionHasErrors('class_start_time');
        // Lone start after the default end.
        $this->patch($url, $base + ['class_start_time' => '20:00'])
            ->assertSessionHasErrors('class_end_time');
        // Break outside the window and overlapping breaks.
        $this->patch($url, $base + ['class_start_time' => '09:00', 'class_end_time' => '12:00',
            'class_breaks_text' => '08:00-08:30'])->assertSessionHasErrors('class_breaks_text');
        $this->patch($url, $base + ['class_start_time' => '09:00', 'class_end_time' => '12:00',
            'class_breaks_text' => "10:00-11:00\n10:30-11:30"])
            ->assertSessionHasErrors('class_breaks_text');
        $this->patch($url, $base + ['class_start_time' => '09:00', 'class_end_time' => '12:00',
            'class_breaks_text' => '10:00-10:30'])->assertSessionHasNoErrors();
    }

    public function test_free_package_label_max_start_and_impossible_date(): void
    {
        $school = $this->schoolWithInstructor(['package_14_price_paisa' => 0]);
        $this->get('/learn/schools/'.$school->id)->assertOk()->assertSee('Free');
        $learner = $this->learner($school);
        $this->bookPackage($learner, $school)->assertSessionHas('success');
        $this->assertSame(0, ClassPackage::firstOrFail()->price_paisa);

        $other = $this->learner($school);
        $this->actingAs($other)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => now('Asia/Kathmandu')->addYears(2)->toDateString(),
            'daily_time' => '11:00', 'session_minutes' => 60,
        ])->assertSessionHasErrors('start_date');
        $this->actingAs($other)->post('/learn/schools/'.$school->id.'/packages', [
            'days' => 14, 'start_date' => '2027-02-31',
            'daily_time' => '11:00', 'session_minutes' => 60,
        ])->assertSessionHasErrors('start_date');
        $this->get('/learn/schools/'.$school->id.'?package_start=2027-02-31')
            ->assertOk()->assertDontSee('value="2027-02-31"', false);
    }
}
