<?php
namespace Tests\Feature;

use App\Models\PremiumPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Review Jan 1 2027 (Track B): payment lifecycle failure paths with
 * mocked provider HTTP only — no real merchant. There is no webhook
 * endpoint; verification is the return/verify lookup, so its failure
 * modes are the ones that must never grant or lose access wrongly.
 * Refund success/failure and stacked-access recomputation are
 * already covered by PremiumPaymentTest/AuditFixPaymentsTest.
 */
class Review27PaymentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.enabled' => true, 'payments.live' => false,
            'payments.amount_paisa' => 49900, 'payments.days' => 30,
            'payments.khalti_key' => 'test-key']);
    }

    private function pendingKhalti(User $user): PremiumPayment
    {
        return PremiumPayment::create(['id' => (string) Str::uuid(),
            'user_id' => $user->id, 'gateway' => 'khalti', 'live' => false,
            'merchant' => 'TEST', 'amount_paisa' => 49900, 'access_days' => 30,
            'provider_id' => 'pidx-lifecycle']);
    }

    public function test_verify_lookup_http_failure_grants_nothing_and_retry_succeeds(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $payment = $this->pendingKhalti($user);
        Http::fake(['*' => Http::sequence()
            ->push(null, 500)
            ->push(['pidx' => 'pidx-lifecycle', 'status' => 'Completed',
                'total_amount' => 49900, 'transaction_id' => 'txn-retry', 'refunded' => false]),
        ]);

        $this->actingAs($user)->post(route('learn.payments.verify', $payment))
            ->assertSessionHas('error');
        $this->assertSame('Pending', $payment->fresh()->status,
            'a failed lookup leaves the payment pending, not failed or paid');
        $this->assertFalse($user->fresh()->hasPremium());

        $this->post(route('learn.payments.verify', $payment))->assertSessionHas('success');
        $this->assertSame('Paid', $payment->fresh()->status);
        $this->assertTrue($user->fresh()->hasPremium());
    }

    public function test_verify_connection_failure_grants_nothing(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $payment = $this->pendingKhalti($user);
        Http::fake(fn () => throw new ConnectionException('provider unreachable'));

        $this->actingAs($user)->post(route('learn.payments.verify', $payment))
            ->assertSessionHas('error');
        $this->assertSame('Pending', $payment->fresh()->status);
        $this->assertFalse($user->fresh()->hasPremium());
        $this->assertNull($user->fresh()->premium_until);
    }

    public function test_refunded_payment_cannot_be_regranted_by_verify_replay(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $user = User::factory()->create(['is_active' => true,
            'premium_until' => now()->addDays(30)]);
        $payment = PremiumPayment::create(['id' => (string) Str::uuid(),
            'user_id' => $user->id, 'gateway' => 'khalti', 'live' => false,
            'merchant' => 'TEST', 'amount_paisa' => 49900, 'access_days' => 30,
            'status' => 'Paid', 'provider_id' => 'pidx-refunded',
            'transaction_id' => 'txn-refunded', 'paid_at' => now(),
            'access_until' => now()->addDays(30)]);
        Http::fake([
            'https://dev.khalti.com/api/v2/refund/' => Http::response(['message' => 'Refund request successful']),
            '*' => Http::response(['pidx' => 'pidx-refunded', 'status' => 'Completed',
                'total_amount' => 49900, 'transaction_id' => 'txn-refunded', 'refunded' => false]),
        ]);

        $this->actingAs($admin)->post(route('admin.payments.refund', $payment),
            ['reason' => 'Customer requested refund'])->assertRedirect();
        $this->assertSame('Refunded', $payment->fresh()->status);
        $this->assertFalse($user->fresh()->hasPremium());

        // Replaying the return/verify URL after the refund must not
        // resurrect access even if the provider lookup still says
        // Completed.
        $this->actingAs($user)->get(route('learn.payments.return', $payment))
            ->assertSessionHas('error');
        $this->assertSame('Refunded', $payment->fresh()->status);
        $this->assertFalse($user->fresh()->hasPremium());
    }
}
