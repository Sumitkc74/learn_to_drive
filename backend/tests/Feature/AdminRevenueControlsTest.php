<?php
namespace Tests\Feature;
use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PremiumPayment, SchoolLessonPayment, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminRevenueControlsTest extends TestCase
{
    use RefreshDatabase;

    private function realUser(): User
    {
        return User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com']);
    }

    private function paidPremium(User $user, int $paisa = 50000): PremiumPayment
    {
        return PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'gateway' => 'manual', 'live' => true, 'amount_paisa' => $paisa, 'access_days' => 0, 'status' => 'Paid', 'paid_at' => now()]);
    }

    public function test_admin_can_exclude_and_reinclude_premium_payment_from_revenue(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $payment = $this->paidPremium($this->realUser());

        $this->actingAs($admin)->post(route('admin.payments.revenue-exclusion', $payment), ['excluded' => 1, 'reason' => 'Owner test payment'])
            ->assertRedirect()->assertSessionHas('success');
        $payment->refresh();
        $this->assertNotNull($payment->excluded_from_revenue_at);
        $this->assertSame($admin->id, $payment->excluded_from_revenue_by);
        $this->assertSame('Owner test payment', $payment->excluded_from_revenue_reason);
        $this->actingAs($admin)->get(route('adminDashboard'))
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 0 && $r['premium_manual_paisa'] === 0 && $r['simulated_paisa'] === 0);
        // Excluded filter + badge on the payments page.
        $this->actingAs($admin)->get(route('admin.premium-payments.index', ['excluded' => 'yes']))
            ->assertOk()->assertSee('Excluded from revenue')->assertSee('Owner test payment');
        $this->actingAs($admin)->get(route('admin.premium-payments.index', ['excluded' => 'no']))
            ->assertOk()->assertDontSee('asha.sharma@gmail.com');

        $this->actingAs($admin)->post(route('admin.payments.revenue-exclusion', $payment), ['excluded' => 0])->assertRedirect();
        $this->assertNull($payment->fresh()->excluded_from_revenue_at);
        $this->actingAs($admin)->get(route('adminDashboard'))
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 50000);
    }

    public function test_exclusion_requires_reason_and_admin(): void
    {
        $payment = $this->paidPremium($this->realUser());
        $admin = User::factory()->create(['role' => 'Admin']);
        $this->actingAs($admin)->post(route('admin.payments.revenue-exclusion', $payment), ['excluded' => 1])
            ->assertSessionHasErrors('reason');
        $learner = User::factory()->create(['name' => 'Bikash Thapa', 'email' => 'bikash.thapa@gmail.com']);
        $this->actingAs($learner)->post(route('admin.payments.revenue-exclusion', $payment), ['excluded' => 1, 'reason' => 'x'])
            ->assertForbidden();
        $this->assertNull($payment->fresh()->excluded_from_revenue_at);
    }

    public function test_admin_grants_free_premium_not_counted_as_revenue(): void
    {
        config(['payments.lifetime' => true]);
        $admin = User::factory()->create(['role' => 'Admin']);
        $user = $this->realUser();
        $this->actingAs($admin)->post(route('admin.payments.grant-free'), ['email' => $user->email, 'reason' => 'Goodwill'])
            ->assertRedirect()->assertSessionHas('success');
        $payment = PremiumPayment::where('user_id', $user->id)->sole();
        $this->assertSame('admin_grant', $payment->gateway);
        $this->assertSame(0, $payment->amount_paisa);
        $this->assertFalse((bool) $payment->live);
        $this->assertNotNull($payment->excluded_from_revenue_at);
        $this->assertTrue($user->fresh()->hasPremium());
        $this->actingAs($admin)->get(route('adminDashboard'))
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 0 && $r['simulated_paisa'] === 0);
        // Second lifetime grant refused.
        $this->actingAs($admin)->post(route('admin.payments.grant-free'), ['email' => $user->email, 'reason' => 'Again'])
            ->assertSessionHas('error');
    }

    public function test_admin_records_manual_payment_counted_in_revenue(): void
    {
        config(['payments.lifetime' => true]);
        $admin = User::factory()->create(['role' => 'Admin']);
        $user = $this->realUser();
        $this->actingAs($admin)->post(route('admin.payments.record-manual'), [
            'email' => $user->email, 'amount_rs' => 500, 'method' => 'bank', 'reference' => 'TXN-1', 'note' => 'Cash at office',
        ])->assertRedirect()->assertSessionHas('success');
        $payment = PremiumPayment::where('user_id', $user->id)->sole();
        $this->assertSame('manual', $payment->gateway);
        $this->assertTrue((bool) $payment->live);
        $this->assertSame(50000, $payment->amount_paisa);
        $this->assertNull($payment->excluded_from_revenue_at);
        $this->assertTrue($user->fresh()->hasPremium());
        $this->actingAs($admin)->get(route('adminDashboard'))
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 50000 && $r['premium_manual_paisa'] === 50000);
    }

    public function test_admin_can_exclude_school_payment_from_revenue(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $real = $this->realUser();
        $school = DrivingSchool::create(['name' => 'Exclusion School', 'status' => 'Approved', 'booking_mode' => 'live']);
        $vehicle = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $admin->id, 'name' => 'Car', 'registration' => 'BA3PA1111', 'transmission' => 'Manual']);
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id, 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(), 'price_npr' => 1000, 'meeting_point' => 'School']);
        $booking = LessonBooking::create(['driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id, 'learner_id' => $real->id, 'status' => 'Booked', 'booking_mode' => 'live']);
        $payment = new SchoolLessonPayment;
        $payment->forceFill(['id' => (string) Str::uuid(), 'lesson_booking_id' => $booking->id, 'amount_paisa' => 100000, 'commission_paisa' => 10000, 'school_payout_paisa' => 90000, 'gateway' => 'manual', 'live' => true, 'status' => 'Paid', 'paid_at' => now()])->save();

        $this->actingAs($admin)->post(route('admin.school-payments.revenue-exclusion', $payment->id), ['excluded' => 1, 'reason' => 'Test booking'])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertNotNull($payment->fresh()->excluded_from_revenue_at);
        $this->actingAs($admin)->get(route('adminDashboard'))
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 0 && $r['bookings_paisa'] === 0 && $r['commission_paisa'] === 0);
    }
}
