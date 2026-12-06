<?php
namespace Tests\Feature;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class PublicDataDeletionTest extends TestCase
{
    use RefreshDatabase;
    public function test_guest_can_request_deletion_without_account_disclosure(): void
    {
        $user=User::factory()->create(['email'=>'learner@example.test','is_active'=>true]);
        $this->get('/learn/data-deletion')->assertOk()->assertSee('Request data deletion');
        $this->get('/learn/privacy')->assertOk()->assertSee(route('learn.data-deletion'),false);
        // Existing and unknown emails get the identical response, and
        // neither request is linked to an account.
        foreach (['Learner@Example.Test','unknown@example.test'] as $email) {
            $this->post('/learn/data-deletion',['email'=>$email,'details'=>'Delete my account and learning data.'])
                ->assertRedirect(route('learn.data-deletion'))->assertSessionHas('success');
        }
        $this->assertSame(2,SupportTicket::where('type','Data deletion')->count());
        $this->assertSame(0,SupportTicket::where('user_id',$user->id)->count());
        $this->assertDatabaseHas('support_tickets',['user_id'=>null,'requester_email'=>'learner@example.test','status'=>'New']);
        $this->assertNotNull($user->fresh());
    }
    public function test_validation_and_rate_limit(): void
    {
        $this->post('/learn/data-deletion',['email'=>'not-an-email','details'=>''])
            ->assertSessionHasErrors(['email','details']);
        $this->post('/learn/data-deletion',['email'=>'a@example.test','details'=>'x','website'=>'spam'])
            ->assertSessionHasErrors('website');
        // The 3/hour limit also counts the two failed attempts above.
        $this->post('/learn/data-deletion',['email'=>'user@example.test','details'=>'Delete.'])->assertRedirect();
        $this->post('/learn/data-deletion',['email'=>'fourth@example.test','details'=>'Delete.'])->assertStatus(429);
    }
    public function test_admin_sees_public_request_as_unverified(): void
    {
        $ticket=SupportTicket::create(['user_id'=>null,'requester_email'=>'gone@example.test','type'=>'Data deletion','subject'=>'Data deletion request','message'=>'Delete everything.','status'=>'New']);
        $admin=User::factory()->create(['role'=>'Admin','is_active'=>true]);
        $this->actingAs($admin)->get('/admin/support')->assertOk()->assertSee('gone@example.test');
        $this->actingAs($admin)->get('/admin/support/'.$ticket->id)->assertOk()
            ->assertSee('Public request (unverified)')->assertSee('Verify identity by email');
        $this->actingAs($admin)->get('/admin/support?type=Data%20deletion')->assertOk()->assertSee('gone@example.test');
    }
    public function test_nepali_page(): void
    {
        $this->withSession(['learner_locale'=>'ne'])->get('/learn/data-deletion')->assertOk()->assertSee('डेटा मेटाउन अनुरोध गर्नुहोस्');
    }
}
