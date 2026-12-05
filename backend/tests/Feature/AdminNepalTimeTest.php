<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use App\Models\{User,PremiumPayment,Notice};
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

    public function test_learner_payments_and_api_notice_use_labelled_nepal_time(): void
    {
        $this->assertSame('Nepal time (GMT+5:45)', NepalTime::LABEL);
        $this->assertSame('01 Dec 2026, 00:45', NepalTime::translated(Carbon::parse('2026-11-30 19:00:00', 'UTC'), 'd M Y, H:i', 'en'));
        $learner = User::factory()->create(['is_active' => true]);
        $payment = PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $learner->id, 'gateway' => 'manual', 'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Pending']);
        $payment->forceFill(['created_at' => Carbon::parse('2026-11-30 19:00:00', 'UTC')])->save();
        $this->actingAs($learner)->get(route('learn.payments'))
            ->assertOk()->assertSee('01 Dec 2026')->assertSee('Nepal time (GMT+5:45)')->assertDontSee('30 Nov 2026');
        $notice = Notice::create(['title' => 'Trial', 'description' => 'x', 'nepaliTitle' => 'Trial', 'nepaliDescription' => 'x', 'status' => 'Published',
            'publish_at' => Carbon::parse('2020-11-30 19:00:00', 'UTC')]);
        $notice->forceFill(['updated_at' => Carbon::parse('2020-11-30 19:00:00', 'UTC')])->save();
        $this->getJson('/api/notice')->assertOk()
            ->assertJsonPath('data.notices.0.publish_at', '2020-12-01T00:45:00+05:45')
            ->assertJsonPath('data.notices.0.timezone', 'Asia/Kathmandu (GMT+5:45)');
    }
}
