<?php
namespace Tests\Feature;
use App\Models\{DemoSession,DrivingLesson,DrivingSchool,LessonBooking,LessonVehicle,SchoolMembership,User};
use App\Services\{AiUsage,AiUsageLimitException};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DemoPlanTest extends TestCase {
    use RefreshDatabase;
    private function listedSchool(): DrivingSchool {
        $school = DrivingSchool::create(['name'=>'Real Listed School','address'=>'Chabahil, Kathmandu','phone'=>'01-1234567','status'=>'Approved','booking_mode'=>'practice','package_14_price_paisa'=>800000,'package_30_price_paisa'=>1500000,'source_name'=>'Directory','source_url'=>'https://example.com/school']);
        $instructor = User::factory()->create(['name'=>'Sample Instructor Name','is_active'=>true]);
        SchoolMembership::create(['driving_school_id'=>$school->id,'user_id'=>$instructor->id,'role'=>'Instructor']);
        $vehicle = LessonVehicle::create(['driving_school_id'=>$school->id,'instructor_id'=>$instructor->id,'name'=>'Sample Car Name','registration'=>'BA1PA1111','transmission'=>'Manual']);
        DrivingLesson::create(['lesson_vehicle_id'=>$vehicle->id,'starts_at'=>now()->addDays(3),'ends_at'=>now()->addDays(3)->addHour(),'price_npr'=>1000,'meeting_point'=>'Chabahil','cancelled'=>false]);
        return $school;
    }
    private function enterDemo(string $role='learner') {
        $response = $this->post(route('learn.demo-login.role',$role));
        $this->withCookie('demo_session',$response->getCookie('demo_session')->getValue());
        return $response;
    }
    public function test_role_chooser_cards_and_home_footer_link(): void {
        $this->listedSchool();
        $this->get(route('learn.demo'))->assertOk()
            ->assertSee('Learner')->assertSee('Premium learner')->assertSee('School owner')
            ->assertSee('Instructor')->assertSee('Read-only Admin')->assertSee('Try this:');
        $this->get(route('learn.home'))->assertOk()->assertSee('Project demo');
    }
    public function test_demo_logins_visible_in_nav_and_on_home_for_guests_and_signed_in_users(): void {
        $demoUrl = route('learn.demo').'#demo-roles';
        // Guest: highlighted nav link plus a visible home strip, footer kept.
        $this->get(route('learn.home'))->assertOk()
            ->assertSee('demo-nav-link', false)->assertSee('Demo logins')
            ->assertSee('demo-home-strip', false)
            ->assertSee('Try the demo, no sign-up needed')
            ->assertSee('Choose a demo role')
            ->assertSee($demoUrl, false)
            ->assertSee('Project demo');
        // Signed-in (non-demo) user still sees the nav demo link
        // (home itself redirects signed-in users to their account).
        $this->actingAs(User::factory()->create())
            ->get(route('learn.library.home'))->assertOk()
            ->assertSee('demo-nav-link', false)->assertSee('Demo logins')
            ->assertSee($demoUrl, false);
        // Role cards are at the top of /learn/demo, before the walkthrough.
        $content = $this->get(route('learn.demo'))->assertOk()
            ->assertSee('id="demo-roles"', false)
            ->assertSeeInOrder(['Try Learner', 'Try Premium learner', 'Try School owner', 'Try Instructor', 'Try Read-only Admin'])
            ->getContent();
        $this->assertLessThan(strpos($content, 'A short walkthrough'), strpos($content, 'Choose a demo role'));
        foreach (['learner', 'premium', 'owner', 'instructor', 'admin'] as $role) {
            $this->assertStringContainsString(route('learn.demo-login.role', $role), $content);
        }
    }
    public function test_five_roles_share_one_private_copy_and_booking_is_visible_to_owner_and_instructor(): void {
        $this->listedSchool();
        $this->enterDemo('learner')->assertRedirect(route('learn.account'));
        $session = DemoSession::sole();
        $this->assertSame(5,$session->users()->count());
        $learner = $session->userForRole('learner');
        $booking = LessonBooking::where('learner_id',$learner->id)->sole();
        $this->get(route('learn.lessons'))->assertOk()->assertSee('demo-bar',false);
        $this->post(route('learn.demo.switch','owner'))->assertRedirect();
        $this->assertSame($session->id,auth()->user()->demo_session_id);
        $this->get(route('learn.school.dashboard',['school_id'=>$session->school_id]))->assertOk();
        $this->post(route('learn.demo.switch','instructor'))->assertRedirect(route('learn.instructor.lessons'));
        $this->get(route('learn.instructor.lessons'))->assertOk();
        $this->assertDatabaseHas('lesson_bookings',['id'=>$booking->id,'status'=>'Booked']);
        // Public listing unchanged by demo graph.
        $this->assertSame(1,DrivingSchool::publicListing()->count());
    }
    public function test_second_visitor_cannot_see_first_clone_and_sample_hidden_publicly(): void {
        $school = $this->listedSchool();
        // Public: sourced only, no sample staff/car/price/label.
        $this->get(route('learn.schools.show',$school->id))->assertOk()
            ->assertSee('Real Listed School')->assertDontSee('Sample Instructor Name')
            ->assertDontSee('Sample Car Name')->assertDontSee('Sample data, not provided by this school');
        $this->getJson('/api/learner/schools/'.$school->id)->assertOk()
            ->assertJsonPath('data.school.sample_data',true)
            ->assertJsonPath('data.school.sample_data_visible',false)
            ->assertJsonPath('data.school.package_14_price_paisa',null)
            ->assertJsonCount(0,'data.instructors');
        $this->enterDemo('learner');
        $first = DemoSession::sole();
        // Demo sees labelled sample data.
        $this->get(route('learn.schools.show',$school->id))->assertOk()
            ->assertSee('Sample data, not provided by this school')->assertSee('Sample Instructor Name');
        // Fresh visitor (no cookie) gets a different clone; first clone 404s.
        $this->withCookie('demo_session','');
        $this->post(route('learn.logout'))->assertRedirect(); $this->assertGuest();
        $this->get(route('learn.schools.show',$first->school_id))->assertNotFound();
        $this->enterDemo('learner');
        $this->assertSame(2,DemoSession::count());
        $this->get(route('learn.schools.show',$first->school_id))->assertNotFound();
    }
    public function test_reset_keeps_expiry_and_exit_deletes_copy(): void {
        $this->listedSchool();
        $this->enterDemo('learner');
        $session = DemoSession::sole(); $expiry = $session->expires_at;
        $this->post(route('learn.demo.reset'))->assertRedirect();
        $this->assertTrue(DemoSession::sole()->expires_at->equalTo($expiry));
        $this->post(route('learn.demo.exit'))->assertRedirect(route('learn.demo'));
        $this->assertSame(0,DemoSession::count());
        $this->assertSame(0,User::where('is_demo',true)->count());
        $this->assertSame(1,DrivingSchool::count());
    }
    public function test_expired_demo_pruned_after_24_hours(): void {
        $this->listedSchool();
        $this->enterDemo('learner');
        DemoSession::query()->update(['expires_at'=>now()->subMinute()]);
        $this->artisan('demo:prune-expired')->assertSuccessful();
        $this->assertSame(0,DemoSession::count());
        $this->assertSame(0,User::where('is_demo',true)->count());
    }
    public function test_demo_ai_caps_per_session_and_all_demos(): void {
        $this->listedSchool();
        $this->enterDemo('premium');
        $premium = auth()->user();
        config(['demo.ai_per_session_daily'=>2,'demo.ai_all_demos_daily'=>3]);
        $usage = app(AiUsage::class);
        $usage->begin('learner_chat',$premium->id,'gemini','test');
        $usage->begin('learner_chat',$premium->id,'gemini','test');
        try { $usage->begin('learner_chat',$premium->id,'gemini','test'); $this->fail('per-session cap not enforced'); }
        catch (AiUsageLimitException $e) { $this->assertStringContainsString('demo AI limit for this visit',$e->getMessage()); }
        // Another demo session hits the all-demos cap (blocked rows do not count).
        $otherSession = DemoSession::create(['token_hash'=>hash('sha256','other'),'expires_at'=>now()->addDay()]);
        $other = User::factory()->create(['is_demo'=>true,'demo_session_id'=>$otherSession->id,'role'=>'PremiumUser']);
        $usage->begin('learner_chat',$other->id,'gemini','test');
        try { $usage->begin('learner_chat',$other->id,'gemini','test'); $this->fail('all-demos cap not enforced'); }
        catch (AiUsageLimitException $e) { $this->assertStringContainsString('demo AI limit for today',$e->getMessage()); }
    }
    public function test_course_edit_cannot_overlap_instructor_or_vehicle(): void {
        $school = $this->listedSchool();
        $vehicle = LessonVehicle::sole();
        $first = DrivingLesson::sole();
        $second = DrivingLesson::create(['lesson_vehicle_id'=>$vehicle->id,'starts_at'=>now()->addDays(4),'ends_at'=>now()->addDays(4)->addHour(),'price_npr'=>1000,'meeting_point'=>'Chabahil','cancelled'=>false]);
        try {
            $second->update(['starts_at'=>$first->starts_at->copy()->addMinutes(30),'ends_at'=>$first->ends_at->copy()->addMinutes(30)]);
            $this->fail('overlap edit not rejected');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('starts_at',$e->errors());
        }
        $this->assertTrue($second->fresh()->starts_at->equalTo(now()->addDays(4)->startOfSecond()) || $second->fresh()->starts_at->diffInMinutes(now()->addDays(4)) < 1);
    }
    public function test_demo_admin_dashboard_users_and_search_show_only_visitor_copy(): void {
        $this->listedSchool();
        $real = User::factory()->create(['name'=>'Real Secret Learner','email'=>'real.secret@example.org','is_active'=>true]);
        \App\Models\PremiumPayment::create(['id'=>(string) \Illuminate\Support\Str::uuid(),'user_id'=>$real->id,'gateway'=>'khalti','live'=>true,'amount_paisa'=>50000,'access_days'=>0,'status'=>'Paid','paid_at'=>now()]);
        \App\Models\Question::create(['question'=>'What does a red light mean?','option1'=>'Stop','option2'=>'Rush','option3'=>'Ignore','option4'=>'Speed','correctOption'=>'A','explanation'=>'Wait.','status'=>'Published','category'=>'General','difficulty'=>'Easy']);
        // Another visitor's copy must not leak into this one either.
        $otherSession = DemoSession::create(['token_hash'=>hash('sha256','other-visitor'),'expires_at'=>now()->addDay()]);
        User::factory()->create(['is_demo'=>true,'demo_session_id'=>$otherSession->id,'role'=>'Admin']);

        $this->enterDemo('admin')->assertRedirect(route('adminDashboard'));
        $this->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('users', fn ($u) => $u['total'] === 5 && $u['demo'] === 5)
            ->assertViewHas('operations', fn ($o) => $o['schools'] === 1 && $o['lesson_bookings'] === 2 && $o['premium_payments'] === 0)
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 0 && $r['simulated_paisa'] === 0)
            ->assertViewHas('signupCounts', fn ($c) => $c->last() === 5)
            ->assertViewHas('performance', fn ($perf) => $perf['attempts'] > 0 && $perf['active_learners'] === 2)
            ->assertViewHas('recentActivity', fn ($a) => $a->isEmpty())
            ->assertViewHas('chatFailures', fn ($a) => $a->isEmpty())
            ->assertViewHas('reviewWorkload', fn ($w) => $w->pending === 0)
            ->assertViewHas('contentReadiness', fn ($v) => $v === null)
            ->assertViewHas('systemHealth', fn ($v) => $v === null)
            ->assertDontSee('Real Secret Learner')->assertDontSee('real.secret@example.org');
        $this->get(route('adminAnalytics'))->assertOk()
            ->assertViewHas('users', fn ($u) => $u['total'] === 5)
            ->assertDontSee('Real Secret Learner');

        $this->get(route('allUser'))->assertOk()
            ->assertViewHas('users', fn ($u) => $u->total() === 5)
            ->assertSee('Demo Learner')->assertDontSee('Real Secret Learner');
        $this->get(route('allUser', ['demo'=>'1']))->assertOk()
            ->assertViewHas('users', fn ($u) => $u->total() === 5);
        $this->get(route('showUser', $real->id))->assertNotFound();
        $visitorLearner = DemoSession::where('id', auth()->user()->demo_session_id)->firstOrFail()->userForRole('learner');
        $this->get(route('showUser', $visitorLearner->id))->assertOk()->assertSee('Demo Learner');

        // Search: visitor accounts and the cloned school only (the
        // clone shares the listed school's name, so count 1 proves
        // the real school row is excluded).
        $this->get(route('adminSearch', ['q'=>'Demo Learner']))->assertOk()
            ->assertViewHas('sections', fn ($sections) => collect($sections)->firstWhere('title', 'Users')['count'] === 1);
        $this->get(route('adminSearch', ['q'=>'Real Secret']))->assertOk()
            ->assertViewHas('sections', fn ($sections) => collect($sections)->firstWhere('title', 'Users') === null)
            ->assertDontSee('real.secret@example.org');
        $this->get(route('adminSearch', ['q'=>'Real Listed School']))->assertOk()
            ->assertViewHas('sections', fn ($sections) => collect($sections)->firstWhere('title', 'Driving Schools')['count'] === 1);
        $this->get(route('adminSearch', ['q'=>'Booked']))->assertOk()
            ->assertViewHas('sections', fn ($sections) => collect($sections)->firstWhere('title', 'Lesson bookings')['count'] === 2);
    }
    public function test_legacy_demo_admin_without_session_aggregates_only_itself(): void {
        $this->listedSchool();
        User::factory()->create(['name'=>'Real Secret Learner','is_active'=>true]);
        $legacy = User::factory()->create(['role'=>'Admin','is_demo'=>true,'is_active'=>true]);
        $this->actingAs($legacy)->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('users', fn ($u) => $u['total'] === 1 && $u['demo'] === 1)
            ->assertViewHas('operations', fn ($o) => $o['schools'] === 0 && $o['lesson_bookings'] === 0)
            ->assertDontSee('Real Secret Learner');
        $this->actingAs($legacy)->get(route('allUser'))->assertOk()
            ->assertViewHas('users', fn ($u) => $u->total() === 1);
    }
    public function test_demo_admin_read_only_but_can_switch_and_exit(): void {
        $this->listedSchool();
        $this->enterDemo('admin')->assertRedirect(route('adminDashboard'));
        $this->post('/admin/schools',[])->assertForbidden();
        $this->post(route('learn.demo.switch','learner'))->assertRedirect(route('learn.account'));
        $this->post(route('learn.demo.exit'))->assertRedirect(route('learn.demo'));
        $this->assertSame(0,DemoSession::count());
    }
}
