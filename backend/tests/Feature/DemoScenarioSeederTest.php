<?php

namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PrivateLessonRequest, SchoolMembership, User};
use Database\Seeders\DemoScenarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DemoScenarioSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_seeder_is_a_no_op(): void
    {
        config(['demo.scenarios_enabled' => false]);

        $this->seed(DemoScenarioSeeder::class);

        $this->assertDatabaseCount('driving_schools', 0);
        $this->assertDatabaseCount('driving_lessons', 0);
        $this->assertDatabaseCount('private_lesson_requests', 0);
        $this->assertSame(0, User::where('email', 'like', 'demo.scenario.%')->count());
    }

    public function test_scenarios_are_repeatable_and_visible(): void
    {
        config([
            'demo.scenarios_enabled' => true,
            'demo.scenarios_password' => 'ReviewerDemo1234',
        ]);

        $this->seed(DemoScenarioSeeder::class);
        $counts = [];
        foreach (['users', 'driving_schools', 'lesson_vehicles', 'driving_lessons', 'lesson_bookings', 'lesson_waitlist', 'private_lesson_requests'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $this->seed(DemoScenarioSeeder::class);
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }

        $this->assertSame(0, DrivingSchool::where('name', 'Kathmandu Driving Academy')->count());
        $school = DrivingSchool::where('name', 'ABC Driving and Pre-Test Center')->firstOrFail();
        $this->assertSame('Approved', $school->status);

        $available = DrivingLesson::where('scenario_key', 'available')->orderBy('id')->firstOrFail();
        $this->assertTrue($available->starts_at->isFuture());
        $this->assertFalse($available->bookings()->where('status', 'Booked')->exists());

        $full = DrivingLesson::where('scenario_key', 'full')->firstOrFail();
        $this->assertTrue($full->starts_at->isFuture());
        $this->assertTrue($full->bookings()->where('status', 'Booked')->exists());
        $waitlist = DB::table('lesson_waitlist')->where('driving_lesson_id', $full->id)->sole();
        $this->assertSame('Waiting', $waitlist->status);
        $this->assertNotNull($waitlist->queued_at);

        $proposal = PrivateLessonRequest::where('scenario_key', 'private')->firstOrFail();
        $this->assertTrue($proposal->starts_at->isFuture());
        $this->assertSame('PriceProposed', $proposal->status);
        $this->assertSame(1500, $proposal->proposed_price_npr);
        $this->assertTrue(Hash::check('ReviewerDemo1234', $proposal->learner->password));

        $this->assertSame('Academy reception', $available->meeting_point);
        $this->assertSame('Academy reception', $full->meeting_point);
        $this->assertSame('Academy reception', $proposal->meeting_point);
        // Sample courses on a Listed school are demo-only; a confirmed
        // partner school's courses are public (SampleSchoolData).
        DrivingSchool::where('status', 'Approved')->get()->each(fn ($s) => $this->makePartner($s));
        $this->get(route('learn.lessons'))->assertOk()->assertSee('Academy reception')
            ->assertDontSee('Available course — Academy reception')->assertDontSee('Full course');
        $waitlistLearner = User::findOrFail($waitlist->user_id);
        $this->actingAs($waitlistLearner)
            ->get(route('learn.lessons', ['availability' => 'booked']))
            ->assertOk()
            ->assertSee('Academy reception')->assertDontSee('Full course')
            ->assertSee('You are number 1 in the waitlist queue.');
        $this->actingAs($proposal->learner)
            ->get(route('learn.private-lessons'))
            ->assertOk()
            ->assertSee('Proposed price')
            ->assertSee('1,500');
    }

    public function test_rerun_restores_consumed_scenarios_and_rolls_dates_forward(): void
    {
        config(['demo.scenarios_enabled' => true, 'demo.scenarios_password' => null]);
        $this->seed(DemoScenarioSeeder::class);

        $available = DrivingLesson::where('scenario_key', 'available')->orderBy('id')->firstOrFail();
        $full = DrivingLesson::where('scenario_key', 'full')->firstOrFail();
        $proposal = PrivateLessonRequest::where('scenario_key', 'private')->firstOrFail();
        $reviewer = User::factory()->create(['is_active' => true]);

        // Consume every scenario and let every date lapse.
        LessonBooking::create([
            'driving_lesson_id' => $available->id,
            'active_lesson_id' => $available->id,
            'learner_id' => $reviewer->id,
            'status' => 'Booked',
        ]);
        LessonBooking::where('driving_lesson_id', $full->id)
            ->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
        DB::table('lesson_waitlist')->where('driving_lesson_id', $full->id)
            ->update(['status' => 'Offered', 'held_until' => now()->addHour()]);
        $acceptedLesson = DrivingLesson::create([
            'lesson_vehicle_id' => $proposal->lesson_vehicle_id,
            'starts_at' => $proposal->starts_at,
            'ends_at' => $proposal->endsAt(),
            'price_npr' => 1500,
            'meeting_point' => $proposal->meeting_point,
        ]);
        LessonBooking::create([
            'driving_lesson_id' => $acceptedLesson->id,
            'active_lesson_id' => $acceptedLesson->id,
            'learner_id' => $proposal->learner_id,
            'status' => 'Booked',
        ]);
        $proposal->update(['status' => 'Accepted', 'driving_lesson_id' => $acceptedLesson->id]);
        foreach ([$available, $full] as $i => $lesson) {
            $lesson->forceFill([
                'starts_at' => now()->subDays($i + 1),
                'ends_at' => now()->subDays($i + 1)->addHour(),
            ])->save();
        }
        $proposal->forceFill(['starts_at' => now()->subDay()])->save();

        $this->seed(DemoScenarioSeeder::class);

        // The consumed available slot is not freed by cancelling the
        // reviewer's booking; the next bookable slot is created instead.
        $this->assertTrue($available->fresh()->bookings()->where('status', 'Booked')
            ->where('learner_id', $reviewer->id)->exists());
        $next = DrivingLesson::where('scenario_key', 'available')->where('id', '!=', $available->id)
            ->where('cancelled', false)->firstOrFail();
        $this->assertTrue($next->starts_at->gt(now()->addHours(48)));
        $this->assertFalse($next->bookings()->where('status', 'Booked')->exists());
        $this->assertSame('Academy reception', $next->meeting_point);
        $this->assertTrue($full->fresh()->starts_at->gt(now()->addHours(48)));
        $this->assertTrue($full->fresh()->bookings()->where('status', 'Booked')->exists());
        $this->assertSame('Waiting', DB::table('lesson_waitlist')->where('driving_lesson_id', $full->id)->sole()->status);
        $this->assertTrue($proposal->fresh()->starts_at->gt(now()->addHours(48)));
        $this->assertSame('PriceProposed', $proposal->fresh()->status);
        $this->assertNull($proposal->fresh()->driving_lesson_id);
        $this->assertTrue($acceptedLesson->fresh()->cancelled);
    }

    public function test_guest_full_course_sign_in_says_join_the_waitlist(): void
    {
        config(['demo.scenarios_enabled' => true, 'demo.scenarios_password' => null]);
        $this->seed(DemoScenarioSeeder::class);
        DrivingSchool::where('status', 'Approved')->get()->each(fn ($s) => $this->makePartner($s));

        $this->get(route('learn.lessons', ['availability' => 'booked']))
            ->assertOk()
            ->assertSee('Academy reception')->assertDontSee('Full course')
            ->assertSee('Sign in to join the waitlist')
            ->assertDontSee('Sign in to book this course');
        $this->get(route('learn.lessons'))
            ->assertOk()
            ->assertSee('Sign in to book this course')
            ->assertDontSee('Sign in to join the waitlist');
    }

    public function test_cancelling_demo_booking_offers_seat_to_waitlisted_learner_for_24_hours(): void
    {
        config(['demo.scenarios_enabled' => true, 'demo.scenarios_password' => null]);
        $this->seed(DemoScenarioSeeder::class);

        $full = DrivingLesson::where('scenario_key', 'full')->firstOrFail();
        $booking = $full->bookings()->where('status', 'Booked')->firstOrFail();
        $waitlist = DB::table('lesson_waitlist')->where('driving_lesson_id', $full->id)->sole();
        $this->assertSame('Waiting', $waitlist->status);

        $this->actingAs($booking->learner)
            ->delete(route('learn.lessons.cancel', $booking->id))
            ->assertRedirect();

        $this->assertSame('Cancelled', $booking->fresh()->status);
        $offer = DB::table('lesson_waitlist')->where('id', $waitlist->id)->sole();
        $this->assertSame('Offered', $offer->status);
        $heldUntil = Carbon::parse($offer->held_until);
        $this->assertTrue($heldUntil->between(now()->addHours(23), now()->addHours(25)),
            'Waitlist offer should hold the seat for about 24 hours, held until '.$heldUntil);
        $this->assertDatabaseHas('school_notifications', [
            'user_id' => $waitlist->user_id,
        ]);
        $message = DB::table('school_notifications')->where('user_id', $waitlist->user_id)->value('message');
        $this->assertStringContainsString('A lesson on your waitlist is available.', (string) $message);
    }

    public function test_schools_without_instructors_get_staff_and_cars(): void
    {
        config(['demo.scenarios_enabled' => true]);
        $empty = DrivingSchool::create(['name' => 'Manandhar Driving Center', 'status' => 'Approved']);
        $staffed = DrivingSchool::create(['name' => 'Kantipur Driving Centre', 'status' => 'Approved']);
        $own = User::create(['name' => 'Gita Basnet', 'email' => 'gita.basnet@example.com',
            'password' => Hash::make('password123'), 'role' => 'User', 'is_active' => true, 'profileImage' => '']);
        SchoolMembership::create(['driving_school_id' => $staffed->id, 'user_id' => $own->id,
            'role' => 'Instructor', 'enrollment_status' => 'Active']);

        $this->seed(DemoScenarioSeeder::class);
        $this->seed(DemoScenarioSeeder::class);

        // Empty school gains two instructors with a car each, shown on
        // the request-session page and the school page.
        $this->assertSame(2, User::whereIn('email', ['bikash.shrestha@manandhar-driving.example.test', 'anjana.poudel@manandhar-driving.example.test'])->count());
        $this->assertSame(2, LessonVehicle::where('driving_school_id', $empty->id)->whereIn('name', ['Hyundai Grand i10', 'Tata Tiago'])->count());
        $this->makePartner($empty);
        $this->get(route('learn.private-lessons', ['school' => $empty->id]))->assertOk()
            ->assertSee('Bikash Shrestha')->assertSee('Anjana Poudel')
            ->assertSee('Hyundai Grand i10')->assertSee('Tata Tiago')
            ->assertDontSee('No instructors at Manandhar Driving Center yet');
        $this->get('/learn/schools/'.$empty->id)->assertOk()
            ->assertSee('Bikash Shrestha')->assertSee('Hyundai Grand i10');

        // A school with its own instructor is left alone.
        $this->assertSame(1, SchoolMembership::where('driving_school_id', $staffed->id)->where('role', 'Instructor')->count());
        $this->assertSame(0, LessonVehicle::where('driving_school_id', $staffed->id)->count());
    }

    public function test_schools_without_a_photo_get_one_and_keep_it(): void
    {
        config(['demo.scenarios_enabled' => true]);
        $schools = collect([
            'Kantipur Driving Centre', 'Himalayan Motor Driving School',
            'Manandhar Driving Center', 'Valley Top Motor Driving Centre',
            'Budhathoki Driving School',
        ])->map(fn ($name) => DrivingSchool::create(['name' => $name, 'status' => 'Approved']));

        $this->seed(DemoScenarioSeeder::class);
        $this->seed(DemoScenarioSeeder::class);

        foreach ($schools as $school) {
            $school->refresh();
            $this->assertNotNull($school->logoUrl(), $school->name.' should have a photo');
            // Seeding twice must not stack copies or replace the photo.
            $this->assertSame(1, $school->getMedia(\App\Support\SchoolMedia::LOGO_COLLECTION)->count());
        }
        // Distinct photo per school.
        $this->assertSame(5, $schools->map(fn ($s) => $s->getFirstMedia(\App\Support\SchoolMedia::LOGO_COLLECTION)->file_name)->unique()->count());

        // Cards show the photo (not the fallback icon) and the page
        // says plainly that details and bookings are not real. The
        // rendered file may be the original .jpg or a generated
        // conversion (WebP where GD supports it, e.g. CI), so match
        // the photo name with any image extension.
        $content = $this->get(route('learn.schools'))->assertOk()
            ->assertSee('Real school details. Practice bookings are simulated and no real seat is reserved.')
            ->getContent();
        $this->assertMatchesRegularExpression('/kantipur[^"\' ]*\.(?:jpg|jpeg|png|webp)/', $content);
        $this->assertMatchesRegularExpression('/budhathoki[^"\' ]*\.(?:jpg|jpeg|png|webp)/', $content);
    }

    public function test_schools_get_locations_and_gallery_photos(): void
    {
        config(['demo.scenarios_enabled' => true]);
        $himalayan = DrivingSchool::create(['name' => 'Himalayan Motor Driving School', 'status' => 'Approved', 'address' => 'Koteshwor, Kathmandu', 'phone' => '01-4476897', 'package_14_price_paisa' => 800000, 'package_30_price_paisa' => 1500000]);
        $own = DrivingSchool::create(['name' => 'Kantipur Driving Centre', 'status' => 'Approved', 'address' => 'Putalisadak, Kathmandu', 'latitude' => 27.7, 'longitude' => 85.32]);

        $this->seed(DemoScenarioSeeder::class);
        $this->seed(DemoScenarioSeeder::class);

        // Location filled from the address area; own coordinates kept.
        $this->assertEqualsWithDelta(27.6779, (float) $himalayan->refresh()->latitude, 0.0001);
        $this->assertEqualsWithDelta(85.3496, (float) $himalayan->longitude, 0.0001);
        $this->assertEqualsWithDelta(27.7, (float) $own->refresh()->latitude, 0.0001);
        // Three gallery photos each, seeding twice does not stack.
        foreach ([$himalayan, $own] as $school) {
            $this->assertSame(3, $school->getMedia(\App\Support\SchoolMedia::GALLERY_COLLECTION)->count(), $school->name);
        }
        // Dialog: address once, call icon beside the number, no
        // Contact/View-other-schools buttons, no location warning.
        $content = $this->get(route('learn.schools'))->assertOk()->getContent();
        $dialog = substr($content, strpos($content, 'id="school-'.$himalayan->id.'"'));
        $dialog = substr($dialog, 0, strpos($dialog, '</dialog>'));
        $this->assertSame(1, substr_count($dialog, 'Koteshwor, Kathmandu'));
        $this->assertStringContainsString('school-call', $dialog);
        $this->assertStringContainsString('directory-close', $dialog);
        $this->assertStringNotContainsString('View other schools', $dialog);
        $this->assertStringNotContainsString('Location not added yet', $dialog);
        $this->assertStringNotContainsString('>Contact<', $dialog);
        // Name sits above the picture in the left column.
        $this->assertLessThan(strpos($dialog, 'school-carousel'), strpos($dialog, 'Himalayan Motor Driving School'));
        // Detail page: Rs price, no redundant labels. Prices are
        // public only for a confirmed partner school.
        $this->makePartner($himalayan);
        $this->get(route('learn.schools.show', $himalayan->id))->assertOk()
            ->assertSee('Rs 8,000')->assertDontSee('View other schools')
            ->assertDontSee('Location not added yet');
    }
}
