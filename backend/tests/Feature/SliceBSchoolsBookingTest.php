<?php

namespace Tests\Feature;

use App\Models\{ClassPackage, DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PrivateLessonRequest, SchoolMembership, User};
use Database\Seeders\DemoScenarioSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Slice B: partner vs listed on the mobile API + admin list, source
// URLs for the 22 regional seeded schools, and booking-concurrency
// invariants. Row locks do not exist on SQLite, so the lock-order
// fixes are pinned by source order (user row before school/lesson
// row) and every invariant is also exercised sequentially: the
// second, racing request must be rejected and leave exactly one
// winner. True parallel verification needs PostgreSQL (staging/CI).
class SliceBSchoolsBookingTest extends TestCase
{
    use RefreshDatabase;

    private function school(array $extra = []): DrivingSchool
    {
        return DrivingSchool::create(array_merge([
            'name' => 'Listed Academy', 'address' => 'Baneshwor, Kathmandu',
            'phone' => '01-1234567', 'status' => 'Approved', 'booking_mode' => 'practice',
            'source_name' => 'Example directory', 'source_url' => 'https://example.com/school',
            'last_verified_at' => now()->subDays(5),
            'package_14_price_paisa' => 1000000, 'package_30_price_paisa' => 1800000,
        ], $extra));
    }

    private function offering(DrivingSchool $school, $startsAt = null): array
    {
        $teacher = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $teacher->id, 'role' => 'Instructor']);
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Training car', 'registration' => 'REG-'.$teacher->id, 'transmission' => 'Manual']);
        $start = $startsAt ?? now()->addDays(2);
        $slot = DrivingLesson::create(['lesson_vehicle_id' => $car->id, 'starts_at' => $start,
            'ends_at' => $start->copy()->addHour(), 'price_npr' => 1500, 'meeting_point' => 'Reception']);
        return [$teacher, $car, $slot];
    }

    public function test_api_schools_carry_partner_listed_and_source_fields(): void
    {
        $listed = $this->school();
        $partner = $this->school(['name' => 'Partner Academy',
            'source_url' => 'javascript:alert(1)', 'last_verified_at' => now()->subDays(400)]);
        // Real claimed owner: a factory @example.* address is a test
        // account and must not make a partner (PartnerListedTruthTest).
        $owner = User::factory()->create(['is_active' => true, 'is_demo' => false,
            'name' => 'Partner Academy Owner', 'email' => 'owner@partner-academy.com.np']);
        SchoolMembership::create(['driving_school_id' => $partner->id, 'user_id' => $owner->id, 'role' => 'Owner']);
        // A demo owner must not flip a listing to partner on the API either.
        $demo = User::factory()->create(['is_active' => true, 'is_demo' => true]);
        SchoolMembership::create(['driving_school_id' => $listed->id, 'user_id' => $demo->id, 'role' => 'Manager']);

        $rows = collect($this->getJson('/api/learner/schools')->assertOk()
            ->json('data.schools'))->keyBy('id');
        $this->assertSame('listed', $rows[$listed->id]['listing_type']);
        $this->assertFalse($rows[$listed->id]['is_partner']);
        $this->assertSame('verified', $rows[$listed->id]['verification_state']);
        $this->assertSame('https://example.com/school', $rows[$listed->id]['source_url']);
        $this->assertNotNull($rows[$listed->id]['last_verified_at']);
        $this->assertNotNull($rows[$listed->id]['next_reverification_due']);
        $this->assertSame('partner', $rows[$partner->id]['listing_type']);
        $this->assertTrue($rows[$partner->id]['is_partner']);
        $this->assertSame('stale', $rows[$partner->id]['verification_state']);
        // A non-http(s) source URL is never serialized as a link.
        $this->assertNull($rows[$partner->id]['source_url']);

        $this->getJson('/api/learner/schools-compare?ids[]='.$listed->id.'&ids[]='.$partner->id)
            ->assertOk()
            ->assertJsonPath('data.schools.0.listing_type', 'listed')
            ->assertJsonPath('data.schools.1.listing_type', 'partner');
        $this->getJson('/api/learner/schools/'.$listed->id)->assertOk()
            ->assertJsonPath('data.school.listing_type', 'listed')
            ->assertJsonPath('data.school.source_url', 'https://example.com/school');
    }

    public function test_admin_school_list_shows_listing_label(): void
    {
        $listed = $this->school();
        $partner = $this->school(['name' => 'Partner Academy']);
        $owner = User::factory()->create(['is_active' => true, 'is_demo' => false,
            'name' => 'Partner Academy Manager', 'email' => 'manager@partner-academy.com.np']);
        SchoolMembership::create(['driving_school_id' => $partner->id, 'user_id' => $owner->id, 'role' => 'Manager']);
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);

        $this->actingAs($admin)->get('/admin/schools')->assertOk()
            ->assertSee('Listed school')
            ->assertSee('Partner school');
    }

    public function test_seeded_regional_schools_all_have_source_urls(): void
    {
        config(['demo.scenarios_enabled' => true, 'demo.scenarios_password' => 'ReviewerDemo1234']);
        // Media conversions run on the queue; faking it keeps this
        // test about source provenance, not image processing.
        \Illuminate\Support\Facades\Queue::fake();
        // A pre-existing regional row still on the Dec 23 seeded check
        // (source name, no URL) must gain the URL + Dec 25 pairing.
        DrivingSchool::create(['name' => 'ABC Driving and Pre-Test Center',
            'address' => 'Mahendra Pul Road, Pokhara', 'phone' => '9846040789',
            'status' => 'Approved', 'booking_mode' => 'practice',
            'source_name' => 'Public listing, Mahendra Pul Rd, Pokhara',
            'last_verified_at' => '2026-12-23']);
        // An admin-set source URL is never overwritten by the seeder.
        DrivingSchool::create(['name' => 'Dahal Driving School',
            'address' => 'Bhim Kali Patan Marga, Bagar, Pokhara', 'phone' => '9846028442',
            'status' => 'Approved', 'booking_mode' => 'practice',
            'source_name' => 'Admin source', 'source_url' => 'https://example.org/admin',
            'last_verified_at' => '2026-12-24']);

        $this->seed(DemoScenarioSeeder::class);

        $regional = ['ABC Driving and Pre-Test Center', 'Dahal Driving School',
            'Ayush Piyush Motor Driving Centre', 'New Chitwan Driving Center',
            'Mayalu Driving Training Center', 'Dharan Smart Driving School',
            'MW Driving Institute', 'Makawanpur Driving Institute',
            'Janakpur Driving Center', 'Dahal Driving and Training Center',
            'Gayashwor Driving Center', 'Khoku Chhintang Driving School',
            'Falgunanda Driving Training Center', 'Karnali Motor Driving Center',
            'Buddha Driving Center', 'Best Driving Center',
            'Buda Mahakal Driving School', 'Suzuki Driving School',
            'Khwopa Motor Driving Training Center', 'Shree Kanyadevi Driving Trail Centre',
            'Galkot Driving School', 'Gadtoula Motor Driving School'];
        $this->assertCount(22, $regional);
        foreach ($regional as $name) {
            $school = DrivingSchool::where('name', $name)->firstOrFail();
            $this->assertNotEmpty($school->source_url, "$name has no source URL");
            $this->assertContains(strtolower(parse_url($school->source_url, PHP_URL_SCHEME) ?? ''),
                ['http', 'https'], "$name source URL is not http(s)");
            $this->assertNotEmpty($school->source_name, "$name has no source name");
            $this->assertNotNull($school->last_verified_at, "$name has no verified date");
        }
        $abc = DrivingSchool::where('name', 'ABC Driving and Pre-Test Center')->firstOrFail();
        $this->assertSame('https://www.nearif.com/business/abc-driving-and-pre-test-center-pvt-ltd', $abc->source_url);
        $this->assertSame('2026-12-25', $abc->last_verified_at->toDateString());
        $dahal = DrivingSchool::where('name', 'Dahal Driving School')->firstOrFail();
        $this->assertSame('https://example.org/admin', $dahal->source_url);
        $this->assertSame('Admin source', $dahal->source_name);
    }

    public function test_second_learner_cannot_take_a_booked_lesson_and_retry_is_idempotent(): void
    {
        $school = $this->school();
        [, , $slot] = $this->offering($school);
        $first = User::factory()->create(['is_active' => true]);
        $second = User::factory()->create(['is_active' => true]);

        $this->actingAs($first)->post(route('learn.lessons.book', $slot))->assertSessionHasNoErrors();
        // Double-click / retry by the winner: same booking, no duplicate.
        $this->actingAs($first)->post(route('learn.lessons.book', $slot))
            ->assertSessionHas('success', 'You already have this booking.');
        // The racing loser is turned away; exactly one booking stands.
        $this->actingAs($second)->post(route('learn.lessons.book', $slot))
            ->assertSessionHasErrors('lesson');
        $this->assertSame(1, LessonBooking::where('status', 'Booked')->count());
        $this->assertSame($first->id, LessonBooking::firstOrFail()->learner_id);

        // The unique active_lesson_id claim is the race-proof backstop
        // even if two transactions both passed the availability check.
        $this->expectException(QueryException::class);
        LessonBooking::create(['driving_lesson_id' => $slot->id, 'active_lesson_id' => $slot->id,
            'learner_id' => $second->id, 'status' => 'Booked']);
    }

    public function test_reschedule_onto_a_booked_lesson_keeps_the_original_booking(): void
    {
        $school = $this->school();
        [, , $slot] = $this->offering($school);
        [, , $taken] = $this->offering($school, now()->addDays(3));
        $learner = User::factory()->create(['is_active' => true]);
        $other = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->post(route('learn.lessons.book', $slot))->assertSessionHasNoErrors();
        $this->actingAs($other)->post(route('learn.lessons.book', $taken))->assertSessionHasNoErrors();
        $booking = LessonBooking::where('learner_id', $learner->id)->firstOrFail();

        $this->actingAs($learner)->post(route('learn.lessons.reschedule.save', $booking),
            ['lesson_id' => $taken->id])->assertSessionHasErrors('lesson_id');
        $this->assertSame($slot->id, $booking->fresh()->driving_lesson_id);
        $this->assertSame(2, LessonBooking::where('status', 'Booked')->count());
    }

    public function test_package_capacity_and_cross_school_learner_overlap(): void
    {
        $a = $this->school(['name' => 'Package A']);
        $this->offering($a);
        $b = $this->school(['name' => 'Package B']);
        $this->offering($b);
        $learner = User::factory()->create(['is_active' => true]);
        foreach ([$a, $b] as $school) {
            SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $learner->id,
                'role' => 'Student', 'enrollment_status' => 'Active']);
        }
        $payload = ['days' => 14, 'start_date' => now('Asia/Kathmandu')->addDays(3)->toDateString(),
            'daily_time' => '09:00', 'session_minutes' => 60];

        $this->actingAs($learner)->post('/learn/schools/'.$a->id.'/packages', $payload)
            ->assertSessionHas('success');
        // Same learner, same daily time, different school: the school
        // lock alone cannot serialize this — the learner lock does.
        $this->actingAs($learner)->post('/learn/schools/'.$b->id.'/packages', $payload)
            ->assertSessionHasErrors('daily_time');
        // A second learner at the full school is also turned away.
        $second = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $a->id, 'user_id' => $second->id,
            'role' => 'Student', 'enrollment_status' => 'Active']);
        $this->actingAs($second)->post('/learn/schools/'.$a->id.'/packages', $payload)
            ->assertSessionHasErrors('daily_time');
        $this->assertSame(1, ClassPackage::count());
    }

    public function test_private_accept_rechecks_overlap_and_creates_nothing_on_conflict(): void
    {
        $school = $this->school();
        [$teacher, $car, $slot] = $this->offering($school);
        $learner = User::factory()->create(['is_active' => true]);
        // The learner books the overlapping published lesson first…
        $this->actingAs($learner)->post(route('learn.lessons.book', $slot))->assertSessionHasNoErrors();
        // …then tries to accept a private proposal for the same time.
        $request = PrivateLessonRequest::create([
            'learner_id' => $learner->id, 'driving_school_id' => $school->id,
            'instructor_id' => $teacher->id, 'lesson_vehicle_id' => $car->id,
            'starts_at' => $slot->starts_at, 'duration_minutes' => 60,
            'meeting_point' => 'Reception', 'status' => 'PriceProposed',
            'proposed_price_npr' => 1500, 'booking_mode' => 'practice',
        ]);
        $lessonsBefore = DrivingLesson::count();
        $this->actingAs($learner)->post(route('learn.private-lessons.accept-price', $request))
            ->assertSessionHasErrors();
        $this->assertSame('PriceProposed', $request->fresh()->status);
        $this->assertSame($lessonsBefore, DrivingLesson::count());
        $this->assertSame(1, LessonBooking::where('status', 'Booked')->count());
    }

    public function test_waitlist_join_is_idempotent(): void
    {
        $school = $this->school();
        [, , $slot] = $this->offering($school);
        $winner = User::factory()->create(['is_active' => true]);
        $waiter = User::factory()->create(['is_active' => true]);
        $this->actingAs($winner)->post(route('learn.lessons.book', $slot))->assertSessionHasNoErrors();
        $this->actingAs($waiter)->post(route('learn.lessons.waitlist', $slot), ['action' => 'join'])
            ->assertSessionHasNoErrors();
        $this->actingAs($waiter)->post(route('learn.lessons.waitlist', $slot), ['action' => 'join'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('lesson_waitlist')->where('user_id', $waiter->id)->count());
    }

    public function test_booking_paths_lock_the_user_row_before_school_or_lesson(): void
    {
        // SQLite has no row locks, so pin the lock order in source:
        // every booking path takes the user row(s) first, then the
        // school/lesson row. Reversing any pair reopens a deadlock
        // (or, for packages/private-accept, a learner-overlap race).
        $checks = [
            // file => [must-come-first needle, must-come-after needle]
            'Http/Controllers/Learner/SchoolMapController.php' => [
                'User::whereKey($user->id)->lockForUpdate()',
                '$school = DrivingSchool::whereKey($school)->where(\'status\', \'Approved\')'],
            'Http/Controllers/School/PartnerController.php' => [
                "if(\$action==='join') User::whereKey(\$r->user()->id)->lockForUpdate()",
                '$schoolModel=DrivingSchool::whereKey($school)->lockForUpdate()'],
            'Http/Controllers/Learner/BookingToolsController.php' => [
                'User::whereKey($r->user()->id)->lockForUpdate()',
                '$slot=DrivingLesson::whereKey($lesson)->lockForUpdate()'],
        ];
        foreach ($checks as $file => [$first, $after]) {
            $source = file_get_contents(app_path($file));
            if (str_contains($file, 'SchoolMapController')) {
                $source = substr($source, strpos($source, 'function bookPackage'));
            }
            $this->assertNotFalse(strpos($source, $first), "$file: user lock missing");
            $this->assertLessThan(strpos($source, $after), strpos($source, $first),
                "$file: user row must be locked before the school/lesson row");
        }
        $private = file_get_contents(app_path('Http/Controllers/Learner/PrivateLessonController.php'));
        // acceptPrice locks learner+instructor before the request row.
        $accept = substr($private, strpos($private, 'function acceptPrice'));
        $this->assertLessThan(
            strpos($accept, 'PrivateLessonRequest::where(\'learner_id\', $request->user()->id)->lockForUpdate()'),
            strpos($accept, 'User::whereIn(\'id\', [$peek->learner_id, $peek->instructor_id])'),
            'acceptPrice must lock both user rows before the request row');
    }
}
