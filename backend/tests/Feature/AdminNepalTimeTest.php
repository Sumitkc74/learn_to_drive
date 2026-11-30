<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use App\Models\{User,PremiumPayment};
use App\Support\NepalTime;
class AdminNepalTimeTest extends TestCase {
    use RefreshDatabase;
    public function test_nepal_time_converts_utc_to_kathmandu(): void
    {
        $this->assertSame('Dec 1, 2026 00:45', NepalTime::format(Carbon::parse('2026-11-30 19:00:00', 'UTC'), 'M j, Y H:i'));
        $this->assertSame('Nov 30, 2026', NepalTime::format(Carbon::parse('2026-11-30 18:00:00', 'UTC'), 'M j, Y'));
        $this->assertSame('Nov 30, 2026 05:45', NepalTime::format('2026-11-30 00:00:00', 'M j, Y H:i'));
        $this->assertNull(NepalTime::format(null, 'M j, Y H:i'));
    }
    public function test_admin_payments_page_shows_nepal_time(): void
    {
        $admin = User::factory()->create(['is_active' => true, 'role' => 'Admin']);
        $learner = User::factory()->create(['is_active' => true]);
        $payment = PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $learner->id, 'gateway' => 'manual', 'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Pending']);
        $payment->forceFill(['created_at' => Carbon::parse('2026-11-30 19:00:00', 'UTC'), 'paid_at' => Carbon::parse('2026-11-30 00:00:00', 'UTC')])->save();
        $this->actingAs($admin)
            ->get(route('admin.premium-payments.index'))
            ->assertOk()
            ->assertSee('Dec 1, 2026 00:45')
            ->assertSee('Nov 30, 2026 05:45')
            ->assertDontSee('Nov 30, 2026 19:00')
            ->assertDontSee('Nov 30, 2026 00:00');
    }
}
