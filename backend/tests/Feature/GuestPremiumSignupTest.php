<?php
namespace Tests\Feature;
use App\Models\User;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
class GuestPremiumSignupTest extends TestCase {
    use RefreshDatabase;
    private function gatewaysReady(): void {
        config(['payments.enabled'=>true,'payments.live'=>false,'payments.amount_paisa'=>49900,'payments.days'=>30,'payments.khalti_key'=>'test-key','payments.esewa_code'=>'TEST','payments.esewa_secret'=>'test-secret']);
    }
    private function registration(string $email, bool $premium=false): array {
        $data=['name'=>'New Learner','email'=>$email,'phoneNumber'=>'9800000001','password'=>'Password123','password_confirmation'=>'Password123','terms'=>'1','age'=>'1'];
        if($premium) $data['premium']='1';
        return $data;
    }
    public function test_guest_sees_plan_and_upgrade_line_when_checkout_available(): void {
        $this->gatewaysReady();
        $this->get(route('learn.premium'))->assertOk()
            ->assertSee('Start free. Grow with Premium.')
            ->assertSee('REGISTERED (FREE)')
            ->assertSee('Your learning, saved.')
            ->assertSee('PREMIUM (PAID)')
            ->assertSee('Turn mistakes into understanding.')
            ->assertSee('Already available to guests')
            ->assertSee('Create a free account')
            ->assertSee('Create an account to request Premium')
            ->assertSee('Create an account')
            ->assertSee('Online checkout is available after signup.')
            ->assertDontSee('Request a manual upgrade after signup.')
            ->assertSee('/learn/register?premium=1',false)
            ->assertSee('Rs 499.00')
            ->assertDontSee('data-open-upgrade-dialog',false)
            ->assertDontSee('id="premium-upgrade"',false)
            ->assertDontSee('Upgrade to Premium')
            ->assertDontSee('Online checkout is not available yet. Contact the admin team about Premium access.')
            ->assertDontSee('Sign in to upgrade')
            ->assertDontSee('Sign in to request Premium')
            ->assertDontSee('premium-checkout')
            ->assertDontSee('Pay with')
            ->assertDontSee('Request Premium upgrade')
            ->assertDontSee('You need an account first');
    }
    public function test_guest_sees_create_account_button_when_only_manual_payment_is_open(): void {
        config(['payments.amount_paisa'=>50000,'payments.lifetime'=>true,'payments.manual.enabled'=>true,'payments.manual.demo'=>false,'payments.manual.esewa_id'=>'9800000001']);
        $this->get(route('learn.premium'))->assertOk()
            ->assertSee('Start free. Grow with Premium.')
            ->assertSee('REGISTERED (FREE)')
            ->assertSee('Your learning, saved.')
            ->assertSee('PREMIUM (PAID)')
            ->assertSee('Turn mistakes into understanding.')
            ->assertSee('Already available to guests')
            ->assertSee('Create a free account')
            ->assertSee('Create an account to request Premium')
            ->assertSee('href="'.route('learn.register').'" data-auth-open="signup"',false)
            ->assertDontSee('Premium — coming soon')
            ->assertSee('Contact the admin for Premium access after signup. Online eSewa/Khalti payment is coming soon; the admin handles payment for now.')
            ->assertSee('/learn/register?premium=1',false)
            ->assertDontSee('data-open-upgrade-dialog',false)
            ->assertDontSee('id="premium-upgrade"',false)
            ->assertDontSee('Upgrade to Premium')
            ->assertDontSee('Online checkout is not available yet. Contact the admin team about Premium access.')
            ->assertDontSee('Sign in to upgrade')
            ->assertDontSee('Sign in to request Premium')
            ->assertDontSee('premium-checkout')
            ->assertDontSee('Pay with')
            ->assertDontSee('Request Premium upgrade')
            ->assertDontSee('You need an account first');
    }
    public function test_guest_sees_premium_coming_soon_when_no_payment_option_is_open(): void {
        config(['payments.manual.enabled'=>false]);
        $this->get(route('learn.premium'))->assertOk()
            ->assertSee('Premium — coming soon')
            ->assertDontSee('Create an account to request Premium');
    }
    public function test_guest_points_to_payment_demo_after_creating_an_account(): void {
        config(['payments.amount_paisa'=>50000,'payments.lifetime'=>true,'payments.manual.enabled'=>true,'payments.manual.demo'=>true,'payments.manual.esewa_id'=>'9806800001']);
        $this->get(route('learn.premium'))->assertOk()
            // Dedupe: the tier card already says this once for guests.
            ->assertSee('Try the Premium payment demo. No real money is required.')
            ->assertDontSee('You can simulate a payment after creating an account.')
            ->assertDontSee('You can simulate a payment below.')
            ->assertDontSee('You can pay manually')
            ->assertDontSee('we will look into a refund');
    }
    public function test_signed_in_user_points_to_payment_demo_below(): void {
        config(['payments.amount_paisa'=>50000,'payments.lifetime'=>true,'payments.manual.enabled'=>true,'payments.manual.demo'=>true,'payments.manual.esewa_id'=>'9806800001']);
        $user=User::factory()->create(['is_active'=>true]);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('You can simulate a payment below.')
            ->assertDontSee('You can simulate a payment after creating an account.')
            ->assertDontSee('You can pay manually')
            ->assertDontSee('we will look into a refund');
    }
    public function test_premium_user_sees_already_have_premium_instead_of_payment_pointer(): void {
        $user=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('You already have Premium.')
            ->assertDontSee('You can simulate a payment below.')
            ->assertDontSee('You can simulate a payment after creating an account.')
            ->assertDontSee('You can pay manually below.')
            ->assertDontSee('You can pay manually after creating an account.');
    }
    public function test_signed_in_user_keeps_upgrade_card_and_no_guest_cards(): void {
        $this->gatewaysReady();
        $user=User::factory()->create(['is_active'=>true]);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('Upgrade to Premium')
            ->assertSee('Pay with')
            ->assertDontSee('Your learning, saved.')
            ->assertDontSee('Create an account to request Premium');
    }
    public function test_signed_in_user_sees_only_the_upgrade_card_no_feature_cards(): void {
        $this->gatewaysReady();
        $user=User::factory()->create(['is_active'=>true]);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('A little extra support.')
            ->assertSee('Upgrade to Premium')
            ->assertSee('Pay with')
            ->assertSee('Students enrolled at an approved driving school get Premium')
            ->assertSee('Regular practice, retrying questions you missed and the learning library remain available without Premium. AI explanations can be mistaken; refer to published resources and current official guidance.')
            ->assertDontSee('Your Gemini study coach')
            ->assertDontSee('Personalized practice & revision')
            ->assertDontSee('Open chatbot')
            ->assertDontSee('Build my practice set');
        // With online checkout gated off and real manual payment open, the
        // same signed-in page must say eSewa/Khalti is coming soon and point
        // to the admin instead of offering gateway checkout.
        config(['payments.enabled'=>false,'payments.live'=>false,'payments.amount_paisa'=>50000,'payments.lifetime'=>true,'payments.manual.enabled'=>true,'payments.manual.demo'=>false,'payments.manual.esewa_id'=>'9800000001','payments.manual.khalti_id'=>null,'payments.manual.bank_details'=>null]);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('Upgrade to Premium')
            ->assertSee('Online eSewa/Khalti payment is coming soon. For now, contact the admin for Premium access below — the admin handles payment and activates Premium after checking it.')
            ->assertSee('Online eSewa/Khalti payment is coming soon. For now, contact the admin for Premium access — the admin handles payment and activates Premium after checking it.')
            ->assertSee('Contact the admin to pay')
            ->assertSee('Contact the admin for Premium access: pay Rs 500.00 to one of these accounts, then submit your details below. The admin checks the payment and activates Premium.')
            ->assertDontSee('Pay with')
            ->assertDontSee('Your Gemini study coach')
            ->assertDontSee('Personalized practice & revision')
            ->assertDontSee('Open chatbot')
            ->assertDontSee('Build my practice set');
    }
    public function test_premium_user_sees_extend_card_and_badge_without_feature_cards(): void {
        $this->gatewaysReady();
        $user=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('Extend Premium')
            ->assertSee('Premium access active')
            ->assertDontSee('Your Gemini study coach')
            ->assertDontSee('Personalized practice & revision')
            ->assertDontSee('Open chatbot')
            ->assertDontSee('Build my practice set');
    }
    public function test_register_page_carries_premium_flag_into_the_form(): void {
        $this->get(route('learn.register', ['premium' => 1]))->assertOk()
            ->assertSee('name="premium" value="1"', false);
    }
    public function test_register_page_with_premium_flag_explains_manual_upgrade(): void {
        config(['payments.amount_paisa'=>50000,'payments.lifetime'=>true,'payments.manual.enabled'=>true,'payments.manual.demo'=>false,'payments.manual.esewa_id'=>'9800000001']);
        $this->get(route('learn.register', ['premium' => 1]))->assertOk()
            ->assertSee('After creating your account, contact the admin for Premium access.')
            ->assertSee('Online eSewa/Khalti payment is coming soon; the admin handles payment for now.');
    }
    public function test_register_page_without_premium_flag_shows_no_manual_upgrade_note(): void {
        $this->get(route('learn.register'))->assertOk()
            ->assertDontSee('request a manual upgrade');
    }
    public function test_register_with_premium_flag_lands_on_home_with_offer(): void {
        $this->gatewaysReady();
        $this->post(route('learn.register'),$this->registration('new@example.com',true))
            ->assertRedirect(route('learn.home'));
        $this->assertAuthenticated();
        // Same request chain the modal signup submits: the flag rides in the
        // form, so the landing and the popup are identical either way.
        $this->get(route('learn.home'))->assertOk()
            ->assertSee('id="premium-offer"',false)
            ->assertSee('Your account is ready')
            ->assertSee('View Premium')
            ->assertSee('Not now');
    }
    public function test_register_without_premium_flag_goes_to_account_as_before(): void {
        $this->post(route('learn.register'),$this->registration('plain@example.com'))
            ->assertRedirect(route('learn.account'));
        $this->assertAuthenticated();
        $this->get(route('learn.home'))->assertRedirect(route('learn.account'));
    }
    public function test_home_shows_no_premium_popup_without_the_flag(): void {
        $this->get(route('learn.home'))->assertOk()->assertDontSee('id="premium-offer"',false);
    }
    public function test_sign_in_still_goes_to_account(): void {
        $user=User::factory()->create(['is_active'=>true]);
        $this->post(route('learn.login'),['email'=>$user->email,'password'=>'password'])
            ->assertRedirect(route('learn.account'));
    }
}
