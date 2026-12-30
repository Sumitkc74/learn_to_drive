<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PremiumPriceAndNoticesLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_notices_empty_state_links_to_official_dotm_notices(): void
    {
        $this->get(route('learn.library', 'notice'))
            ->assertOk()
            ->assertSee('No resources found. Try another search or visit again soon.')
            ->assertSee('See the latest notices on the Department of Transport Management official website')
            ->assertSee('href="https://dotm.gov.np/"', false);
    }

    public function test_notices_empty_state_link_uses_the_importer_config_url(): void
    {
        config(['services.dotm.notices_url' => 'https://www.dotm.gov.np/']);

        $this->get(route('learn.library', 'notice'))
            ->assertOk()
            ->assertSee('href="https://www.dotm.gov.np/"', false);
    }

    public function test_notices_empty_state_link_does_not_show_on_other_library_types(): void
    {
        $this->get(route('learn.library', 'tutorial'))
            ->assertOk()
            ->assertDontSee('Department of Transport Management official website');
    }

    public function test_guest_premium_page_shows_configured_price(): void
    {
        config(['payments.amount_paisa' => 75000, 'payments.lifetime' => true, 'payments.days' => 0]);

        $this->get(route('learn.premium'))
            ->assertOk()
            ->assertSee('PREMIUM (PAID)')
            ->assertSee('Rs 750.00')
            ->assertSee('Lifetime access')
            ->assertDontSee('Rs 500');
    }

    public function test_signed_in_premium_page_shows_configured_price(): void
    {
        config(['payments.amount_paisa' => 75000, 'payments.lifetime' => true, 'payments.days' => 0]);
        $user = User::factory()->create(['is_active' => true]);

        $this->actingAs($user)->get(route('learn.premium'))
            ->assertOk()
            ->assertSee('Premium is Rs 750.00, a one-time payment for lifetime access')
            ->assertSee('Online eSewa/Khalti payment is coming soon. For now, contact the admin for Premium access')
            ->assertDontSee('Rs 500');
    }

    public function test_timed_premium_price_shows_configured_days(): void
    {
        config(['payments.amount_paisa' => 75000, 'payments.lifetime' => false, 'payments.days' => 30]);

        $this->get(route('learn.premium'))
            ->assertOk()
            ->assertSee('Rs 750.00')
            ->assertSee('for 30 days')
            ->assertDontSee('Lifetime access');
    }

    public function test_unconfigured_premium_price_is_not_invented(): void
    {
        config(['payments.amount_paisa' => 0, 'payments.lifetime' => false, 'payments.days' => 0]);

        $this->get(route('learn.premium'))
            ->assertOk()
            ->assertSee('Premium price is not set yet')
            ->assertSee('Checkout will be available once configured.')
            ->assertDontSee('Rs 500');

        $user = User::factory()->create(['is_active' => true]);
        $this->actingAs($user)->get(route('learn.premium'))
            ->assertOk()
            ->assertSee('Premium pricing is not available right now.')
            ->assertDontSee('Rs 500');
    }

    public function test_terms_and_demo_show_configured_price_and_manual_flow(): void
    {
        config(['payments.amount_paisa' => 75000, 'payments.lifetime' => true, 'payments.days' => 0]);

        $this->get(route('learn.terms'))
            ->assertOk()
            ->assertSee('Premium is a one-time payment of Rs 750.00 for lifetime access')
            ->assertSee('Where manual payment is shown, pay to the account or wallet details on that page')
            ->assertSee('Premium starts only after an admin reviews and approves a manual payment.')
            ->assertSee('do not send real money')
            ->assertDontSee('no payment is taken right now')
            ->assertDontSee('Rs 500');

        $this->get(route('learn.demo'))
            ->assertOk()
            ->assertSee('Premium is Rs 750.00, a one-time payment for lifetime access')
            ->assertSee('All categories mixes both official pools with app-written general questions')
            ->assertDontSee('Rs 500');
    }
}
