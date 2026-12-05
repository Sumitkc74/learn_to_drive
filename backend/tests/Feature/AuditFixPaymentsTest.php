<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DrivingSchool;
use App\Models\PremiumPayment;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Services\PremiumGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

// Regression tests for the Premium payments audit fixes: record-only
// manual/eSewa refunds, claimed/atomic Khalti refunds, access
// recomputation on refund, manual approve/reject and duplicate
// guards, lifetime misconfiguration, verify() state guard,
// double-purchase rule, admin list filters, and exact paisa display.
class AuditFixPaymentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'payments.enabled' => true,
            'payments.live' => false,
            'payments.amount_paisa' => 50050,
            'payments.days' => 0,
            'payments.lifetime' => true,
            'payments.khalti_key' => 'test-key',
            'payments.esewa_code' => 'TEST',
            'payments.esewa_secret' => 'test-secret',
            'payments.manual.enabled' => true,
            'payments.manual.demo' => true,
            'payments.manual.esewa_id' => 'ESEWA-OWNER-1',
            'payments.manual.khalti_id' => 'KHALTI-OWNER-1',
            'payments.manual.bank_details' => 'Test Bank, 1234567890',
        ]);
        Http::preventStrayRequests();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'Admin', 'is_active' => true]);
    }

    private function learner(array $over = []): User
    {
        return User::factory()->create(array_merge(['is_active' => true], $over));
    }

    private function payment(User $user, array $over = []): PremiumPayment
    {
        return PremiumPayment::create(array_merge([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'gateway' => 'manual',
            'live' => true,
            'amount_paisa' => 50050,
            'access_days' => 0,
            'status' => 'Paid',
            'provider_id' => 'REF-'.Str::random(8),
            'transaction_id' => 'REF-'.Str::random(8),
            'paid_at' => now(),
            'access_until' => now()->addYears(100),
        ], $over));
    }

    private function submitManual(User $user, array $over = [])
    {
        return $this->actingAs($user)->post(route('learn.payments.manual'), array_merge([
            'method' => 'esewa',
            'sender_name' => 'Test Learner',
            'sender' => '9800000001',
            'reference' => 'TXN-'.Str::random(8),
        ], $over));
    }

    public function test_manual_and_esewa_refunds_are_recorded_without_a_provider_call(): void
    {
        foreach (['manual', 'esewa'] as $gateway) {
            $user = $this->learner(['premium_until' => now()->addYears(100)]);
            $p = $this->payment($user, ['gateway' => $gateway]);

            $this->actingAs($this->admin())
                ->post(route('admin.payments.refund', $p), ['reason' => 'Returned to wallet'])
                ->assertSessionHas('success');

            $p = $p->fresh();
            $this->assertSame('Refunded', $p->status);
            $this->assertSame('refunded', $p->refund_status);
            $this->assertNull($p->access_until);
            $this->assertNull($user->fresh()->premium_until);
            $this->assertFalse($user->fresh()->hasPremium());
            $this->assertTrue(AuditLog::where('event', 'premium.refund_recorded')
                ->where('new_values->payment_id', $p->id)->exists());
        }
        Http::assertNothingSent();
    }

    public function test_refund_recomputes_stacked_access_from_remaining_paid_payments(): void
    {
        $this->travelTo(now()->startOfDay());
        $user = $this->learner();
        $a = $this->payment($user, [
            'gateway' => 'khalti', 'access_days' => 30,
            'paid_at' => now()->subDays(20), 'access_until' => now()->addDays(10),
        ]);
        $b = $this->payment($user, [
            'gateway' => 'khalti', 'access_days' => 30,
            'paid_at' => now()->subDays(10), 'access_until' => now()->addDays(40),
        ]);
        $user->forceFill(['premium_until' => now()->addDays(40)])->save();
        Http::fake(['*' => Http::response(['message' => 'Refund request successful'])]);

        $this->actingAs($this->admin())->post(route('admin.payments.refund', $a))
            ->assertSessionHas('success');

        // Only B remains: 30 days from B's payment time, not B's
        // stacked access_until and not "no access at all".
        $this->assertTrue($user->fresh()->premium_until->equalTo(now()->addDays(20)));
        $this->assertTrue($user->fresh()->hasPremium());
        $this->assertSame('Paid', $b->fresh()->status);
    }

    public function test_refund_message_accounts_for_role_premium(): void
    {
        $user = $this->learner(['role' => 'PremiumUser', 'premium_until' => now()->addYears(100)]);
        $p = $this->payment($user);

        $this->actingAs($this->admin())->post(route('admin.payments.refund', $p))
            ->assertSessionHas('success');
        $this->assertStringContainsString('remains active', session('success'));

        $this->assertNull($user->fresh()->premium_until);
        $this->assertTrue($user->fresh()->hasPremium());
        $this->assertTrue(DB::table('school_notifications')
            ->where('user_id', $user->id)
            ->where('message', 'like', '%remains active%')->exists());
    }

    public function test_khalti_refund_failure_releases_the_claim_and_keeps_access(): void
    {
        $user = $this->learner(['premium_until' => now()->addDays(30)]);
        $p = $this->payment($user, [
            'gateway' => 'khalti', 'access_days' => 30,
            'access_until' => now()->addDays(30),
        ]);
        Http::fake(['*' => Http::response(null, 500)]);

        $this->actingAs($this->admin())->post(route('admin.payments.refund', $p))
            ->assertSessionHas('error');

        $this->assertSame('Paid', $p->fresh()->status);
        $this->assertSame('failed', $p->fresh()->refund_status);
        $this->assertTrue($user->fresh()->hasPremium());
    }

    public function test_second_refund_and_fresh_claim_do_not_report_success(): void
    {
        $admin = $this->admin();
        $user = $this->learner(['premium_until' => now()->addYears(100)]);
        $p = $this->payment($user);
        $this->actingAs($admin)->post(route('admin.payments.refund', $p))
            ->assertSessionHas('success');
        $this->actingAs($admin)->post(route('admin.payments.refund', $p))
            ->assertSessionHas('error');
        $this->assertSame(1, AuditLog::where('event', 'premium.refund_recorded')->count());

        // A payment already claimed by an in-progress refund is not
        // refunded again (and no provider call is made for it).
        $claimed = $this->payment($user, [
            'gateway' => 'khalti', 'status' => 'RefundRequested',
            'refund_status' => 'processing',
        ]);
        $this->actingAs($admin)->post(route('admin.payments.refund', $claimed))
            ->assertSessionHas('error');
        $this->assertSame('RefundRequested', $claimed->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_approve_then_reject_and_reject_then_approve_cannot_both_apply(): void
    {
        $admin = $this->admin();
        $user = $this->learner();
        $p = $this->payment($user, ['status' => 'Pending', 'paid_at' => null, 'access_until' => null]);
        $this->actingAs($admin)->post(route('admin.payments.manual-approve', $p))
            ->assertSessionHas('success');
        $this->actingAs($admin)->post(route('admin.payments.manual-reject', $p))
            ->assertSessionHas('error');
        $this->assertSame('Paid', $p->fresh()->status);
        // The learner's reference is the transaction_id, not the UUID.
        $this->assertSame($p->provider_id, $p->fresh()->transaction_id);
        $this->assertNotSame($p->id, $p->fresh()->transaction_id);
        $this->assertTrue(AuditLog::where('event', 'premium.manual_approved')->exists());

        $user2 = $this->learner();
        $p2 = $this->payment($user2, ['status' => 'Pending', 'paid_at' => null, 'access_until' => null]);
        $reference = $p2->provider_id;
        $this->actingAs($admin)->post(route('admin.payments.manual-reject', $p2), ['reason' => 'No match'])
            ->assertSessionHas('success');
        $this->actingAs($admin)->post(route('admin.payments.manual-approve', $p2))
            ->assertSessionHas('error');
        $this->assertSame('Rejected', $p2->fresh()->status);
        $this->assertFalse($user2->fresh()->hasPremium());
        // Reference released for resubmission, kept in the audit entry.
        $this->assertNull($p2->fresh()->provider_id);
        $this->assertTrue(AuditLog::where('event', 'premium.manual_rejected')
            ->where('new_values->reference', $reference)->exists());
    }

    public function test_duplicate_manual_pending_and_reference_are_blocked(): void
    {
        $user = $this->learner();
        $this->submitManual($user, ['reference' => 'TXN-DUP-1'])->assertRedirect();
        $this->assertSame(1, PremiumPayment::count());
        $this->assertSame('TXN-DUP-1', PremiumPayment::first()->provider_id);
        // Demo submissions are practice, not live payments.
        $this->assertFalse(PremiumPayment::first()->live);

        // Second pending for the same learner returns the first one.
        $this->submitManual($user, ['reference' => 'TXN-DUP-2'])
            ->assertRedirect(route('learn.payments.show', PremiumPayment::first()));
        $this->assertSame(1, PremiumPayment::count());

        // The same transaction reference cannot be submitted by anyone else.
        $other = $this->learner();
        $this->submitManual($other, ['reference' => 'TXN-DUP-1'])
            ->assertSessionHasErrors('reference');
        $this->assertSame(1, PremiumPayment::count());
    }

    public function test_approving_a_duplicate_pending_manual_payment_is_blocked(): void
    {
        config(['payments.lifetime' => false, 'payments.days' => 30]);
        $admin = $this->admin();
        $user = $this->learner();
        $first = $this->payment($user, [
            'status' => 'Pending', 'access_days' => 30,
            'paid_at' => null, 'access_until' => null,
        ]);
        $first->forceFill(['created_at' => now()->subHour()])->save();
        $duplicate = $this->payment($user, [
            'status' => 'Pending', 'access_days' => 30,
            'paid_at' => null, 'access_until' => null,
        ]);
        $duplicate->forceFill(['created_at' => now()->subHour()])->save();

        $this->actingAs($admin)->post(route('admin.payments.manual-approve', $first))
            ->assertSessionHas('success');
        $until = $user->fresh()->premium_until;
        $this->actingAs($admin)->post(route('admin.payments.manual-approve', $duplicate))
            ->assertSessionHas('error');
        $this->assertSame('Pending', $duplicate->fresh()->status);
        $this->assertTrue($until->equalTo($user->fresh()->premium_until));
    }

    public function test_zero_access_days_without_lifetime_config_fails_closed(): void
    {
        config(['payments.lifetime' => false, 'payments.days' => 0]);
        $user = $this->learner();
        $this->submitManual($user)->assertStatus(503);
        $this->assertSame(0, PremiumPayment::count());

        // A legacy/misconfigured pending record must not grant lifetime.
        $p = $this->payment($user, ['status' => 'Pending', 'paid_at' => null, 'access_until' => null]);
        $this->actingAs($this->admin())->post(route('admin.payments.manual-approve', $p))
            ->assertSessionHas('error');
        $this->assertSame('Pending', $p->fresh()->status);
        $this->assertFalse($user->fresh()->hasPremium());
    }

    public function test_verify_never_grants_manual_or_non_pending_payments(): void
    {
        $gateway = app(PremiumGateway::class);
        $user = $this->learner();
        $manual = $this->payment($user, ['status' => 'Pending', 'paid_at' => null, 'access_until' => null]);
        $this->assertFalse($gateway->verify($manual));
        $this->assertSame('Pending', $manual->fresh()->status);

        foreach (['Rejected', 'Refunded', 'RefundRequested', 'Initiation failed'] as $status) {
            $p = $this->payment($user, [
                'gateway' => 'khalti', 'live' => false, 'status' => $status,
                'access_days' => 30, 'paid_at' => null, 'access_until' => null,
            ]);
            $this->assertFalse($gateway->verify($p), $status);
            $this->assertSame($status, $p->fresh()->status);
        }
        $this->assertFalse($user->fresh()->hasPremium());
        Http::assertNothingSent();
    }

    public function test_only_lifetime_paid_holders_are_blocked_from_buying_again(): void
    {
        // Lifetime paid holder: gateway checkout creates nothing.
        $lifetime = $this->learner(['premium_until' => now()->addYears(100)]);
        $this->payment($lifetime);
        $this->actingAs($lifetime)->post(route('learn.payments.checkout'), ['gateway' => 'esewa'])
            ->assertRedirect(route('learn.premium'));
        $this->assertSame(1, PremiumPayment::count());

        // Enrolment Premium may still buy manually.
        $student = $this->learner();
        $school = DrivingSchool::create(['name' => 'Safe Roads Academy', 'status' => 'Approved']);
        SchoolMembership::create([
            'driving_school_id' => $school->id, 'user_id' => $student->id, 'role' => 'Student',
        ]);
        $this->assertTrue($student->fresh()->hasPremium());
        $this->submitManual($student)->assertRedirect();
        $this->assertSame(1, PremiumPayment::where('user_id', $student->id)->count());
    }

    public function test_admin_payment_list_applies_filters_sort_and_search(): void
    {
        $admin = $this->admin();
        $user = $this->learner();
        $paid = $this->payment($user, ['gateway' => 'khalti', 'amount_paisa' => 10000]);
        $pending = $this->payment($user, [
            'gateway' => 'manual', 'status' => 'Pending', 'amount_paisa' => 90000,
            'paid_at' => null, 'access_until' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.premium-payments.index', ['status' => 'Pending']))
            ->assertOk()->assertSee('900.00')->assertDontSee('100.00');

        $this->actingAs($admin)
            ->get(route('admin.premium-payments.index', ['gateway' => 'khalti']))
            ->assertOk()->assertSee('100.00')->assertDontSee('900.00');

        $response = $this->actingAs($admin)
            ->get(route('admin.premium-payments.index', ['sort' => 'amount_paisa', 'direction' => 'asc']))
            ->assertOk();
        $amounts = $response->viewData('payments')->pluck('amount_paisa')->all();
        $this->assertSame([10000, 90000], $amounts);
    }

    public function test_manual_instruction_shows_exact_paisa(): void
    {
        $user = $this->learner();
        // Rs 500.50 must not be rounded to Rs 501 or truncated to 500.
        $this->actingAs($user)->get(route('learn.premium'))
            ->assertOk()
            ->assertSee('Simulate a NPR 500.50 payment')
            ->assertDontSee('Simulate a NPR 501 payment');
    }
}
