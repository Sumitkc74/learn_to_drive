<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\{User,SupportTicket};
class PremiumUpgradeRequestTest extends TestCase {
    use RefreshDatabase;
    public function test_request_without_a_message_uses_the_default_text(): void {
        $user=User::factory()->create(['is_active'=>true]);$this->actingAs($user);
        $response=$this->post(route('learn.premium.request'));
        $ticket=SupportTicket::firstOrFail();
        $response->assertRedirect(route('learn.support.show',$ticket));
        $this->assertSame('Premium upgrade request',$ticket->subject);
        $this->assertSame('I would like Premium access to the study chatbot and personalized revision modules. Please let me know the upgrade arrangements.',$ticket->message);
    }
    public function test_request_with_a_message_stores_it(): void {
        $user=User::factory()->create(['is_active'=>true]);$this->actingAs($user);
        $this->post(route('learn.premium.request'),['message'=>'Please let me know the eSewa steps.']);
        $this->assertSame('Please let me know the eSewa steps.',SupportTicket::firstOrFail()->message);
    }
    public function test_second_request_returns_the_same_ticket(): void {
        $user=User::factory()->create(['is_active'=>true]);$this->actingAs($user);
        $this->post(route('learn.premium.request'));
        $this->post(route('learn.premium.request'),['message'=>'A second note']);
        $this->assertSame(1,SupportTicket::count());
        $this->assertSame('I would like Premium access to the study chatbot and personalized revision modules. Please let me know the upgrade arrangements.',SupportTicket::firstOrFail()->message);
    }
    public function test_premium_page_shows_the_pending_request_instead_of_the_button(): void {
        $user=User::factory()->create(['is_active'=>true]);$this->actingAs($user);
        $this->post(route('learn.premium.request'));
        $this->get(route('learn.premium'))->assertOk()->assertSee('Your Premium request is with the admin team.')->assertDontSee('Message to the admin team');
    }
    public function test_premium_users_create_no_request(): void {
        $user=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);$this->actingAs($user);
        $this->post(route('learn.premium.request'))->assertRedirect(route('learn.premium'));
        $this->assertSame(0,SupportTicket::count());
    }
}
