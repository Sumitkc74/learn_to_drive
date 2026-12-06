<?php
namespace Tests\Feature;
use App\Models\{AuditLog,ClassPackage,DrivingLesson,DrivingSchool,LessonBooking,LessonVehicle,Notice,PackageSwapRequest,PremiumPayment,PrivateLessonRequest,SchoolMembership,User};
use App\Services\{LessonWaitlist,LocalBackup,PremiumGateway};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Http,Storage};
use Illuminate\Support\Str;
use Tests\TestCase;
class HighAuditFixesTest extends TestCase {
 use RefreshDatabase;
 private function school(string $mode='practice'): array {
  $owner=User::factory()->create(['is_active'=>true]);
  $instructor=User::factory()->create(['is_active'=>true]);
  $school=DrivingSchool::create(['name'=>'Nepal Driving Center','address'=>'Chabahil','status'=>'Approved','booking_mode'=>$mode,'enrollment_fee_paisa'=>10000]);
  SchoolMembership::create(['driving_school_id'=>$school->id,'user_id'=>$owner->id,'role'=>'Owner']);
  SchoolMembership::create(['driving_school_id'=>$school->id,'user_id'=>$instructor->id,'role'=>'Instructor']);
  $vehicle=LessonVehicle::create(['driving_school_id'=>$school->id,'instructor_id'=>$instructor->id,'name'=>'Alto','registration'=>'Ba 1','transmission'=>'Manual']);
  return [$school,$owner,$instructor,$vehicle];
 }
 private function lesson($vehicle,$cancelled=false): DrivingLesson {
  return DrivingLesson::create(['lesson_vehicle_id'=>$vehicle->id,'starts_at'=>now()->addDays(3)->setTime(9,0),'ends_at'=>now()->addDays(3)->setTime(10,0),'price_npr'=>1000,'meeting_point'=>'Chabahil','cancelled'=>$cancelled]);
 }
 public function test_private_accepted_cannot_be_cancelled_or_declined(): void {
  [$school,,$instructor,$vehicle]=$this->school(); $learner=User::factory()->create(['is_active'=>true]);
  $r=PrivateLessonRequest::create(['learner_id'=>$learner->id,'driving_school_id'=>$school->id,'instructor_id'=>$instructor->id,'lesson_vehicle_id'=>$vehicle->id,'starts_at'=>now()->addDays(3),'duration_minutes'=>60,'meeting_point'=>'Chabahil','status'=>'Accepted']);
  $this->actingAs($learner)->post(route('learn.private-lessons.cancel',$r->id))->assertUnprocessable();
  $this->actingAs($learner)->post(route('learn.private-lessons.decline-price',$r->id))->assertSessionHasErrors();
  $this->assertSame('Accepted',$r->fresh()->status);
 }
 public function test_waitlist_no_offer_for_booked_or_cancelled_lesson(): void {
  [,,,$vehicle]=$this->school(); $learner=User::factory()->create(['is_active'=>true]); $waiter=User::factory()->create(['is_active'=>true]);
  $lesson=$this->lesson($vehicle);
  LessonBooking::create(['driving_lesson_id'=>$lesson->id,'active_lesson_id'=>$lesson->id,'learner_id'=>$learner->id,'status'=>'Booked']);
  DB::table('lesson_waitlist')->insert(['driving_lesson_id'=>$lesson->id,'user_id'=>$waiter->id,'status'=>'Waiting','queued_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
  $this->assertFalse(LessonWaitlist::released($lesson->id));
  $lesson->update(['cancelled'=>true]); LessonBooking::query()->delete();
  $this->assertFalse(LessonWaitlist::released($lesson->id));
  $this->assertDatabaseHas('lesson_waitlist',['status'=>'Waiting']);
 }
 public function test_package_cancel_expires_pending_swap(): void {
  [$school]=$this->school(); $learner=User::factory()->create(['is_active'=>true]); $other=User::factory()->create(['is_active'=>true]);
  $package=ClassPackage::create(['driving_school_id'=>$school->id,'user_id'=>$learner->id,'days'=>14,'start_date'=>now()->addDays(5)->toDateString(),'daily_time'=>'09:00','session_minutes'=>60,'status'=>'Active','price_paisa'=>800000]);
  $swap=PackageSwapRequest::create(['requester_id'=>$other->id,'target_user_id'=>$learner->id,'driving_school_id'=>$school->id,'class_package_id'=>$package->id,'days'=>14,'start_date'=>now()->addDays(5)->toDateString(),'daily_time'=>'09:00','session_minutes'=>60,'status'=>'Pending']);
  $this->actingAs($learner)->post(route('learn.schools.packages.cancel',[$school->id,$package->id]))->assertRedirect();
  $this->assertSame('Expired',$swap->fresh()->status);
 }
 public function test_duplicate_lifetime_gateway_payment_recorded_for_refund(): void {
  config(['payments.lifetime'=>true,'payments.live'=>false,'payments.khalti_key'=>'k']);
  $user=User::factory()->create(['is_active'=>true,'premium_until'=>now()->addYears(100)]);
  PremiumPayment::create(['id'=>(string)Str::uuid(),'user_id'=>$user->id,'gateway'=>'khalti','live'=>false,'amount_paisa'=>50000,'access_days'=>0,'status'=>'Paid','provider_id'=>'p1','paid_at'=>now()]);
  $p=PremiumPayment::create(['id'=>(string)Str::uuid(),'user_id'=>$user->id,'gateway'=>'khalti','live'=>false,'amount_paisa'=>50000,'access_days'=>0,'status'=>'Pending','provider_id'=>'p2']);
  Http::fake(['*'=>Http::response(['status'=>'Completed','pidx'=>'p2','total_amount'=>50000,'transaction_id'=>'t2'])]);
  $this->assertFalse(app(PremiumGateway::class)->verify($p));
  $this->assertSame('RefundRequested',$p->fresh()->status);
  $this->assertSame('duplicate_lifetime',$p->fresh()->refund_status);
 }
 public function test_khalti_refund_retry_looks_up_before_refunding_again(): void {
  config(['payments.khalti_key'=>'k']);
  $user=User::factory()->create(['is_active'=>true,'premium_until'=>now()->addDays(30)]);
  $p=PremiumPayment::create(['id'=>(string)Str::uuid(),'user_id'=>$user->id,'gateway'=>'khalti','live'=>false,'amount_paisa'=>50000,'access_days'=>30,'status'=>'RefundRequested','refund_status'=>'unknown','provider_id'=>'p1','paid_at'=>now(),'access_until'=>now()->addDays(30)]);
  $p->forceFill(['updated_at'=>now()->subMinutes(11)])->saveQuietly();
  Http::fake(['*lookup*'=>Http::response(['status'=>'Completed','pidx'=>'p1','refunded'=>true])]);
  app(PremiumGateway::class)->refund($p);
  $this->assertSame('Refunded',$p->fresh()->status);
  Http::assertSentCount(1);
 }
 public function test_join_approve_live_paid_blocked_and_practice_premium_ends_on_flip(): void {
  [$school,$owner]=$this->school('live'); $learner=User::factory()->create(['is_active'=>true]);
  $joinId=DB::table('school_join_requests')->insertGetId(['driving_school_id'=>$school->id,'user_id'=>$learner->id,'status'=>'Pending','enrollment_fee_paisa'=>10000,'expires_at'=>now()->addDays(30),'created_at'=>now(),'updated_at'=>now()]);
  $this->actingAs($owner)->postJson('/api/school-centre/'.$school->id.'/join-approve',['request_id'=>$joinId])->assertUnprocessable();
  $this->assertDatabaseMissing('school_memberships',['user_id'=>$learner->id,'role'=>'Student']);
  $school->update(['booking_mode'=>'practice']);
  SchoolMembership::create(['driving_school_id'=>$school->id,'user_id'=>$learner->id,'role'=>'Student','enrollment_status'=>'Active','booking_mode'=>'practice']);
  $this->assertTrue($learner->fresh()->hasPremium());
  $school->update(['booking_mode'=>'live']);
  $this->assertFalse($learner->fresh()->hasPremium());
 }
 public function test_audit_pii_and_anonymize_paying_user(): void {
  $admin=User::factory()->create(['role'=>'Admin','is_active'=>true]);
  $user=User::factory()->create(['name'=>'Private Person','email'=>'private@example.com','phoneNumber'=>'9800000009','is_active'=>true]);
  $user->update(['name'=>'Private Person Two']);
  $log=AuditLog::where('subject_type','User')->where('subject_id',$user->id)->latest('id')->first();
  $this->assertStringNotContainsString('Private Person',json_encode([$log->subject_label,$log->old_values,$log->new_values]));
  PremiumPayment::create(['id'=>(string)Str::uuid(),'user_id'=>$user->id,'gateway'=>'manual','live'=>true,'amount_paisa'=>50000,'access_days'=>0,'status'=>'Paid','paid_at'=>now()]);
  $this->actingAs($admin)->delete(route('deleteUser',$user->id))->assertRedirect('/admin/users');
  $fresh=$user->fresh();
  $this->assertSame('Deleted user',$fresh->name); $this->assertNull($fresh->phoneNumber); $this->assertFalse((bool)$fresh->is_active);
  $this->assertDatabaseHas('premium_payments',['user_id'=>$user->id,'status'=>'Paid']);
 }
 public function test_must_change_password_redirects_to_settings(): void {
  $user=User::factory()->create(['is_active'=>true,'must_change_password'=>true]);
  $this->actingAs($user)->get(route('learn.lessons.bookings'))->assertRedirect(route('learn.settings'));
  $this->actingAs($user)->get(route('learn.settings'))->assertOk();
 }
 public function test_mfa_failure_counts_toward_lockout(): void {
  $user=User::factory()->create(['email'=>'mfa@example.com','password'=>bcrypt('password123'),'is_active'=>true,'mfa_secret'=>'JBSWY3DPEHPK3PXP']);
  for($i=0;$i<6;$i++) $this->postJson('/api/auth/login',['email'=>'mfa@example.com','password'=>'password123','mfa_code'=>'000000']);
  $this->postJson('/api/auth/login',['email'=>'mfa@example.com','password'=>'password123','mfa_code'=>'000000'])->assertStatus(429);
 }
 public function test_backup_fails_when_referenced_media_missing(): void {
  Storage::fake('public'); Storage::fake('protected-media'); Storage::fake('learning-content');
  DB::table('media')->insert(['model_type'=>User::class,'model_id'=>1,'uuid'=>(string)Str::uuid(),'collection_name'=>'default','name'=>'x','file_name'=>'missing.jpg','mime_type'=>'image/jpeg','disk'=>'public','conversions_disk'=>'public','size'=>1,'manipulations'=>'[]','custom_properties'=>'[]','generated_conversions'=>'[]','responsive_images'=>'[]','created_at'=>now(),'updated_at'=>now()]);
  $this->expectException(\RuntimeException::class);
  app(LocalBackup::class)->create();
 }
 public function test_notice_import_nepal_time_stored_utc(): void {
  $admin=User::factory()->create(['role'=>'Admin','is_active'=>true]);
  $csv="title,description,nepali_title,nepali_description,link,status,publish_at,expires_at\nTrial,Desc,शीर्षक,विवरण,,Draft,2026-09-15 09:00,2026-09-30 23:59\n";
  $file=UploadedFile::fake()->createWithContent('notices.csv',$csv);
  $this->actingAs($admin)->post(route('noticeImport.store'),['notice_file'=>$file])->assertRedirect();
  $notice=Notice::sole();
  $this->assertSame('2026-09-15 03:15:00',$notice->publish_at->format('Y-m-d H:i:s'));
 }
}
