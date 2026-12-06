<?php
namespace Tests\Feature;
use App\Models\{ClassPackage,DrivingLesson,DrivingSchool,LessonBooking,LessonVehicle,PremiumPayment,SchoolLessonPayment,SchoolMembership,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan,Cache,DB,Http};
use Illuminate\Support\Str;
use Tests\TestCase;
class MediumPaymentsFixTest extends TestCase {
    use RefreshDatabase;
    private function packageSchool(string $mode,int $price):array {
        $school=DrivingSchool::create(['name'=>'Package School','status'=>'Approved','booking_mode'=>$mode,'package_14_price_paisa'=>$price]);
        $instructor=User::factory()->create(['is_active'=>true]);
        $owner=User::factory()->create(['is_active'=>true]);
        $learner=User::factory()->create(['is_active'=>true]);
        SchoolMembership::create(['driving_school_id'=>$school->id,'user_id'=>$instructor->id,'role'=>'Instructor']);
        SchoolMembership::create(['driving_school_id'=>$school->id,'user_id'=>$owner->id,'role'=>'Owner']);
        SchoolMembership::create(['driving_school_id'=>$school->id,'user_id'=>$learner->id,'role'=>'Student','enrollment_status'=>'Active']);
        LessonVehicle::create(['driving_school_id'=>$school->id,'instructor_id'=>$instructor->id,'name'=>'Car','registration'=>'PKG-'.random_int(1000,999999),'transmission'=>'Manual']);
        return [$school,$learner,$instructor,$owner];
    }
    private function bookPackage(User $learner,DrivingSchool $school){
        return $this->actingAs($learner)->post('/learn/schools/'.$school->id.'/packages',[
            'days'=>14,'start_date'=>now('Asia/Kathmandu')->addDays(3)->toDateString(),
            'daily_time'=>'09:00','session_minutes'=>60]);
    }
    public function test_live_paid_package_is_blocked_unpaid():void {
        [$school,$learner]=$this->packageSchool('live',1500000);
        $this->bookPackage($learner,$school)->assertSessionHasErrors('days');
        $this->assertSame(0,ClassPackage::count());
        $this->assertSame(0,DB::table('package_appointments')->count());
    }
    public function test_live_free_package_books_and_notifies_instructor_and_owner():void {
        [$school,$learner,$instructor,$owner]=$this->packageSchool('live',0);
        $this->bookPackage($learner,$school)->assertSessionHas('success');
        $this->assertSame('Active',ClassPackage::firstOrFail()->status);
        foreach([$learner,$instructor,$owner] as $user)
            $this->assertTrue(DB::table('school_notifications')->where('user_id',$user->id)
                ->where('kind','package')->exists(),'missing package notification for '.$user->id);
    }
    public function test_practice_paid_package_still_books():void {
        [$school,$learner,$instructor]=$this->packageSchool('practice',1500000);
        $this->bookPackage($learner,$school)->assertSessionHas('success');
        $this->assertSame('practice',ClassPackage::firstOrFail()->booking_mode);
        $this->assertFalse(DB::table('school_notifications')->where('user_id',$instructor->id)->exists());
    }
    private function schoolBooking(bool $checkout=true):array {
        config(['schools.payments_enabled'=>true,'schools.payments_live'=>false,'payments.khalti_key'=>'test-secret','payments.esewa_code'=>'EPAYTEST','payments.esewa_secret'=>'test-secret']);
        Http::preventStrayRequests();
        $user=User::factory()->create(['is_active'=>true]);$teacher=User::factory()->create(['is_active'=>true]);
        $school=DrivingSchool::create(['name'=>'Payment School','status'=>'Approved','booking_mode'=>'live']);
        $school->memberships()->create(['user_id'=>$teacher->id,'role'=>'Instructor']);
        $car=LessonVehicle::create(['driving_school_id'=>$school->id,'instructor_id'=>$teacher->id,'name'=>'Car','registration'=>'TEST-'.random_int(1000,999999),'transmission'=>'Manual']);
        $lesson=DrivingLesson::create(['lesson_vehicle_id'=>$car->id,'starts_at'=>now()->addDay(),'ends_at'=>now()->addDay()->addHour(),'price_npr'=>1500,'meeting_point'=>'School']);
        $booking=LessonBooking::create(['driving_lesson_id'=>$lesson->id,'learner_id'=>$user->id,'active_lesson_id'=>$lesson->id]);
        $payment=null;
        if($checkout){
            $this->actingAs($user)->post(route('learn.lesson-payment.checkout',$booking->id),['gateway'=>'khalti'])->assertRedirect();
            $payment=SchoolLessonPayment::where('lesson_booking_id',$booking->id)->firstOrFail();
        }
        return [$user,$booking,$payment];
    }
    private function backdate($model,int $hours):void {
        DB::table($model->getTable())->where('id',$model->id)->update(['created_at'=>now()->subHours($hours),'updated_at'=>now()->subHours($hours)]);
        $model->refresh();
    }
    public function test_school_verify_uses_stored_live_flag_after_flip_and_kill_switch():void {
        [$user,$booking,$p]=$this->schoolBooking();
        $p->update(['provider_id'=>'pidx-live','live'=>true]);
        config(['schools.payments_enabled'=>false,'schools.payments_live'=>false]);
        Http::fake(['*/epayment/lookup/'=>Http::response(['status'=>'Completed','pidx'=>'pidx-live','total_amount'=>150000,'transaction_id'=>'txn-live','refunded'=>false])]);
        $this->actingAs($user)->post(route('learn.lesson-payment.verify',$p->id))->assertSessionHas('success');
        $this->assertSame('Paid',$p->fresh()->status);
        Http::assertSent(fn($request)=>str_starts_with($request->url(),'https://khalti.com/'));
    }
    public function test_new_school_checkout_and_switch_stay_gated_but_resume_does_not_strand():void {
        [$user,$booking]=$this->schoolBooking(false);
        config(['schools.payments_enabled'=>false]);
        $this->actingAs($user)->post(route('learn.lesson-payment.checkout',$booking->id),['gateway'=>'khalti'])->assertStatus(422);
        $this->assertSame(0,SchoolLessonPayment::count());

        [$user2,$booking2,$p]=$this->schoolBooking();
        config(['schools.payments_enabled'=>false]);
        $this->actingAs($user2)->post(route('learn.lesson-payment.checkout',$booking2->id),['gateway'=>'esewa'])->assertStatus(422);
        $this->assertSame('khalti',$p->fresh()->gateway);
        $this->actingAs($user2)->post(route('learn.lesson-payment.checkout',$booking2->id),['gateway'=>'khalti'])
            ->assertRedirect(route('learn.lesson-payment.show',$p->id));
    }
    public function test_checkout_switch_updates_live_and_kept_attempt_verifies_in_its_environment():void {
        [$user,$booking,$p]=$this->schoolBooking();
        $p->update(['provider_id'=>'pidx-old','checkout_url'=>'https://test-pay.khalti.com/checkout/old','live'=>false]);
        config(['schools.payments_live'=>true]);
        $this->actingAs($user)->post(route('learn.lesson-payment.checkout',$booking->id),['gateway'=>'esewa'])->assertRedirect();
        $p=$p->fresh();
        $this->assertTrue($p->live);$this->assertSame('esewa',$p->gateway);
        $this->assertDatabaseHas('school_lesson_payment_attempts',['school_lesson_payment_id'=>$p->id,'gateway'=>'khalti','provider_id'=>'pidx-old','live'=>false,'amount_paisa'=>150000]);
        config(['schools.payments_enabled'=>false]);
        Http::fake(['*/api/epay/transaction/status/*'=>Http::response(['status'=>'PENDING']),
            '*/epayment/lookup/'=>Http::response(['status'=>'Completed','pidx'=>'pidx-old','total_amount'=>150000,'transaction_id'=>'txn-old','refunded'=>false])]);
        $this->actingAs($user)->post(route('learn.lesson-payment.verify',$p->id))->assertSessionHas('success');
        $p=$p->fresh();
        $this->assertSame('Paid',$p->status);$this->assertSame('khalti',$p->gateway);$this->assertFalse($p->live);
        Http::assertSent(fn($request)=>str_starts_with($request->url(),'https://dev.khalti.com/'));
    }
    public function test_double_paid_attempts_flag_second_for_refund_and_notify():void {
        $admin=User::factory()->create(['is_active'=>true,'role'=>'Admin']);
        [$user,$booking,$p]=$this->schoolBooking();
        $p->update(['provider_id'=>'pidx-old','checkout_url'=>'https://test-pay.khalti.com/checkout/old']);
        $this->actingAs($user)->post(route('learn.lesson-payment.checkout',$booking->id),['gateway'=>'esewa'])->assertRedirect();
        Http::fake(['*/api/epay/transaction/status/*'=>Http::response(['status'=>'COMPLETE','transaction_uuid'=>$p->id,'product_code'=>'EPAYTEST','total_amount'=>1500,'ref_id'=>'esewa-txn']),
            '*/epayment/lookup/'=>Http::response(['status'=>'Completed','pidx'=>'pidx-old','total_amount'=>150000,'transaction_id'=>'khalti-txn','refunded'=>false])]);
        $this->actingAs($user)->post(route('learn.lesson-payment.verify',$p->id))->assertSessionHas('success');
        $this->assertSame('Paid',$p->fresh()->status);
        $attempt=$p->attempts()->firstOrFail();
        $this->assertSame('RefundRequested',$attempt->status);
        $this->assertSame('khalti-txn',$attempt->transaction_id);
        $this->assertNotNull($attempt->refund_requested_at);
        $this->assertTrue(DB::table('school_notifications')->where('user_id',$user->id)->where('message','like','%second payment%')->exists());
        $this->assertTrue(DB::table('school_notifications')->where('user_id',$admin->id)->where('message','like','%duplicate%')->exists());
        $this->assertTrue(DB::table('audit_logs')->where('event','school.duplicate_payment_refund_requested')->exists());
        $count=DB::table('school_notifications')->count();
        $this->actingAs($user)->post(route('learn.lesson-payment.verify',$p->id))->assertSessionHas('success');
        $this->assertSame($count,DB::table('school_notifications')->count());
        // Admin records the completed merchant refund for the attempt.
        $this->actingAs($admin)->get(route('admin.school-payments'))->assertOk()->assertSee('Duplicate payment flagged for refund');
        $this->actingAs($admin)->post(route('admin.school-payments.attempt-refund',$attempt->id),
            ['refund_reference'=>'dup-refund-1','confirmed'=>true])->assertRedirect();
        $attempt=$attempt->fresh();
        $this->assertSame('Refunded',$attempt->status);$this->assertNotNull($attempt->refunded_at);
        $this->assertSame('Paid',$p->fresh()->status);
    }
    public function test_checkout_switch_and_start_share_the_booking_lock():void {
        [$user,$booking,$p]=$this->schoolBooking();
        $p->update(['provider_id'=>'pidx-keep','checkout_url'=>'https://test-pay.khalti.com/checkout/keep']);
        $lock=Cache::lock('school-checkout-booking-'.$booking->id,40);
        $this->assertTrue($lock->acquire());
        try {
            $this->actingAs($user)->post(route('learn.lesson-payment.checkout',$booking->id),['gateway'=>'esewa'])
                ->assertSessionHas('error');
            $this->actingAs($user)->post(route('learn.lesson-payment.start',$p->id))->assertSessionHas('error');
        } finally { $lock->release(); }
        $p=$p->fresh();
        $this->assertSame('khalti',$p->gateway);$this->assertSame('pidx-keep',$p->provider_id);
        $this->assertSame(0,$p->attempts()->count());
        Http::assertNothingSent();
    }
    private function premiumPayment(User $user,array $attrs):PremiumPayment {
        return PremiumPayment::create(array_merge(['id'=>(string)Str::uuid(),'user_id'=>$user->id,
            'gateway'=>'khalti','live'=>false,'amount_paisa'=>50000,'access_days'=>0],$attrs));
    }
    public function test_stale_manual_premium_expires_and_reference_can_be_resubmitted():void {
        config(['payments.amount_paisa'=>50000,'payments.lifetime'=>true,'payments.manual.enabled'=>true,
            'payments.manual.demo'=>true,'payments.manual.esewa_id'=>'ESEWA-1','payments.manual.khalti_id'=>null,'payments.manual.bank_details'=>null]);
        $user=User::factory()->create(['is_active'=>true]);
        $old=$this->premiumPayment($user,['gateway'=>'manual','live'=>true,'provider_id'=>'REF-OLD','manual_method'=>'esewa']);
        $this->backdate($old,8*24);
        $fresh=$this->premiumPayment(User::factory()->create(['is_active'=>true]),['gateway'=>'manual','provider_id'=>'REF-FRESH']);
        Artisan::call('payments:expire-pending');
        $this->assertSame('Expired',$old->fresh()->status);
        $this->assertNull($old->fresh()->provider_id);
        $this->assertNotNull($old->fresh()->expired_at);
        $this->assertSame('Pending',$fresh->fresh()->status);
        $this->actingAs($user)->post(route('learn.payments.manual'),
            ['method'=>'esewa','sender_name'=>'Test','sender'=>'9800000001','reference'=>'REF-OLD'])->assertRedirect();
        $this->assertSame(1,PremiumPayment::where('user_id',$user->id)->where('status','Pending')->count());
    }
    public function test_stale_gateway_premium_is_verified_before_expiry():void {
        config(['payments.enabled'=>false,'payments.live'=>true,'payments.amount_paisa'=>50000,'payments.lifetime'=>true,
            'payments.khalti_key'=>'test-secret','payments.esewa_code'=>'EPAYTEST','payments.esewa_secret'=>'test-secret']);
        Http::preventStrayRequests();
        $paidUser=User::factory()->create(['is_active'=>true]);
        $paid=$this->premiumPayment($paidUser,['provider_id'=>'pidx-paid','live'=>true]);
        $this->backdate($paid,25);
        $unpaid=$this->premiumPayment(User::factory()->create(['is_active'=>true]),
            ['gateway'=>'esewa','merchant'=>'EPAYTEST']);
        $this->backdate($unpaid,25);
        $fresh=$this->premiumPayment(User::factory()->create(['is_active'=>true]),['provider_id'=>'pidx-fresh']);
        Http::fake(['*/epayment/lookup/'=>Http::response(['status'=>'Completed','pidx'=>'pidx-paid','total_amount'=>50000,'transaction_id'=>'txn-paid','refunded'=>false]),
            '*/api/epay/transaction/status/*'=>Http::response(['status'=>'PENDING'])]);
        Artisan::call('payments:expire-pending');
        $this->assertSame('Paid',$paid->fresh()->status);
        $this->assertTrue($paidUser->fresh()->hasPremium());
        $this->assertSame('Expired',$unpaid->fresh()->status);
        $this->assertSame('Pending',$fresh->fresh()->status);
    }
    public function test_stale_school_payment_expires_only_when_unpaid_and_can_restart():void {
        [$user,$booking,$p]=$this->schoolBooking();
        $p->update(['provider_id'=>'pidx-stale','checkout_url'=>'https://test-pay.khalti.com/checkout/stale']);
        $this->backdate($p,25);
        Http::fake(['*/epayment/lookup/'=>Http::response(['status'=>'Pending','pidx'=>'pidx-stale'])]);
        Artisan::call('payments:expire-pending');
        $this->assertSame('Expired',$p->fresh()->status);
        $this->assertNotNull($p->fresh()->expired_at);
        // Restarting revives the same row and keeps the old attempt.
        $this->actingAs($user)->post(route('learn.lesson-payment.checkout',$booking->id),['gateway'=>'esewa'])
            ->assertRedirect(route('learn.lesson-payment.show',$p->id));
        $p=$p->fresh();
        $this->assertSame('Pending',$p->status);$this->assertSame('esewa',$p->gateway);$this->assertNull($p->provider_id);
        $this->assertDatabaseHas('school_lesson_payment_attempts',['school_lesson_payment_id'=>$p->id,'gateway'=>'khalti','provider_id'=>'pidx-stale']);
    }
    public function test_stale_school_payment_that_is_paid_is_not_expired():void {
        [$user,$booking,$p]=$this->schoolBooking();
        $p->update(['provider_id'=>'pidx-paid']);
        $this->backdate($p,25);
        Http::fake(['*/epayment/lookup/'=>Http::response(['status'=>'Completed','pidx'=>'pidx-paid','total_amount'=>150000,'transaction_id'=>'txn-paid','refunded'=>false])]);
        Artisan::call('payments:expire-pending');
        $this->assertSame('Paid',$p->fresh()->status);
        $this->assertNull($p->fresh()->expired_at);
    }
    public function test_expired_school_payment_can_still_verify_late_payment():void {
        [$user,$booking,$p]=$this->schoolBooking();
        $p->update(['provider_id'=>'pidx-late','status'=>'Expired','expired_at'=>now()]);
        Http::fake(['*/epayment/lookup/'=>Http::response(['status'=>'Completed','pidx'=>'pidx-late','total_amount'=>150000,'transaction_id'=>'txn-late','refunded'=>false])]);
        $this->actingAs($user)->post(route('learn.lesson-payment.verify',$p->id))->assertSessionHas('success');
        $this->assertSame('Paid',$p->fresh()->status);
        $this->assertNull($p->fresh()->expired_at);
    }
}
