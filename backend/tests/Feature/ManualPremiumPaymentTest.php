<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\{User,PremiumPayment,SupportTicket};
class ManualPremiumPaymentTest extends TestCase {
    use RefreshDatabase;
    protected function setUp():void {parent::setUp();config(['payments.enabled'=>false,'payments.live'=>true,'payments.amount_paisa'=>50000,'payments.days'=>0,'payments.lifetime'=>true,'payments.manual.enabled'=>true,'payments.manual.demo'=>true,'payments.manual.esewa_id'=>'ESEWA-OWNER-1','payments.manual.khalti_id'=>'KHALTI-OWNER-1','payments.manual.bank_details'=>'Test Bank, 1234567890']);}
    private function admin() {return User::factory()->create(['role'=>'Admin','is_active'=>true]);}
    private function submit($user,$over=[]) {return $this->actingAs($user)->post(route('learn.payments.manual'),array_merge(['method'=>'esewa','sender_name'=>'Sumit K C','sender'=>'9800000001','reference'=>'TXN-REF-1'],$over));}
    private function pending($user,$screenshotPath=null) {return PremiumPayment::create(['id'=>(string)Str::uuid(),'user_id'=>$user->id,'gateway'=>'manual','live'=>true,'amount_paisa'=>50000,'access_days'=>0,'provider_id'=>null,'manual_method'=>'esewa','manual_sender'=>'9800000001','manual_screenshot_path'=>$screenshotPath]);}
    public function test_manual_submit_creates_pending_payment_with_server_price():void {
        $user=User::factory()->create(['is_active'=>true]);
        $this->submit($user,['amount_paisa'=>1])->assertRedirect();
        $p=PremiumPayment::first();
        $this->assertSame('manual',$p->gateway);$this->assertSame('Pending',$p->status);$this->assertSame(50000,$p->amount_paisa);
        $this->assertSame(0,$p->access_days);$this->assertSame('TXN-REF-1',$p->provider_id);$this->assertSame('esewa',$p->manual_method);
        $this->assertSame('9800000001',$p->manual_sender);$this->assertSame('Sumit K C',$p->manual_sender_name);$this->assertFalse($p->live);
        $this->assertFalse($user->fresh()->hasPremium());
    }
    public function test_manual_submit_rejects_unconfigured_method_and_second_pending():void {
        $user=User::factory()->create(['is_active'=>true]);
        config(['payments.manual.bank_details'=>null]);
        $this->submit($user,['method'=>'bank'])->assertSessionHasErrors('method');
        $this->submit($user)->assertRedirect();
        $this->assertSame(1,PremiumPayment::count());
        $this->submit($user)->assertRedirect(route('learn.payments.show',PremiumPayment::first()));
        $this->assertSame(1,PremiumPayment::count());
    }
    public function test_manual_disabled_returns_503():void {
        $user=User::factory()->create(['is_active'=>true]);
        config(['payments.manual.enabled'=>false]);
        $this->submit($user)->assertStatus(503);
        $this->assertSame(0,PremiumPayment::count());
    }
    public function test_premium_page_shows_coming_soon_online_and_demo_payment_form():void {
        $user=User::factory()->create(['is_active'=>true]);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('coming soon')->assertSee('You can simulate a payment below.')->assertSee('Simulate a payment')
            ->assertDontSee('You can pay manually')->assertDontSee('Pay manually')->assertDontSee('we will look into a refund')
            ->assertSee('eSewa ID:')->assertSee('Demo only')
            ->assertSee('Simulate a Rs 500.00 payment. Choose a method and enter sample details.')->assertDontSee('to one of these accounts')
            ->assertSee('Submit demo payment')->assertDontSee('Submit manual payment')->assertSee('Pending admin review')
            ->assertDontSee('Pay with eSewa')->assertSee(route('learn.payments.manual'));
    }
    public function test_premium_page_never_shows_zero_price():void {
        $user=User::factory()->create(['is_active'=>true]);
        config(['payments.amount_paisa'=>0]);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('Premium pricing is not available right now.')
            ->assertDontSee('Simulate a payment')->assertDontSee('Submit demo payment')
            ->assertDontSee('NPR 0.00')->assertDontSee('eSewa ID:')->assertDontSee('ESEWA-OWNER-1');
    }
    public function test_premium_page_shows_configured_price():void {
        $user=User::factory()->create(['is_active'=>true]);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('Simulate a Rs 500.00 payment')->assertDontSee('Premium pricing is not available right now.');
    }
    public function test_real_payment_copy_shown_when_demo_off():void {
        $user=User::factory()->create(['is_active'=>true]);
        config(['payments.manual.demo'=>false]);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('contact the admin for Premium access below')->assertSee('Contact the admin to pay')
            ->assertSee('Contact the admin for Premium access: pay Rs 500.00 to one of these accounts, then submit your details below.')
            ->assertSee('Submit manual payment')->assertSee('we will look into a refund')
            ->assertDontSee('Simulate a payment')->assertDontSee('sample details')->assertDontSee('Submit demo payment')
            ->assertDontSee('Demo only');
    }
    public function test_only_real_details_are_offered_when_demo_off():void {
        $user=User::factory()->create(['is_active'=>true]);
        config(['payments.manual.demo'=>false,'payments.manual.esewa_id'=>'REAL-ESEWA-1','payments.manual.khalti_id'=>null,'payments.manual.bank_details'=>null]);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('REAL-ESEWA-1')->assertDontSee('Khalti ID:')->assertDontSee('Bank transfer:')
            ->assertDontSee('Demo only');
        $this->submit($user,['method'=>'khalti'])->assertSessionHasErrors('method');
    }
    public function test_manual_show_page_has_no_gateway_verify_button():void {
        $user=User::factory()->create(['is_active'=>true]);$p=$this->pending($user);
        $this->actingAs($user)->get(route('learn.payments.show',$p))->assertOk()
            ->assertSee('waiting for review')->assertDontSee('Check payment status');
    }
    public function test_admin_approve_grants_lifetime_premium_and_resolves_ticket():void {
        $admin=User::factory()->create(['role'=>'Admin','is_active'=>true]);
        $user=User::factory()->create(['is_active'=>true]);$p=$this->pending($user);
        $ticket=SupportTicket::create(['user_id'=>$user->id,'type'=>'Feature request','subject'=>'Premium upgrade request','status'=>'New','message'=>'Please upgrade me.']);
        $this->actingAs($admin)->post(route('admin.payments.manual-approve',$p))->assertRedirect();
        $this->assertSame('Paid',$p->fresh()->status);$this->assertNull($p->fresh()->transaction_id);
        $this->assertNotNull($p->fresh()->paid_at);$this->assertTrue($user->fresh()->hasPremium());
        $this->assertTrue($user->fresh()->premium_until->greaterThan(now()->addYears(90)));
        $this->assertSame('Resolved',$ticket->fresh()->status);
        $until=$user->fresh()->premium_until;
        $this->actingAs($admin)->post(route('admin.payments.manual-approve',$p))->assertSessionHas('error');
        $this->assertTrue($until->equalTo($user->fresh()->premium_until));
    }
    public function test_admin_reject_marks_rejected_without_premium():void {
        $admin=User::factory()->create(['role'=>'Admin','is_active'=>true]);
        $user=User::factory()->create(['is_active'=>true]);$p=$this->pending($user);
        $this->actingAs($admin)->post(route('admin.payments.manual-reject',$p),['reason'=>'Reference not found.'])->assertRedirect();
        $this->assertSame('Rejected',$p->fresh()->status);$this->assertSame('Reference not found.',$p->fresh()->review_note);
        $this->assertFalse($user->fresh()->hasPremium());
        $this->actingAs($user)->get(route('learn.payments.show',$p))->assertOk()->assertSee('not approved')->assertSee('Reference not found.');
    }
    public function test_non_admin_cannot_approve_or_reject_manual():void {
        $user=User::factory()->create(['is_active'=>true]);$p=$this->pending($user);
        $this->actingAs($user)->post(route('admin.payments.manual-approve',$p))->assertForbidden();
        $this->actingAs($user)->post(route('admin.payments.manual-reject',$p))->assertForbidden();
        $this->assertSame('Pending',$p->fresh()->status);
    }
    public function test_premium_auto_verify_skips_manual_payments():void {
        $user=User::factory()->create(['is_active'=>true]);$this->pending($user);
        Http::fake();
        $this->actingAs($user)->get(route('learn.premium'))->assertOk();
        Http::assertNothingSent();
        $this->assertSame('Pending',PremiumPayment::first()->status);
    }
    public function test_screenshot_upload_is_stored_on_the_private_disk():void {
        Storage::fake('learning-content');
        $user=User::factory()->create(['is_active'=>true]);
        $this->submit($user,['screenshot'=>UploadedFile::fake()->create('proof.jpg',100,'image/jpeg')])->assertRedirect();
        $p=PremiumPayment::first();
        $this->assertNotNull($p->manual_screenshot_path);
        Storage::disk('learning-content')->assertExists($p->manual_screenshot_path);
    }
    public function test_non_image_screenshot_is_rejected():void {
        $user=User::factory()->create(['is_active'=>true]);
        $this->submit($user,['screenshot'=>UploadedFile::fake()->create('proof.pdf',100,'application/pdf')])->assertSessionHasErrors('screenshot');
        $this->assertSame(0,PremiumPayment::count());
    }
    public function test_admin_can_view_the_screenshot_and_learner_cannot():void {
        Storage::fake('learning-content');
        $path='manual-payment-proofs/test-proof.jpg';
        Storage::disk('learning-content')->put($path,'fake-image-bytes');
        $user=User::factory()->create(['is_active'=>true]);$p=$this->pending($user,$path);
        $this->actingAs($this->admin())->get(route('admin.payments.screenshot',$p))->assertOk();
        $this->actingAs($user)->get(route('admin.payments.screenshot',$p))->assertForbidden();
    }
    public function test_approve_deletes_the_screenshot():void {
        Storage::fake('learning-content');
        $path='manual-payment-proofs/test-proof.jpg';
        Storage::disk('learning-content')->put($path,'fake-image-bytes');
        $user=User::factory()->create(['is_active'=>true]);$p=$this->pending($user,$path);
        $this->actingAs($this->admin())->post(route('admin.payments.manual-approve',$p))->assertRedirect();
        Storage::disk('learning-content')->assertMissing($path);
        $this->assertNull($p->fresh()->manual_screenshot_path);
        $this->assertSame('Paid',$p->fresh()->status);
    }
    public function test_reject_deletes_the_screenshot():void {
        Storage::fake('learning-content');
        $path='manual-payment-proofs/test-proof.jpg';
        Storage::disk('learning-content')->put($path,'fake-image-bytes');
        $user=User::factory()->create(['is_active'=>true]);$p=$this->pending($user,$path);
        $this->actingAs($this->admin())->post(route('admin.payments.manual-reject',$p),['reason'=>'No match'])->assertRedirect();
        Storage::disk('learning-content')->assertMissing($path);
        $this->assertNull($p->fresh()->manual_screenshot_path);
        $this->assertSame('Rejected',$p->fresh()->status);
    }
}
