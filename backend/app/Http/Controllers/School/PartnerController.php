<?php
namespace App\Http\Controllers\School;

use App\Http\Controllers\Controller;
use App\Models\{AuditLog, DrivingSchool, PrivateLessonRequest, SchoolMembership, User, DrivingLesson};
use App\Support\SchoolMedia;
use App\Services\SchoolNotifications;
use App\Services\SchoolEnrollment;
use App\Support\NepalTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class PartnerController extends Controller
{
    private function respond(Request $r, string $message) {
        return $r->expectsJson() ? response()->json(['message'=>__($message)]) : back()->with('success',__($message));
    }
    public function index(Request $r) {
        $schools=$r->user()->schoolMemberships()->with('school')->get();
        // Proposed/declined rate fields are only for Owner/Manager of
        // that school; the model hides them by default.
        foreach($schools as $membership) {
            if(in_array($membership->role,['Owner','Manager'],true))
                $membership->school?->makeVisible(DrivingSchool::RATE_PROPOSAL_FIELDS);
        }
        $invitations=DB::table('school_invitations as i')->join('driving_schools as s','s.id','=','i.driving_school_id')
            ->where('i.user_id',$r->user()->id)->where('i.status','Pending')->where('i.expires_at','>',now())->where('s.status','Approved')
            ->select('i.id','i.role','s.name','i.expires_at')->get();
        foreach($invitations as $invite) $invite->expires_at_nepal=NepalTime::format($invite->expires_at,'d M Y H:i');
        $notifications=DB::table('school_notifications')->where('user_id',$r->user()->id)->latest('id')->paginate(20);
        foreach($notifications as $notice) $notice->created_at_nepal=NepalTime::format($notice->created_at,'d M Y H:i');
        $data = [
            'schools'=>$schools,
            'invitations'=>$invitations,
            'notifications'=>$notifications,
        ];
        return $r->expectsJson() ? response()->json(['data'=>$data]) : view('school.centre',$data);
    }
    public function apply(Request $r) {
        abort_if($r->user()->role === 'Admin',403);
        $data=$r->validate(['name'=>'required|string|max:160','address'=>'required|string|max:255','phone'=>'required|string|max:30','email'=>'required|email|max:255','logo'=>SchoolMedia::logoRules()]+SchoolMedia::galleryRules());
        DB::transaction(function()use($r,$data){
            User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();
            if($r->user()->schoolMemberships()->where('role','Owner')->whereHas('school',fn($q)=>$q->where('status','Pending'))->exists())
                throw ValidationException::withMessages(['name'=>__('You already have a pending school application.')]);
            $school=DrivingSchool::create($data+['status'=>'Pending']);
            $school->memberships()->create(['user_id'=>$r->user()->id,'role'=>'Owner']);
            SchoolMedia::attachLogo($school,$r->file('logo'));
            SchoolMedia::attachGallery($school,$r->file('gallery_images',[]),$r->file('gallery_videos',[]));
        });
        return $this->respond($r,'School application submitted for administrator review.');
    }
    public function invitation(Request $r,int $invitation) {
        $data=$r->validate(['decision'=>'required|in:accept,decline']);
        // Recheck eligibility at accept time, not only at invite time.
        abort_if($data['decision']==='accept' && ($r->user()->role==='Admin' || !$r->user()->is_active),403);
        $error=null;
        DB::transaction(function()use($r,$invitation,$data,&$error){
            $invite=DB::table('school_invitations')->where('user_id',$r->user()->id)->where('id',$invitation)->lockForUpdate()->first();
            abort_unless($invite && $invite->status==='Pending' && Carbon::parse($invite->expires_at)->isFuture(),404);
            $school=DrivingSchool::whereKey($invite->driving_school_id)->where('status','Approved')->lockForUpdate()->first();
            abort_unless($school,403);
            if($data['decision']==='accept') {
                $existing=SchoolMembership::where('driving_school_id',$school->id)->where('user_id',$r->user()->id)->lockForUpdate()->first();
                if($existing && $existing->role==='Owner') {
                    // Accepting must never silently demote the owner.
                    $error=__('You already own this school, so this invitation cannot change your role.');
                    DB::table('school_invitations')->where('id',$invite->id)->update(['status'=>'Declined','updated_at'=>now()]);
                    return;
                }
                // Apply the invited terms even when a membership already
                // exists (e.g. enrolled as Student, invited as
                // Instructor): firstOrCreate used to keep the old role
                // while marking the invitation Accepted.
                $wasInstructor=$existing && $existing->role==='Instructor';
                $wasActiveStudent=$existing && $existing->role==='Student' && $existing->isEnrollmentActive();
                // Never overwrite an active membership's booking_mode:
                // a practice enrollment accepted into a now-live school
                // stays practice instead of silently becoming a free
                // live enrollment (the paid live gate still applies to
                // becoming live).
                $bookingMode=$wasActiveStudent ? ($existing->booking_mode ?? 'practice')
                    : ($school->isPracticeBooking()?'practice':'live');
                $membership=SchoolMembership::updateOrCreate(
                    ['driving_school_id'=>$school->id,'user_id'=>$r->user()->id],
                    ['role'=>$invite->role,'enrollment_source'=>'school','enrollment_fee_paisa'=>0,
                     'booking_mode'=>$bookingMode,
                     'enrollment_status'=>$invite->role==='Student'?'Active':'Ended',
                     'enrollment_ends_at'=>$invite->role==='Student'?null:now()]);
                if($wasInstructor && $invite->role!=='Instructor') {
                    SchoolEnrollment::clearInstructorBatches($school->id,$r->user()->id);
                    SchoolEnrollment::cancelFutureInstructorHolds($school->id,$r->user()->id);
                }
                if($invite->role!=='Student') {
                    SchoolEnrollment::detachFutureBatches($school->id,$r->user()->id);
                    if($wasActiveStudent) SchoolEnrollment::cancelFutureLearnerHolds($school->id,$r->user()->id);
                }
                SchoolEnrollment::clearPending($school->id,$r->user()->id);
                SchoolEnrollment::notifyStaff($school->id,$r->user()->name.' accepted an invitation to join '.$school->name.' as '.$invite->role.'.',$r->user()->id);
            }
            DB::table('school_invitations')->where('id',$invite->id)->update(['status'=>$data['decision']==='accept'?'Accepted':'Declined','updated_at'=>now()]);
        });
        if($error) throw ValidationException::withMessages(['decision'=>$error]);
        return $this->respond($r,'Invitation updated.');
    }
    public function read(Request $r) {
        DB::table('school_notifications')->where('user_id',$r->user()->id)->whereNull('read_at')->update(['read_at'=>now()]);
        return $this->respond($r,'Notifications marked as read.');
    }
    private function membership(Request $r,int $school): SchoolMembership {
        return $r->user()->schoolMemberships()->where('driving_school_id',$school)
            ->whereHas('school',fn($q)=>$q->where('status','Approved'))->firstOrFail();
    }
    public function show(Request $r,int $school) {
        $member=$this->membership($r,$school); $isStaff=$member->role!=='Student';
        $isManager=in_array($member->role,['Owner','Manager'],true);
        SchoolEnrollment::expireStaleJoinRequests($school);
        $courses=DB::table('school_courses')->where('driving_school_id',$school)->orderBy('title')->get();
        // Instructors read only their own batches (and, through the
        // batch list, only their sessions/rosters/attendance);
        // Owner/Manager read all. Students still see batches to join.
        // leftJoin: a batch whose instructor was removed has none.
        $batches=DB::table('school_batches as b')->join('school_courses as c','c.id','=','b.school_course_id')
            ->leftJoin('users as u','u.id','=','b.instructor_id')->where('c.driving_school_id',$school)
            ->when($member->role==='Instructor',fn($q)=>$q->where('b.instructor_id',$r->user()->id))
            ->select('b.*','c.title as course_title','u.name as instructor_name')->orderByDesc('b.id')->get();
        $sessions=DB::table('school_class_sessions as s')->join('school_batches as b','b.id','=','s.school_batch_id')
            ->whereIn('b.id',$batches->pluck('id'))
            ->when(!$isStaff,fn($q)=>$q->whereExists(fn($x)=>$x->selectRaw('1')->from('school_batch_members as m')->whereColumn('m.school_batch_id','b.id')->where('m.user_id',$r->user()->id)))
            ->select('s.*','b.name as batch_name','b.instructor_id')->orderByDesc('s.starts_at')->paginate(30,['s.*','b.name as batch_name','b.instructor_id'],'session_page')->withQueryString();
        $sessionPages=$sessions; $sessions=$sessions->getCollection();
        $roster=DB::table('school_batch_members as m')->join('users as u','u.id','=','m.user_id')->whereIn('m.school_batch_id',$batches->pluck('id'))
            ->when(!$isStaff,fn($q)=>$q->where('m.user_id',$r->user()->id))->select('m.school_batch_id','m.user_id','u.name')->get();
        $attendance=DB::table('school_attendance')->whereIn('school_class_session_id',$sessions->pluck('id'))
            ->when(!$isStaff,fn($q)=>$q->where('user_id',$r->user()->id))->get();
        $staff=$isManager ? DrivingSchool::findOrFail($school)->memberships()->where('role','Instructor')->whereHas('user',fn($q)=>$q->where('is_active',true))->with('user:id,name')->get() : collect();
        $progress=collect();
        if($isStaff) $progress=DB::table('learner_practice_attempts as a')->join('school_memberships as m','m.user_id','=','a.user_id')->join('users as u','u.id','=','a.user_id')
            ->where('m.driving_school_id',$school)->where('m.role','Student')->where('m.share_progress',true)->whereNotNull('a.completed_at')
            ->when($member->role==='Instructor',fn($q)=>$q->whereExists(fn($x)=>$x->selectRaw('1')->from('school_batch_members as bm')->join('school_batches as b','b.id','=','bm.school_batch_id')->join('school_courses as c','c.id','=','b.school_course_id')->where('c.driving_school_id',$school)->where('b.instructor_id',$r->user()->id)->whereColumn('bm.user_id','m.user_id')))
            ->select('u.id','u.name')->selectRaw('COUNT(*) as completed_attempts')->groupBy('u.id','u.name')->get();
        $data=compact('member','courses','batches','sessions','roster','attendance','staff','progress');
        $data['session_pages']=['current_page'=>$sessionPages->currentPage(),'last_page'=>$sessionPages->lastPage()];
        $members=$isManager?DrivingSchool::findOrFail($school)->memberships()->where('role','!=','Owner')->with('user:id,name')->get():collect();
        $joinRequests=$isManager?DB::table('school_join_requests as j')->join('users as u','u.id','=','j.user_id')->where('j.driving_school_id',$school)->where('j.status','Pending')->select('j.id','j.user_id','u.name','j.created_at','j.expires_at','j.enrollment_fee_paisa')->orderBy('j.id')->get():collect();
        foreach($joinRequests as $joinRequest) $joinRequest->created_at_nepal=NepalTime::format($joinRequest->created_at,'d M Y H:i');
        $schoolModel=DrivingSchool::with('media')->findOrFail($school);
        if($isManager) $schoolModel->makeVisible(DrivingSchool::RATE_PROPOSAL_FIELDS);
        $rateProposal=$isManager && ($schoolModel->proposed_commission_percent!==null || $schoolModel->proposed_enrollment_fee_paisa!==null) ? $schoolModel : null;
        if(!$r->expectsJson()) $data+=compact('sessionPages','members');
        $privateLessonRequests = in_array($member->role, ['Owner', 'Manager'], true)
            ? PrivateLessonRequest::where('driving_school_id', $school)->with(['learner:id,name', 'instructor:id,name', 'vehicle:id,name,registration'])->orderByDesc('id')->limit(20)->get()
            : collect();
        $data+=compact('joinRequests','rateProposal','privateLessonRequests');
        $data['school']=$schoolModel;
        return $r->expectsJson() ? response()->json(['data'=>$data]) : view('school.partner',$data);
    }
    public function action(Request $r,int $school,string $action) {
        $member=$this->membership($r,$school);
        $actionError=null;
        DB::transaction(function()use($r,$school,$action,$member,&$actionError){
            // Batch join takes user -> school like the booking paths,
            // so a student joining a batch cannot deadlock against
            // their own lesson/package/private-request transaction
            // (which holds the user row and waits for the school).
            if($action==='join') User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();
            $schoolModel=DrivingSchool::whereKey($school)->lockForUpdate()->firstOrFail();
            // Recheck membership after acquiring the school lock.
            $member=$this->membership($r,$school);
            if($action==='consent') {
                $data=$r->validate(['share_progress'=>'required|boolean']);
                abort_unless($member->role==='Student',403);
                $member->forceFill($data)->save(); return;
            }
            if($action==='end-enrollment') {
                // A student can end their own enrolment; Owner/Manager
                // can end a student's. Ending detaches future batches
                // and stops Premium-while-enrolled immediately.
                if($member->role==='Student') $target=$member;
                elseif(in_array($member->role,['Owner','Manager'],true)) {
                    $d=$r->validate(['user_id'=>'required|integer']);
                    $target=SchoolMembership::where('driving_school_id',$school)->where('user_id',$d['user_id'])->where('role','Student')->lockForUpdate()->firstOrFail();
                } else abort(403);
                if(!$target->isEnrollmentActive()) return;
                $target->update(['enrollment_status'=>'Ended','enrollment_ends_at'=>now()]);
                SchoolEnrollment::detachFutureBatches($school,$target->user_id);
                // Future bookings/packages/private requests are
                // cancelled so the departed learner stops blocking
                // capacity (paid bookings move to RefundRequested).
                SchoolEnrollment::cancelFutureLearnerHolds($school,$target->user_id);
                if($target->user_id!==$r->user()->id)
                    SchoolNotifications::send($target->user_id,'Your enrollment at '.$schoolModel->name.' has ended.');
                else
                    SchoolEnrollment::notifyStaff($school,$r->user()->name.' ended their enrollment at '.$schoolModel->name.'.');
                AuditLog::create(['actor_id'=>$r->user()->id,'event'=>'school.end-enrollment','subject_type'=>DrivingSchool::class,'subject_id'=>$school,'subject_label'=>'School workflow','new_values'=>['member_user_id'=>$target->user_id]]);
                return;
            }
            if($action==='join') {
                $d=$r->validate(['batch_id'=>'required|integer']); abort_unless($member->role==='Student',403);
                abort_unless($member->isEnrollmentActive(),422,__('Your enrollment at this school has ended.'));
                // User row already locked before the school lock above.
                $batch=$this->batch($school,$d['batch_id']);
                abort_if($batch->closed || $batch->ends_on < now('Asia/Kathmandu')->toDateString(),422);
                if(DB::table('school_batch_members')->where('school_batch_id',$batch->id)->where('user_id',$r->user()->id)->exists()) return;
                foreach(DB::table('school_class_sessions')->where('school_batch_id',$batch->id)->where('cancelled',false)->where('ends_at','>',now())->get() as $session) {
                    if(\App\Models\LessonBooking::where('learner_id',$r->user()->id)->where('status','Booked')->whereHas('lesson',fn($q)=>$q->overlapping($session->starts_at,$session->ends_at))->exists())
                        throw ValidationException::withMessages(['batch_id'=>__('You already have a booking at this time.')]);
                    if(DB::table('school_class_sessions as s')->join('school_batch_members as m','m.school_batch_id','=','s.school_batch_id')->where('m.user_id',$r->user()->id)->where('s.cancelled',false)->where('s.starts_at','<',$session->ends_at)->where('s.ends_at','>',$session->starts_at)->exists()
                        || \App\Services\Availability::learnerBusy($r->user()->id,$session->starts_at,$session->ends_at))
                        throw ValidationException::withMessages(['batch_id'=>__('You already have a booking at this time.')]);
                }
                abort_if(DB::table('school_batch_members')->where('school_batch_id',$batch->id)->count()>=$batch->capacity,422,__('This batch is full.'));
                DB::table('school_batch_members')->insert(['school_batch_id'=>$batch->id,'user_id'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]); return;
            }
            abort_unless(in_array($member->role,['Owner','Manager','Instructor']),403);
            if(in_array($action,['invite','create-student','course','batch','batch-instructor','close-batch','role','transfer','join-approve','join-decline','rate-accept','rate-decline','logo','gallery','gallery-remove'])) abort_unless(in_array($member->role,['Owner','Manager']),403);
            switch($action) {
                case 'logo':
                    $d=$r->validate(['logo'=>SchoolMedia::logoRules(),'remove_logo'=>['nullable','boolean']]);
                    SchoolMedia::attachLogo($schoolModel,$r->file('logo'),(bool)($d['remove_logo']??false));
                    break;
                case 'gallery':
                    $d=$r->validate(SchoolMedia::galleryRules());
                    SchoolMedia::attachGallery($schoolModel,$r->file('gallery_images',[]),$r->file('gallery_videos',[]));
                    break;
                case 'gallery-remove':
                    $d=$r->validate(['media_id'=>['required','integer']]);
                    SchoolMedia::removeGalleryItems($schoolModel,[$d['media_id']]);
                    break;
                case 'rate-accept':
                case 'rate-decline':
                    // A proposed rate only applies once the school accepts
                    // it; it then governs future lessons and enrolments,
                    // never payments already recorded.
                    abort_unless($schoolModel->proposed_commission_percent!==null || $schoolModel->proposed_enrollment_fee_paisa!==null,404);
                    if($action==='rate-accept') {
                        // Snapshot a still-null agreed rate at its
                        // current effective (platform default) value so
                        // it stops following live config changes.
                        $updates=['commission_percent'=>$schoolModel->effectiveCommissionPercent(),
                            'enrollment_fee_paisa'=>$schoolModel->effectiveEnrollmentFeePaisa()];
                        if($schoolModel->proposed_commission_percent!==null)$updates['commission_percent']=$schoolModel->proposed_commission_percent;
                        if($schoolModel->proposed_enrollment_fee_paisa!==null)$updates['enrollment_fee_paisa']=$schoolModel->proposed_enrollment_fee_paisa;
                        $schoolModel->update($updates+['proposed_commission_percent'=>null,'proposed_enrollment_fee_paisa'=>null]);
                        break;
                    }
                    // Declining leaves the agreed rates untouched, but the
                    // platform needs to know it happened: record who declined,
                    // when, and why, so the admin can follow up.
                    $d=$r->validate(['reason'=>['nullable','string','max:500']]);
                    $before=$schoolModel->only(['proposed_commission_percent','proposed_enrollment_fee_paisa']);
                    $schoolModel->update(['proposed_commission_percent'=>null,'proposed_enrollment_fee_paisa'=>null,
                        'rates_declined_at'=>now(),'rates_declined_reason'=>$d['reason']??null,'rates_declined_by'=>$r->user()->id]);
                    AuditLog::create(['actor_id'=>$r->user()->id,'event'=>'school.rates-declined',
                        'subject_type'=>DrivingSchool::class,'subject_id'=>$school,'subject_label'=>$schoolModel->name,
                        'old_values'=>$before,'new_values'=>['declined_reason'=>$d['reason']??null]]);
                    break;
                case 'join-approve':
                case 'join-decline':
                    $d=$r->validate(['request_id'=>'required|integer']);
                    $join=DB::table('school_join_requests')->where('id',$d['request_id'])->where('driving_school_id',$school)->where('status','Pending')->lockForUpdate()->first();
                    abort_unless($join,404);
                    $schoolName=$schoolModel->name;
                    $expired=(isset($join->expires_at) && $join->expires_at && Carbon::parse($join->expires_at)->isPast())
                        || Carbon::parse($join->created_at)->lte(now()->subDays(30));
                    if($expired) {
                        DB::table('school_join_requests')->where('id',$join->id)->update(['status'=>'Expired','pending_key'=>null,'updated_at'=>now()]);
                        SchoolNotifications::send($join->user_id,'Your request to join '.$schoolName.' expired. Send a new request if you still want to join.');
                        $actionError=__('This join request has expired.');
                        break;
                    }
                    if($action==='join-decline') {
                        DB::table('school_join_requests')->where('id',$join->id)->update(['status'=>'Declined','pending_key'=>null,'updated_at'=>now()]);
                        SchoolNotifications::send($join->user_id,'Your request to join '.$schoolName.' was declined.');
                        break;
                    }
                    // Recheck the applicant is still eligible.
                    $applicant=User::whereKey($join->user_id)->lockForUpdate()->first();
                    if(!$applicant || !$applicant->is_active || $applicant->role==='Admin') {
                        $actionError=__('This applicant is no longer eligible to join as a student.');
                        break;
                    }
                    $existing=SchoolMembership::where('driving_school_id',$school)->where('user_id',$join->user_id)->lockForUpdate()->first();
                    if($existing && $existing->role==='Owner') {
                        $actionError=__('The school owner cannot be enrolled as a student.');
                        break;
                    }
                    // Apply the approved terms (fee snapshotted at
                    // request time) even if a membership already exists
                    // with a different role/fee.
                    $fee=$join->enrollment_fee_paisa ?? $schoolModel->effectiveEnrollmentFeePaisa();
                    $wasActiveStudent=$existing && $existing->role==='Student' && $existing->isEnrollmentActive();
                    // Only an already-live active enrollment bypasses
                    // the paid gate: an active practice membership must
                    // not be flipped to live for free by approval.
                    $wasLiveActiveStudent=$wasActiveStudent && !$existing->isPracticeBooking();
                    if(!$schoolModel->isPracticeBooking() && (int)$fee>0 && !$wasLiveActiveStudent) {
                        $actionError=__('Verified payment is required before live enrollment can be activated. Online enrollment payment is not available yet; contact the school.');
                        break;
                    }
                    $oldFee=$wasActiveStudent ? (int)$existing->enrollment_fee_paisa : 0;
                    $wasInstructor=$existing && $existing->role==='Instructor';
                    // Preserve an active membership's booking_mode
                    // instead of overwriting it with the school's
                    // current mode.
                    $bookingMode=$wasActiveStudent ? ($existing->booking_mode ?? 'practice')
                        : ($schoolModel->isPracticeBooking()?'practice':'live');
                    $membership=SchoolMembership::updateOrCreate(
                        ['driving_school_id'=>$school,'user_id'=>$join->user_id],
                        ['role'=>'Student','enrollment_source'=>'discovery','enrollment_fee_paisa'=>$fee,
                         'booking_mode'=>$bookingMode,
                         'enrollment_status'=>'Active','enrollment_ends_at'=>null]);
                    SchoolEnrollment::recordFee($membership,(int)$fee-$oldFee,'discovery');
                    if($wasInstructor) {
                        SchoolEnrollment::clearInstructorBatches($school,$join->user_id);
                        SchoolEnrollment::cancelFutureInstructorHolds($school,$join->user_id);
                    }
                    DB::table('school_join_requests')->where('id',$join->id)->update(['status'=>'Approved','pending_key'=>null,'updated_at'=>now()]);
                    SchoolEnrollment::clearPending($school,$join->user_id);
                    SchoolNotifications::send($join->user_id,'Your request to join '.$schoolName.' was approved. You are now a student.');
                    break;
                case 'create-student':
                    // Second way to add a student: the school creates the
                    // account itself, instead of inviting an existing one.
                    // The student signs in with this email and initial
                    // password, then changes it in Account settings. The
                    // account is a plain learner account (role User) that
                    // is a Student member of this school only — it cannot
                    // be used to create staff or admin accounts. If the
                    // email is already registered, validation fails and
                    // staff should use Invite instead.
                    // Normalize first and check uniqueness
                    // case-insensitively: a mixed-case duplicate must
                    // fail validation, not slip past unique:users,email
                    // and collide with the stored lowercase address.
                    if(is_string($r->input('email'))) $r->merge(['email'=>User::normalizeEmail($r->input('email'))]);
                    $d=$r->validate(['name'=>'required|string|max:100','email'=>'required|email|max:255','phoneNumber'=>'required|digits:10','password'=>'required|string|min:8|confirmed']);
                    if(User::emailTakenByAnother($d['email']))
                        throw ValidationException::withMessages(['email'=>__('validation.unique',['attribute'=>'email'])]);
                    $user=User::create(['name'=>$d['name'],'email'=>$d['email'],'phoneNumber'=>$d['phoneNumber'],'password'=>Hash::make($d['password']),'must_change_password'=>true,'role'=>'User','profileImage'=>'dist/img/avatar.png','is_active'=>true]);
                    SchoolMembership::create(['driving_school_id'=>$school,'user_id'=>$user->id,'role'=>'Student','enrollment_source'=>'school','enrollment_fee_paisa'=>0]);
                    SchoolNotifications::send($user->id,'You have been added as a student. Sign in with the account details your school gave you, then change your password in Account settings.'); break;
                case 'invite':
                    if(is_string($r->input('email'))) $r->merge(['email'=>User::normalizeEmail($r->input('email'))]);
                    $d=$r->validate(['email'=>'required|email|max:255','role'=>'required|in:Student,Instructor,Manager']);
                    if($d['role']==='Manager' && $member->role!=='Owner') throw ValidationException::withMessages(['role'=>__('Only the owner can invite managers.')]);
                    $user=User::whereRaw('LOWER(email) = ?',[$d['email']])->where('is_active',true)->where('role','!=','Admin')->orderBy('id')->first();
                    if(!$user || SchoolMembership::where('driving_school_id',$school)->where('user_id',$user->id)->exists()) throw ValidationException::withMessages(['email'=>__('Choose an active account that is not already a member.')]);
                    $existingInvite=DB::table('school_invitations')->where('driving_school_id',$school)->where('user_id',$user->id)->lockForUpdate()->first();
                    // Re-inviting with the same role while the invitation
                    // is still pending changes nothing: no duplicate
                    // notification and no expiry extension.
                    if($existingInvite && $existingInvite->status==='Pending' && $existingInvite->role===$d['role']
                        && Carbon::parse($existingInvite->expires_at)->isFuture()) break;
                    if($existingInvite) DB::table('school_invitations')->where('id',$existingInvite->id)
                        ->update(['role'=>$d['role'],'status'=>'Pending','expires_at'=>now()->addDays(7),'updated_at'=>now()]);
                    else DB::table('school_invitations')->insert(['driving_school_id'=>$school,'user_id'=>$user->id,'role'=>$d['role'],'status'=>'Pending','expires_at'=>now()->addDays(7),'created_at'=>now(),'updated_at'=>now()]);
                    SchoolNotifications::send($user->id,'A school invitation is waiting in your school centre.'); break;
                case 'role':
                case 'transfer':
                    abort_unless($member->role==='Owner',403);
                    $d=$r->validate(['user_id'=>'required|integer','role'=>$action==='role'?'required|in:Student,Instructor,Manager':'nullable']);
                    $target=SchoolMembership::where('driving_school_id',$school)->where('user_id',$d['user_id'])->whereHas('user',fn($q)=>$q->where('is_active',true)->where('role','!=','Admin'))->lockForUpdate()->firstOrFail();
                    abort_if($target->role==='Owner',422);
                    if($action==='transfer') {
                        abort_unless($target->role==='Manager',422);
                        $target->update(['role'=>'Owner','enrollment_status'=>'Ended','enrollment_ends_at'=>now()]);
                        $member->update(['role'=>'Manager']);
                        SchoolNotifications::send($target->user_id,'Your school role has changed. Check your school centre.');
                        SchoolNotifications::send($member->user_id,'Your school role has changed. Check your school centre.');
                        break;
                    }
                    // Same-role change is a no-op: no state change, no
                    // duplicate notification.
                    if($target->role===$d['role']) break;
                    $oldRole=$target->role;
                    if($d['role']==='Student') {
                        // Demotion to Student is a real enrolment: the
                        // school enrolment fee is owed (recorded in the
                        // ledger) instead of a free Active enrolment.
                        // Status stays Active with the fee recorded.
                        $fee=$schoolModel->effectiveEnrollmentFeePaisa();
                        $target->update(['role'=>'Student','enrollment_source'=>'role-change',
                            'booking_mode'=>$schoolModel->isPracticeBooking()?'practice':'live',
                            'enrollment_fee_paisa'=>$fee,'enrollment_status'=>'Active','enrollment_ends_at'=>null]);
                        SchoolEnrollment::recordFee($target,$fee,'role-change');
                    } elseif($oldRole==='Student') {
                        // Promotion ends the student enrolment.
                        $wasActiveStudent=$target->isEnrollmentActive();
                        $target->update(['role'=>$d['role'],'enrollment_status'=>'Ended','enrollment_ends_at'=>now()]);
                        SchoolEnrollment::detachFutureBatches($school,$target->user_id);
                        if($wasActiveStudent) SchoolEnrollment::cancelFutureLearnerHolds($school,$target->user_id);
                    } else {
                        $target->update(['role'=>$d['role']]);
                    }
                    if($oldRole==='Instructor' && $d['role']!=='Instructor') {
                        SchoolEnrollment::clearInstructorBatches($school,$target->user_id);
                        SchoolEnrollment::cancelFutureInstructorHolds($school,$target->user_id);
                    }
                    SchoolEnrollment::clearPending($school,$target->user_id);
                    SchoolNotifications::send($target->user_id,'Your school role has changed. Check your school centre.'); break;
                case 'course':
                    $d=$r->validate(['title'=>'required|string|max:160','description'=>'required|string|max:2000']);
                    DB::table('school_courses')->insert($d+['driving_school_id'=>$school,'created_at'=>now(),'updated_at'=>now()]); break;
                case 'batch':
                    $d=$r->validate(['school_course_id'=>'required|integer','instructor_id'=>'required|integer','name'=>'required|string|max:100','starts_on'=>'required|date_format:Y-m-d','ends_on'=>'required|date_format:Y-m-d|after_or_equal:starts_on','capacity'=>'required|integer|min:1|max:100']);
                    abort_unless(DB::table('school_courses')->where('id',$d['school_course_id'])->where('driving_school_id',$school)->where('archived',false)->exists(),404);
                    abort_unless(SchoolMembership::where('driving_school_id',$school)->where('user_id',$d['instructor_id'])->where('role','Instructor')->whereHas('user',fn($q)=>$q->where('is_active',true))->exists(),422);
                    DB::table('school_batches')->insert($d+['created_at'=>now(),'updated_at'=>now()]); break;
                case 'batch-instructor':
                    // Reassign (or clear) a batch instructor, e.g. after
                    // the previous instructor was removed or demoted.
                    $d=$r->validate(['batch_id'=>'required|integer','instructor_id'=>'nullable|integer']);
                    $batch=$this->batch($school,$d['batch_id']);
                    $newInstructor=isset($d['instructor_id']) ? (int)$d['instructor_id'] : null;
                    if($newInstructor!==null)
                        abort_unless(SchoolMembership::where('driving_school_id',$school)->where('user_id',$newInstructor)->where('role','Instructor')->whereHas('user',fn($q)=>$q->where('is_active',true))->exists(),422);
                    if((int)($batch->instructor_id ?? 0)===(int)($newInstructor ?? 0)) break;
                    if($newInstructor!==null) {
                        // The new instructor must be free for every
                        // future session of this batch (lessons, class
                        // sessions, private requests and packages all
                        // block, via Availability). Lock the instructor
                        // row so a concurrent booking cannot race this.
                        User::whereKey($newInstructor)->lockForUpdate()->firstOrFail();
                        $sessions=DB::table('school_class_sessions')->where('school_batch_id',$batch->id)
                            ->where('cancelled',false)->where('ends_at','>',now())->orderBy('starts_at')->get();
                        foreach($sessions as $session) {
                            if(\App\Services\Availability::instructorBusy($newInstructor,$session->starts_at,$session->ends_at))
                                throw ValidationException::withMessages(['instructor_id'=>__('The instructor already has a lesson at this time.')]);
                        }
                    }
                    DB::table('school_batches')->where('id',$batch->id)->update(['instructor_id'=>$newInstructor,'updated_at'=>now()]);
                    if($newInstructor!==null && $newInstructor!==$r->user()->id)
                        SchoolNotifications::send($newInstructor,'You are now the instructor for a class batch at '.$schoolModel->name.'.');
                    break;
                case 'close-batch':
                    $d=$r->validate(['batch_id'=>'required|integer']); $batch=$this->batch($school,$d['batch_id']);
                    DB::table('school_batches')->where('id',$batch->id)->update(['closed'=>true,'updated_at'=>now()]); break;
                case 'session':
                    $d=$r->validate(['batch_id'=>'required|integer','starts_at'=>'required|date_format:Y-m-d\TH:i','duration'=>'required|integer|min:15|max:240','weeks'=>'nullable|integer|min:1|max:12','location'=>'required|string|max:255']);
                    $batch=$this->batch($school,$d['batch_id']);
                    abort_unless($member->role!=='Instructor' || $batch->instructor_id===$r->user()->id,403);
                    if(!$batch->instructor_id) throw ValidationException::withMessages(['batch_id'=>__('Assign an instructor to this batch before scheduling classes.')]);
                    $learners=DB::table('school_batch_members')->where('school_batch_id',$batch->id)->pluck('user_id');
                    User::whereIn('id',$learners->push($batch->instructor_id)->unique())->orderBy('id')->lockForUpdate()->get(['id']);
                    $learners=$learners->reject(fn($id)=>$id===$batch->instructor_id);
                    abort_unless(SchoolMembership::where('driving_school_id',$school)->where('user_id',$batch->instructor_id)->where('role','Instructor')->whereHas('user',fn($q)=>$q->where('is_active',true))->exists(),422);
                    $first=Carbon::createFromFormat('Y-m-d\TH:i',$d['starts_at'],'Asia/Kathmandu')->second(0);
                    for($week=0;$week<($d['weeks']??1);$week++){
                    $start=$first->copy()->addWeeks($week);
                    abort_unless($start->isFuture() && $start->toDateString()>=$batch->starts_on && $start->toDateString()<=$batch->ends_on,422);
                    $start->utc(); $end=$start->copy()->addMinutes((int) $d['duration']); // validated form values arrive as strings; Carbon 3 rejects a string here
                    abort_if($end->copy()->timezone('Asia/Kathmandu')->toDateString()>$batch->ends_on,422);
                    $learnerBusy=\App\Models\LessonBooking::whereIn('learner_id',$learners)->where('status','Booked')->whereHas('lesson',fn($q)=>$q->overlapping($start,$end))->exists()
                        || DB::table('school_class_sessions as s')->join('school_batch_members as m','m.school_batch_id','=','s.school_batch_id')->whereIn('m.user_id',$learners)->where('s.cancelled',false)->where('s.starts_at','<',$end)->where('s.ends_at','>',$start)->exists()
                        || $learners->contains(fn($id)=>\App\Services\Availability::learnerBusy((int) $id,$start,$end));
                    if($learnerBusy) throw ValidationException::withMessages(['starts_at'=>__('An enrolled learner already has a class or booking at this time.')]);
                    if(\App\Services\Availability::instructorBusy((int) $batch->instructor_id,$start,$end)) throw ValidationException::withMessages(['starts_at'=>__('The instructor already has a lesson at this time.')]);
                    DB::table('school_class_sessions')->insert(['school_batch_id'=>$batch->id,'starts_at'=>$start,'ends_at'=>$end,'location'=>$d['location'],'created_at'=>now(),'updated_at'=>now()]);
                    }
                    foreach(DB::table('school_batch_members')->where('school_batch_id',$batch->id)->pluck('user_id') as $id) SchoolNotifications::send($id,'New classes were added to your school schedule.');
                    if($batch->instructor_id && $batch->instructor_id!==$r->user()->id)
                        SchoolNotifications::send($batch->instructor_id,'New classes were added to your school schedule.');
                    break;
                case 'attendance':
                case 'cancel-session':
                    $d=$r->validate(['session_id'=>'required|integer','user_id'=>$action==='attendance'?'required|integer':'nullable','status'=>$action==='attendance'?'required|in:Present,Absent,Excused':'nullable']);
                    $session=DB::table('school_class_sessions')->where('id',$d['session_id'])->first(); abort_unless($session,404);
                    $batch=$this->batch($school,$session->school_batch_id);
                    abort_unless($member->role!=='Instructor' || $batch->instructor_id===$r->user()->id,403);
                    if($action==='cancel-session') {
                        if($session->cancelled) return;
                        abort_unless(Carbon::parse($session->starts_at)->isFuture(),422);
                        DB::table('school_class_sessions')->where('id',$session->id)->update(['cancelled'=>true,'updated_at'=>now()]);
                        foreach(DB::table('school_batch_members')->where('school_batch_id',$batch->id)->pluck('user_id') as $id) SchoolNotifications::send($id,'A school class was cancelled. Check your class schedule.');
                        if($batch->instructor_id && $batch->instructor_id!==$r->user()->id)
                            SchoolNotifications::send($batch->instructor_id,'A school class was cancelled. Check your class schedule.');
                    } else {
                        abort_if($session->cancelled || Carbon::parse($session->starts_at)->isFuture(),422);
                        // Attendance locks 7 days after the class ends;
                        // it is not editable forever.
                        if(Carbon::parse($session->ends_at)->lt(now()->subDays(7)))
                            throw ValidationException::withMessages(['session_id'=>__('Attendance can no longer be changed for this class.')]);
                        abort_unless(DB::table('school_batch_members')->where('school_batch_id',$batch->id)->where('user_id',$d['user_id'])->exists(),404);
                        // Preserve the original created_at on correction.
                        $existingAttendance=DB::table('school_attendance')->where('school_class_session_id',$session->id)->where('user_id',$d['user_id'])->lockForUpdate()->first();
                        if($existingAttendance) DB::table('school_attendance')->where('id',$existingAttendance->id)
                            ->update(['status'=>$d['status'],'marked_by'=>$r->user()->id,'updated_at'=>now()]);
                        else DB::table('school_attendance')->insert(['school_class_session_id'=>$session->id,'user_id'=>$d['user_id'],'status'=>$d['status'],'marked_by'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]);
                    } break;
                default: abort(404);
            }
            if(!$actionError) \App\Models\AuditLog::create(['actor_id'=>$r->user()->id,'event'=>'school.'.$action,'subject_type'=>DrivingSchool::class,'subject_id'=>$school,'subject_label'=>'School workflow']);
        });
        if($actionError) throw ValidationException::withMessages(['request_id'=>$actionError]);
        return $this->respond($r,'School updated.');
    }
    private function batch(int $school,int $id) {
        $batch=DB::table('school_batches as b')->join('school_courses as c','c.id','=','b.school_course_id')->where('b.id',$id)->where('c.driving_school_id',$school)->select('b.*')->first();
        abort_unless($batch,404); return $batch;
    }
}
