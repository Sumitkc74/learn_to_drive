<?php
namespace Tests\Feature;
use App\Models\{ClassPackage, DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PremiumPayment, PrivateLessonRequest, SchoolLessonPayment};
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class DemoLoginTest extends TestCase {
    use RefreshDatabase;
    public function test_demo_student_is_isolated_and_signed_in(): void {
        $this->post(route('learn.demo-login.student'))->assertRedirect(route('learn.account'));
        $user = User::where('is_demo', true)->first();
        $this->assertNotNull($user);
        $this->assertSame('PremiumUser', $user->role);
        $this->assertAuthenticatedAs($user);
    }
    public function test_dashboard_counts_exclude_demo_accounts(): void {
        $admin = User::factory()->create(['role' => 'Admin']);
        User::factory()->create(['role' => 'PremiumUser', 'email_verified_at' => now(), 'phone_verified_at' => now()]);
        User::factory()->create(['role' => 'PremiumUser', 'is_demo' => true, 'email_verified_at' => now(), 'phone_verified_at' => now()]);
        User::factory()->create(['role' => 'Admin', 'is_demo' => true]);
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertSee('Demo accounts (not counted)')
            ->assertViewHas('users', fn ($users) => $users['total'] === 3 && $users['premium'] === 1 && $users['verified'] === 1 && $users['new_this_month'] === 3 && $users['demo'] === 2)
            ->assertViewHas('signupCounts', fn ($counts) => $counts->last() === 3);
        $this->actingAs($admin)->get(route('allUser'))->assertOk()->assertViewHas('users', fn ($users) => $users->total() === 3);
        $this->actingAs($admin)->get(route('allUser', ['demo' => '1']))->assertOk()->assertViewHas('users', fn ($users) => $users->total() === 2);
    }
    public function test_revenue_is_zero_with_only_demo_and_simulated_payments(): void {
        $admin = User::factory()->create(['role' => 'Admin']);
        $real = User::factory()->create();
        $demo = User::factory()->create(['is_demo' => true]);
        // Simulated (not live) payment from a real account, and a live-flagged payment from a demo account: neither is revenue.
        PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $real->id, 'gateway' => 'manual', 'live' => false, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Paid', 'paid_at' => now()]);
        PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $demo->id, 'gateway' => 'esewa', 'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Paid', 'paid_at' => now()]);
        // Practice class package: simulated value, never revenue.
        $school = DrivingSchool::create(['name' => 'Revenue Test School', 'status' => 'Approved']);
        ClassPackage::create(['user_id' => $real->id, 'driving_school_id' => $school->id, 'days' => 14, 'start_date' => now()->addWeek()->toDateString(), 'daily_time' => '09:00', 'session_minutes' => 60, 'price_paisa' => 800000, 'status' => 'Active', 'booking_mode' => 'practice']);
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertSee('Revenue (real payments)')
            ->assertSee('School session bookings (gross): Rs 0')
            ->assertSee('Platform commission on bookings: Rs 0')
            ->assertSee('School payout (not platform revenue): Rs 0')
            ->assertSee('Enrollment fees charged to schools: Rs 0')
            ->assertSee('Private sessions (gross): Rs 0')
            ->assertSee('Class/package bookings: Rs 0')
            ->assertSee('Total platform revenue: Rs 0')
            ->assertViewHas('revenue', fn ($revenue) => $revenue['total_paisa'] === 0
                && $revenue['premium_manual_paisa'] === 0 && $revenue['premium_esewa_paisa'] === 0
                && $revenue['premium_khalti_paisa'] === 0 && $revenue['bookings_paisa'] === 0
                && $revenue['session_bookings_paisa'] === 0 && $revenue['private_sessions_paisa'] === 0
                && $revenue['class_packages_paisa'] === 0 && $revenue['commission_paisa'] === 0
                && $revenue['school_payout_paisa'] === 0 && $revenue['enrollment_fees_paisa'] === 0
                && $revenue['simulated_paisa'] === 50000 + 800000);
    }
    public function test_revenue_counts_real_live_payments_by_source(): void {
        $admin = User::factory()->create(['role' => 'Admin']);
        $real = User::factory()->create();
        PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $real->id, 'gateway' => 'khalti', 'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Paid', 'paid_at' => now()]);
        PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $real->id, 'gateway' => 'manual', 'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Refunded', 'paid_at' => now()]);
        // Live paid school session booking (Rs 1,000) and private session
        // booking (Rs 1,500, lesson linked from a private request).
        $school = DrivingSchool::create(['name' => 'Revenue Live School', 'status' => 'Approved', 'booking_mode' => 'live']);
        $vehicle = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $admin->id, 'name' => 'Revenue Car', 'registration' => 'BA1PA1234', 'transmission' => 'Manual']);
        foreach ([100000 => false, 150000 => true] as $amount => $private) {
            $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id, 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(), 'price_npr' => intdiv($amount, 100), 'meeting_point' => 'School']);
            $booking = LessonBooking::create(['driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id, 'learner_id' => $real->id, 'status' => 'Booked', 'booking_mode' => 'live']);
            if ($private) PrivateLessonRequest::create(['learner_id' => $real->id, 'driving_school_id' => $school->id, 'instructor_id' => $admin->id, 'lesson_vehicle_id' => $vehicle->id, 'driving_lesson_id' => $lesson->id, 'starts_at' => now()->addDays(3), 'duration_minutes' => 60, 'meeting_point' => 'School', 'status' => 'Accepted', 'booking_mode' => 'live']);
            $payment = new SchoolLessonPayment;
            $payment->forceFill(['id' => (string) Str::uuid(), 'lesson_booking_id' => $booking->id, 'amount_paisa' => $amount, 'commission_paisa' => intdiv($amount, 10), 'school_payout_paisa' => $amount - intdiv($amount, 10), 'gateway' => 'khalti', 'live' => true, 'status' => 'Paid', 'paid_at' => now()])->save();
        }
        \Illuminate\Support\Facades\DB::table('school_enrollment_fee_ledger')->insert(['driving_school_id' => $school->id, 'user_id' => $real->id, 'amount_paisa' => 20000, 'source' => 'discovery', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            // Platform total = Premium 500 + commission 250 + enrollment 200; gross 2,500 and payout 2,250 are not platform revenue.
            ->assertViewHas('revenue', fn ($revenue) => $revenue['total_paisa'] === 50000 + 25000 + 20000 && $revenue['commission_paisa'] === 25000 && $revenue['school_payout_paisa'] === 225000 && $revenue['enrollment_fees_paisa'] === 20000 && $revenue['premium_khalti_paisa'] === 50000 && $revenue['premium_manual_paisa'] === 0
                && $revenue['session_bookings_paisa'] === 100000 && $revenue['private_sessions_paisa'] === 150000
                && $revenue['bookings_paisa'] === 250000 && $revenue['class_packages_paisa'] === 0);
    }
    public function test_demo_admin_is_read_only(): void {
        $this->post(route('learn.demo-login.admin'))->assertRedirect(route('adminDashboard'));
        $user = User::where('is_demo', true)->first();
        $this->assertSame('Admin', $user->role);
        $this->post('/admin/schools', [])->assertForbidden();
    }
}
