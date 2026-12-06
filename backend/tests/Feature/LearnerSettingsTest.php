<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LearnerSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_require_an_active_account(): void
    {
        $this->get('/learn/settings')->assertRedirect(route('learn.login'));
        $this->patch('/learn/settings/profile',[])->assertRedirect(route('learn.login'));
        $this->actingAs(User::factory()->create(['is_active'=>false]))->get('/learn/settings')->assertRedirect(route('learn.login'));
    }

    public function test_profile_is_owned_and_verification_resets_when_contact_details_change(): void
    {
        $user=User::factory()->create(['is_active'=>true,'phone_verified_at'=>now()]);
        $other=User::factory()->create();
        $this->actingAs($user)->get('/learn/settings')->assertOk()->assertSee('Save full name');
        $data=['name'=>'New name','email'=>'updated@example.test','phoneNumber'=>'9800000000','current_password'=>'password','role'=>'Admin','id'=>$other->id];
        $this->patch('/learn/settings/profile',$data)->assertRedirect(route('learn.settings'));
        $this->assertSame('User',$user->fresh()->role);
        $this->assertSame('updated@example.test',$user->fresh()->email);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertNull($user->fresh()->phone_verified_at);
        $this->assertSame($other->email,$other->fresh()->email);
    }

    public function test_email_change_requires_password_and_unique_email(): void
    {
        $user=User::factory()->create(['is_active'=>true]);
        $other=User::factory()->create();
        $this->actingAs($user);
        $data=['name'=>$user->name,'email'=>'new@example.test','phoneNumber'=>$user->phoneNumber];
        $this->patch('/learn/settings/profile',$data)->assertSessionHasErrors('current_password');
        $data['current_password']='password';$data['email']=$other->email;
        $this->patch('/learn/settings/profile',$data)->assertSessionHasErrors('email');
        $this->assertSame($user->email,$user->fresh()->email);
    }

    public function test_password_change_checks_current_password_and_confirmation(): void
    {
        $user=User::factory()->create(['is_active'=>true]);$this->actingAs($user);
        $data=['current_password'=>'wrong','password'=>'new-password-123','password_confirmation'=>'new-password-123'];
        $this->put('/learn/settings/password',$data)->assertSessionHasErrors('current_password');
        $this->assertArrayNotHasKey('current_password',session()->getOldInput());
        $data['current_password']='password';$data['password_confirmation']='mismatch';
        $this->put('/learn/settings/password',$data)->assertSessionHasErrors('password');
        $data['password_confirmation']=$data['password'];
        $this->put('/learn/settings/password',$data)->assertRedirect(route('learn.settings'));
        $this->assertTrue(Hash::check($data['password'],$user->fresh()->password));
        $this->assertFalse(Hash::check('password',$user->fresh()->password));
    }

    public function test_phone_number_nudge_is_shown_until_phone_is_added_or_dismissed(): void
    {
        $user=User::factory()->create(['is_active'=>true,'phoneNumber'=>null]);
        $this->actingAs($user);

        $phoneFieldUrl=route('learn.settings',['edit'=>'phoneNumber']).'#edit-phoneNumber';
        $this->get(route('learn.account'))->assertOk()
            ->assertSee('Add your phone number')
            ->assertSee('Complete your profile by adding a phone number. You can also do this later in Account settings.')
            ->assertSee('href="'.$phoneFieldUrl.'"',false)
            ->assertSee('action="'.route('learn.settings.phone-number-nudge.dismiss').'"',false)
            ->assertSee('Not now');
        $this->get(route('learn.settings'))->assertOk()->assertSee('Add your phone number');
        $this->get($phoneFieldUrl)->assertOk()
            ->assertSee('<details class="settings-detail"  open >',false)
            ->assertSee('id="edit-phoneNumber"',false);
        $this->withSession(['learner_locale'=>'ne'])->get(route('learn.account'))->assertOk()
            ->assertSee('आफ्नो फोन नम्बर थप्नुहोस्')
            ->assertSee('फोन नम्बर थपेर आफ्नो प्रोफाइल पूरा गर्नुहोस्। यो पछि खाता सेटिङहरूमा पनि गर्न सक्नुहुन्छ।')
            ->assertSee('फोन नम्बर थप्नुहोस्')
            ->assertSee('अहिले होइन');

        $cookie='phone_number_nudge_dismissed_'.$user->id;
        $this->from(route('learn.account'))
            ->post(route('learn.settings.phone-number-nudge.dismiss'))
            ->assertRedirect(route('learn.account'))
            ->assertCookie($cookie,'1');
        $this->withCookie($cookie,'1')->get(route('learn.account'))->assertOk()
            ->assertDontSee('Add your phone number');
        $this->withCookie($cookie,'1')->get(route('learn.settings'))->assertOk()
            ->assertDontSee('Add your phone number');

        $user->forceFill(['phoneNumber'=>'9800000000'])->save();
        $this->get(route('learn.account'))->assertOk()->assertDontSee('Add your phone number');
        $this->get(route('learn.settings'))->assertOk()->assertDontSee('Add your phone number');
    }
}
