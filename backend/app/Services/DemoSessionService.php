<?php
namespace App\Services;
use App\Models\{DemoSession,DrivingLesson,DrivingSchool,LearnerPracticeAttempt,LearnerReviewItem,LessonBooking,LessonVehicle,Question,SchoolMembership,User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;

/** Per-visitor demo graph. The browser cookie holds an unguessable
 * token; only its SHA-256 hash is stored. All five role accounts and
 * the cloned school belong to one session, expire after 24 hours,
 * and are cascade-deleted together. The public sourced school row is
 * never edited: the clone copies sourced identity fields only. */
class DemoSessionService {
 public const COOKIE='demo_session';
 public const ROLES=[
  'learner'=>['label'=>'Learner','try'=>'Try practice, mistakes and booking a sample course.'],
  'premium'=>['label'=>'Premium learner','try'=>'Try Premium revision and the capped AI study assistant.'],
  'owner'=>['label'=>'School owner','try'=>'Try seeing learner bookings and managing the sample school.'],
  'instructor'=>['label'=>'Instructor','try'=>'Try your sample courses, car and booked learners.'],
  'admin'=>['label'=>'Read-only Admin','try'=>'Try the admin dashboard without changing real data.'],
 ];
 public static function roleLabel(?string $role): string { return self::ROLES[$role]['label'] ?? 'Learner'; }

 public function fromRequest(Request $request): ?DemoSession {
  $token=$request->cookie(self::COOKIE);
  if (!is_string($token) || strlen($token)<32) return null;
  $session=DemoSession::where('token_hash',hash('sha256',$token))->first();
  if (!$session || $session->isExpired()) return null;
  return $session;
 }
 /** @return array{0:DemoSession,1:string,2:bool} session, raw token, created */
 public function resolve(Request $request): array {
  $existing=$this->fromRequest($request);
  if ($existing && $existing->users()->count()>=5) return [$existing,(string)$request->cookie(self::COOKIE),false];
  if ($existing) {
   // Incomplete graph (interrupted seed/reset): replace it under
   // its row lock so a second tab cannot delete the fresh graph
   // this request is about to create or resurrect the partial one.
   DB::transaction(function() use($existing){
    $locked=DemoSession::whereKey($existing->id)->lockForUpdate()->first();
    if ($locked && $locked->users()->count()<5) { $this->clearAuthIfInGraph($locked); $locked->delete(); }
   });
   // Another tab may have completed the graph meanwhile; reuse it.
   $existing=$this->fromRequest($request);
   if ($existing && $existing->users()->count()>=5) return [$existing,(string)$request->cookie(self::COOKIE),false];
  } else {
   // Expired graph for this cookie: delete it now instead of
   // leaving its users/school behind until the hourly prune.
   $raw=$request->cookie(self::COOKIE);
   if (is_string($raw) && strlen($raw)>=32) {
    DemoSession::where('token_hash',hash('sha256',$raw))
     ->where('expires_at','<=',now())->get()
     ->each(function($expired){ $this->clearAuthIfInGraph($expired); $expired->delete(); });
   }
  }
  $token=Str::random(64);
  $session=DB::transaction(function() use($token){
   $source=DrivingSchool::where('status','Approved')->whereNull('demo_session_id')->orderBy('id')->first();
   $session=DemoSession::create(['token_hash'=>hash('sha256',$token),'source_school_id'=>$source?->id,
    'expires_at'=>now()->addHours(24)]);
   $this->seed($session,$source);
   return $session->fresh();
  });
  return [$session,$token,true];
 }
 /** If the signed-in user belongs to a graph about to be deleted,
  * sign them out first: seeding the replacement graph writes audit
  * rows with auth()->id() as actor, and a deleted actor breaks the
  * audit foreign key (simultaneous reset / expired re-entry 500). */
 private function clearAuthIfInGraph(DemoSession $session): void {
  $user=auth()->user();
  if ($user && (int)($user->demo_session_id ?? 0)===(int)$session->id) auth()->logout();
 }
 public function cookie(string $token, DemoSession $session, Request $request) {
  $minutes=max(1,(int)now()->diffInMinutes($session->expires_at,false));
  return cookie(self::COOKIE,$token,$minutes,'/',null,$request->isSecure(),true,false,'lax');
 }
 public function reset(DemoSession $session): DemoSession {
  return DB::transaction(function() use($session){
   // Serialize simultaneous resets (two tabs): the second reset
   // waits, then re-seeds the graph the first one left, instead of
   // both seeding into one session (duplicate users/schools).
   $session=DemoSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
   if ($session->isExpired()) {
    throw new \RuntimeException('This demo copy has expired. Start a fresh demo.');
   }
   $sourceId=$session->source_school_id;
   $this->clearAuthIfInGraph($session);
   // Cascade removes users, clone school, memberships, vehicle,
   // lessons and bookings. Keep token + original expiry.
   $session->users()->delete();
   if ($session->school_id) DrivingSchool::whereKey($session->school_id)->delete();
   $session->forceFill(['school_id'=>null])->save();
   $source=$sourceId ? DrivingSchool::whereKey($sourceId)->whereNull('demo_session_id')->first()
    : DrivingSchool::where('status','Approved')->whereNull('demo_session_id')->orderBy('id')->first();
   $session->forceFill(['source_school_id'=>$source?->id])->save();
   $this->seed($session,$source);
   return $session->fresh();
  });
 }
 public function pruneExpired(): int {
  $count=0;
  DemoSession::where('expires_at','<=',now())->each(function($s) use(&$count){$s->delete();$count++;});
  // Legacy one-click demo users now share the same 24-hour rule.
  User::where('is_demo',true)->whereNull('demo_session_id')->where('created_at','<',now()->subHours(24))->delete();
  return $count;
 }
 private function makeUser(DemoSession $session,string $key,string $role,string $name,string $passwordHash): User {
  return User::create(['name'=>$name,'email'=>'demo-'.Str::lower(Str::random(16)).'@demo.learntodrive.invalid',
   'password'=>$passwordHash,'role'=>$role,'is_demo'=>true,'demo_session_id'=>$session->id,
   'demo_role'=>$key,'is_active'=>true,'profileImage'=>'','phoneNumber'=>'','email_verified_at'=>now(),
   'licence_category'=>'A/K','exam_date'=>now()->addDays(21)->toDateString()]);
 }
 private function seed(DemoSession $session, ?DrivingSchool $source): void {
  // One bcrypt hash of an unknown random password, shared by the
  // five demo accounts: nobody signs in to them by password (entry
  // is the one-click session), and hashing five times was most of
  // the demo-login wait on the small production instance.
  $passwordHash=Hash::make(Str::random(48));
  $users=[
   'learner'=>$this->makeUser($session,'learner','User','Demo Learner',$passwordHash),
   'premium'=>$this->makeUser($session,'premium','PremiumUser','Demo Premium Learner',$passwordHash),
   'owner'=>$this->makeUser($session,'owner','User','Demo School Owner',$passwordHash),
   'instructor'=>$this->makeUser($session,'instructor','User','Demo Instructor',$passwordHash),
   'admin'=>$this->makeUser($session,'admin','Admin','Demo Admin',$passwordHash),
  ];
  // One random draw for both learners instead of two full
  // inRandomOrder scans of the question bank.
  $questions=Question::where('status','Published')->servableInPractice()->inRandomOrder()->limit(30)->get();
  // A small bank (tests, fresh install) is shared by both rather
  // than leaving the Premium learner with no past attempts.
  $this->seedProgress($users['learner'],$questions->take(15));
  $this->seedProgress($users['premium'],$questions->count()>15 ? $questions->slice(15)->values() : $questions);
  if (!$source) return;
  $school=DrivingSchool::create([
   'name'=>$source->name,'address'=>$source->address,'phone'=>$source->phone,'email'=>$source->email,
   'status'=>'Approved','latitude'=>$source->latitude,'longitude'=>$source->longitude,
   'booking_mode'=>'practice','package_14_price_paisa'=>800000,'package_30_price_paisa'=>1500000,
   'class_seats'=>6,'class_start_time'=>$source->class_start_time,'class_end_time'=>$source->class_end_time,
   'class_breaks'=>$source->class_breaks,'source_name'=>$source->source_name,'source_url'=>$source->source_url,
   'last_verified_at'=>$source->last_verified_at,'demo_session_id'=>$session->id,'source_school_id'=>$source->id,
  ]);
  $session->forceFill(['school_id'=>$school->id])->save();
  foreach ([['owner','Owner'],['instructor','Instructor'],['premium','Student']] as [$key,$role]) {
   SchoolMembership::create(['driving_school_id'=>$school->id,'user_id'=>$users[$key]->id,'role'=>$role,'booking_mode'=>'practice']);
  }
  $vehicle=LessonVehicle::create(['driving_school_id'=>$school->id,'instructor_id'=>$users['instructor']->id,
   'name'=>'Suzuki Alto','registration'=>'DEMO'.$session->id.Str::upper(Str::random(4)),'transmission'=>'Manual']);
  // Non-overlapping sample courses: booked by learner, booked by
  // premium, and one available course for the learner to book.
  $base=now('Asia/Kathmandu')->addDays(2)->setTime(10,0)->utc();
  $lessons=[];
  foreach ([0,2,26] as $i=>$hours) {
   $start=$base->copy()->addHours($hours);
   if (Availability::instructorBusy($users['instructor']->id,$start,$start->copy()->addHour())
    || Availability::vehicleBusy($vehicle->id,$start,$start->copy()->addHour())) continue;
   $lessons[]=DrivingLesson::create(['lesson_vehicle_id'=>$vehicle->id,'starts_at'=>$start,
    'ends_at'=>$start->copy()->addHour(),'price_npr'=>1000,'meeting_point'=>$school->address ?: $school->name,
    'cancelled'=>false,'scenario_key'=>'demo-session-'.$i]);
  }
  if (isset($lessons[0])) LessonBooking::create(['driving_lesson_id'=>$lessons[0]->id,'active_lesson_id'=>$lessons[0]->id,
   'learner_id'=>$users['learner']->id,'status'=>'Booked','booking_mode'=>'practice']);
  if (isset($lessons[1])) LessonBooking::create(['driving_lesson_id'=>$lessons[1]->id,'active_lesson_id'=>$lessons[1]->id,
   'learner_id'=>$users['premium']->id,'status'=>'Booked','booking_mode'=>'practice']);
  DB::table('school_notifications')->insert([
   ['user_id'=>$users['owner']->id,'message'=>'Demo booking: Demo Learner booked a sample course.','kind'=>'booking','link'=>route('learn.school.dashboard'),'created_at'=>now(),'updated_at'=>now()],
   ['user_id'=>$users['instructor']->id,'message'=>'Demo booking: Demo Learner booked your sample course.','kind'=>'booking','link'=>route('learn.instructor.lessons'),'created_at'=>now(),'updated_at'=>now()],
  ]);
 }
 private function seedProgress(User $user, $questions): void {
  foreach ($questions->chunk(5) as $index=>$chunk) {
   $snapshot=$chunk->map(fn($q)=>['id'=>$q->id,'text'=>$q->question,
    'options'=>['A'=>$q->option1,'B'=>$q->option2,'C'=>$q->option3,'D'=>$q->option4],
    'correct'=>$q->correctOption,'explanation'=>$q->explanation,'image_url'=>$q->image_url,
    'image_alt'=>$q->image_url ? $q->imageAltText() : null])->values()->all();
   $answers=$chunk->mapWithKeys(fn($q,$i)=>[$q->id=>$i===0 ? ($q->correctOption==='A'?'B':'A') : $q->correctOption])->all();
   LearnerPracticeAttempt::create(['user_id'=>$user->id,'mode'=>$index===2?'mock':'practice',
    'questions'=>$snapshot,'answers'=>$answers,'score'=>max(0,$chunk->count()-1),
    'created_at'=>now()->subDays(2-$index),'expires_at'=>now()->subDays(2-$index)->addHour(),
    'completed_at'=>now()->subDays(2-$index)->addMinutes(10)]);
   $missed=$chunk->first();
   if ($missed) LearnerReviewItem::updateOrCreate(
    ['user_id'=>$user->id,'item_type'=>'question','item_id'=>$missed->id],
    ['interval_days'=>1,'due_at'=>now()->addDay(),'last_reviewed_at'=>now()->subDays(2-$index)]);
  }
 }
}
