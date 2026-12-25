<?php
namespace App\Http\Controllers\School;
use App\Models\{DrivingSchool,AuditLog};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class ProgressController extends StudentRecordController {
    public const ASSESSMENTS=['Needs practice','Developing','Confident'];
    public function readiness(Request $r,int $school,int $student){
        $member=$this->member($r,$school);
        $enrollment=$this->students($r,$school,$member)->with('user:id,name')->where('user_id',$student)->firstOrFail();
        $sessions=DB::table('school_class_sessions as s')->join('school_batches as b','b.id','=','s.school_batch_id')->join('school_courses as c','c.id','=','b.school_course_id')
            ->join('school_batch_members as m','m.school_batch_id','=','b.id')->where('c.driving_school_id',$school)->where('m.user_id',$student)->where('s.cancelled',false)
            ->when($member->role==='Instructor',fn($q)=>$q->where('b.instructor_id',$r->user()->id))->select('s.*','b.name as batch_name')->orderByDesc('s.starts_at');
        $sessionIds=(clone $sessions)->reorder()->select('s.id');
        $attendance=DB::table('school_attendance')->where('user_id',$student)->whereIn('school_class_session_id',clone $sessionIds)->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->pluck('total','status');
        // Feedback only counts while attendance is Present: a later
        // Present->Absent correction removes it from readiness.
        $feedback=DB::table('school_lesson_feedback as f')->leftJoin('users as u','u.id','=','f.instructor_id')->leftJoin('users as rb','rb.id','=','f.recorded_by')->where('f.user_id',$student)->whereIn('f.school_class_session_id',clone $sessionIds)
            ->whereExists(fn($q)=>$q->selectRaw('1')->from('school_attendance as a')->whereColumn('a.school_class_session_id','f.school_class_session_id')->where('a.user_id',$student)->where('a.status','Present'))
            ->select('f.*','u.name as instructor_name','rb.name as recorded_by_name')->orderByDesc('f.updated_at')->orderByDesc('f.id')->paginate(20)->withQueryString();
        $practiceCount=($member->role==='Student'||$enrollment->share_progress)?DB::table('learner_practice_attempts')->where('user_id',$student)->whereNotNull('completed_at')->count():null;
        $exams=DB::table('school_student_exams')->where('driving_school_id',$school)->where('user_id',$student)->where('exam_date','>=',now('Asia/Kathmandu')->toDateString())->orderBy('exam_date')->limit(10)->get(['category','exam_type','exam_date','result']);
        $data=['school'=>DrivingSchool::findOrFail($school),'student'=>$enrollment->user,'attendance'=>$attendance,'feedback'=>$feedback,
            'practice_count'=>$practiceCount,'exams'=>$exams,'canEdit'=>$member->role!=='Student','assessments'=>self::ASSESSMENTS,
            'sessions'=>(clone $sessions)->where('s.ends_at','<=',now())->where('s.ends_at','>=',now()->subDays(7))->whereExists(fn($q)=>$q->selectRaw('1')->from('school_attendance as a')->whereColumn('a.school_class_session_id','s.id')->where('a.user_id',$student)->where('a.status','Present'))->limit(50)->get()];
        return $r->expectsJson()?response()->json(['data'=>$data]):view('school.students.readiness',$data);
    }
    public function feedback(Request $r,int $school,int $student){
        $d=$r->validate(['session_id'=>'required|integer','skill'=>'required|string|max:100','assessment'=>'required|in:'.implode(',',self::ASSESSMENTS),'notes'=>'required|string|max:2000']);
        DB::transaction(function()use($r,$school,$student,$d){
            DrivingSchool::whereKey($school)->lockForUpdate()->firstOrFail();$member=$this->member($r,$school);
            abort_unless(in_array($member->role,['Owner','Manager','Instructor'],true),403);
            $this->students($r,$school,$member)->where('user_id',$student)->firstOrFail();
            $session=DB::table('school_class_sessions as s')->join('school_batches as b','b.id','=','s.school_batch_id')->join('school_courses as c','c.id','=','b.school_course_id')
                ->where('s.id',$d['session_id'])->where('c.driving_school_id',$school)->where('s.cancelled',false)->where('s.ends_at','<=',now())
                ->when($member->role==='Instructor',fn($q)=>$q->where('b.instructor_id',$r->user()->id))->select('s.id','s.ends_at','b.instructor_id')->first();
            // Feedback locks 7 days after the class ends, matching
            // the attendance lock; after that it is read-only.
            if($session && \Carbon\Carbon::parse($session->ends_at)->lt(now()->subDays(7)))
                throw \Illuminate\Validation\ValidationException::withMessages(['session_id'=>__('Feedback is locked 7 days after the class ends.')]);
            abort_unless($session && DB::table('school_attendance')->where('school_class_session_id',$session->id)->where('user_id',$student)->where('status','Present')->exists(),422);
            // Case/whitespace-normalize the skill so "Parking" and
            // " parking " are one feedback row, not two.
            $skill=mb_convert_case(preg_replace('/\s+/u',' ',trim($d['skill'])),MB_CASE_TITLE,'UTF-8');
            // Owner/Manager feedback is recorded_by them, attributed
            // to the batch instructor — not to themselves as instructor.
            $values=['instructor_id'=>$member->role==='Instructor'?$r->user()->id:$session->instructor_id,
                'recorded_by'=>$r->user()->id,'assessment'=>$d['assessment'],'notes'=>$d['notes'],'updated_at'=>now()];
            $existing=DB::table('school_lesson_feedback')->where('school_class_session_id',$session->id)->where('user_id',$student)
                ->lockForUpdate()->get()->first(fn($row)=>mb_strtolower(trim($row->skill))===mb_strtolower($skill));
            if($existing) DB::table('school_lesson_feedback')->where('id',$existing->id)->update($values+['skill'=>$skill]);
            else DB::table('school_lesson_feedback')->insert($values+['school_class_session_id'=>$session->id,'user_id'=>$student,'skill'=>$skill,'created_at'=>now()]);
            AuditLog::create(['actor_id'=>$r->user()->id,'event'=>'school.feedback_saved','subject_type'=>DrivingSchool::class,'subject_id'=>$school,'subject_label'=>'Lesson feedback']);
        });
        return $r->expectsJson()?response()->json(['message'=>__('Lesson feedback saved.')]):back()->with('success',__('Lesson feedback saved.'));
    }
    public function report(Request $r,int $school){
        $member=$this->member($r,$school);abort_unless(in_array($member->role,['Owner','Manager'],true),403);
        $d=$r->validate(['from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d','format'=>'nullable|in:csv']);
        $from=\Carbon\Carbon::parse($d['from']??now('Asia/Kathmandu')->startOfMonth()->toDateString(),'Asia/Kathmandu')->startOfDay();
        $to=\Carbon\Carbon::parse($d['to']??now('Asia/Kathmandu')->toDateString(),'Asia/Kathmandu')->endOfDay();
        abort_unless($from<=$to && $from->diffInDays($to)<=366,422);
        $exams=DB::table('school_student_exams')->where('driving_school_id',$school)->whereBetween('exam_date',[$from->toDateString(),$to->toDateString()])->select('result')->selectRaw('COUNT(*) as total')->groupBy('result')->pluck('total','result');
        $start=$from->copy()->utc();$end=$to->copy()->utc();
        $bookings=DB::table('lesson_bookings as b')->join('driving_lessons as l','l.id','=','b.driving_lesson_id')->join('lesson_vehicles as v','v.id','=','l.lesson_vehicle_id')->where('v.driving_school_id',$school)->whereBetween('l.starts_at',[$start,$end]);
        $attendance=DB::table('school_attendance as a')->join('school_class_sessions as s','s.id','=','a.school_class_session_id')->join('school_batches as b','b.id','=','s.school_batch_id')->join('school_courses as c','c.id','=','b.school_course_id')->where('c.driving_school_id',$school)->where('s.cancelled',false)->whereBetween('s.starts_at',[$start,$end]);
        // Payment totals bucket by when the payment was actually paid
        // (paid_at), not when the invoice row was created; only the
        // current Paid status counts toward paid totals.
        $payments=DB::table('school_lesson_payments as p')->join('lesson_bookings as b','b.id','=','p.lesson_booking_id')->join('driving_lessons as l','l.id','=','b.driving_lesson_id')->join('lesson_vehicles as v','v.id','=','l.lesson_vehicle_id')->where('v.driving_school_id',$school)->whereBetween('p.paid_at',[$start,$end]);
        $refundRequests=DB::table('school_lesson_payments as p')->join('lesson_bookings as b','b.id','=','p.lesson_booking_id')->join('driving_lessons as l','l.id','=','b.driving_lesson_id')->join('lesson_vehicles as v','v.id','=','l.lesson_vehicle_id')->where('v.driving_school_id',$school)->where('p.status','RefundRequested')
            ->whereRaw('COALESCE(p.paid_at, p.created_at) BETWEEN ? AND ?',[$start,$end])->count();
        // Enrolment fees owed in the period come from the dated ledger;
        // legacy memberships with no ledger entry fall back to their
        // recorded fee dated by membership creation. The snapshot is
        // labelled as such and ignores the selected period.
        $ledgerFees=\Illuminate\Support\Facades\Schema::hasTable('school_enrollment_fee_ledger')
            ? DB::table('school_enrollment_fee_ledger')->where('driving_school_id',$school)->whereIn('user_id',\App\Models\User::notDemo()->select('users.id'))->whereBetween('created_at',[$start,$end])->sum('amount_paisa') : 0;
        $legacyFees=DB::table('school_memberships')->where('driving_school_id',$school)->where('role','Student')->whereIn('user_id',\App\Models\User::notDemo()->select('users.id'))
            ->whereIn('enrollment_source',['discovery','role-change'])->whereBetween('created_at',[$start,$end])
            ->when(\Illuminate\Support\Facades\Schema::hasTable('school_enrollment_fee_ledger'),
                fn($q)=>$q->whereNotExists(fn($x)=>$x->selectRaw('1')->from('school_enrollment_fee_ledger as led')->whereColumn('led.school_membership_id','school_memberships.id')))
            ->sum('enrollment_fee_paisa');
        $feesSnapshot=DB::table('school_memberships')->where('driving_school_id',$school)->where('role','Student')->whereIn('user_id',\App\Models\User::notDemo()->select('users.id'))
            ->whereIn('enrollment_source',['discovery','role-change'])
            ->where(fn($q)=>$q->where('enrollment_status','Active')->orWhereNull('enrollment_status'))
            ->sum('enrollment_fee_paisa');
        $passed=(int)($exams['Passed']??0);$failed=(int)($exams['Failed']??0);
        $metrics=['Passed exams'=>$passed,'Failed exams'=>$failed,'Pass rate (passed and failed only)'=>$passed+$failed?round(100*$passed/($passed+$failed),1).'%':'—',
            'Results pending'=>(int)($exams['Awaiting result']??0)+(int)($exams['Scheduled']??0),
            'Booked lessons'=>(clone $bookings)->where('b.status','Booked')->count(),'Completed lessons'=>(clone $bookings)->where('b.status','Completed')->count(),
            'Booked or completed lessons'=>(clone $bookings)->whereIn('b.status',['Booked','Completed'])->count(),'Cancelled bookings'=>(clone $bookings)->where('b.status','Cancelled')->count(),
            'Present attendance'=>(clone $attendance)->where('a.status','Present')->count(),'Absent attendance'=>(clone $attendance)->where('a.status','Absent')->count(),
            'Excused attendance'=>(clone $attendance)->where('a.status','Excused')->count(),
            'Paid live invoices (NPR)'=>(clone $payments)->where('p.live',true)->where('p.status','Paid')->sum('p.amount_paisa')/100,
            'Paid test invoices (NPR)'=>(clone $payments)->where('p.live',false)->where('p.status','Paid')->sum('p.amount_paisa')/100,
            'Platform commission — live (NPR)'=>(clone $payments)->where('p.live',true)->where('p.status','Paid')->sum('p.commission_paisa')/100,
            'School payout — live (NPR)'=>(clone $payments)->where('p.live',true)->where('p.status','Paid')->sum('p.school_payout_paisa')/100,
            'Platform commission — test (NPR)'=>(clone $payments)->where('p.live',false)->where('p.status','Paid')->sum('p.commission_paisa')/100,
            'School payout — test (NPR)'=>(clone $payments)->where('p.live',false)->where('p.status','Paid')->sum('p.school_payout_paisa')/100,
            'Enrollment fees owed (NPR)'=>($ledgerFees+$legacyFees)/100,
            'Enrollment fees owed — current snapshot (NPR)'=>$feesSnapshot/100,
            'Refund requests'=>$refundRequests];
        if(($d['format']??null)==='csv')return response()->streamDownload(function()use($metrics,$from,$to){$f=fopen('php://output','w');fputcsv($f,['Metric','Value','From','To']);foreach($metrics as $label=>$value)fputcsv($f,[$label,$value,$from->toDateString(),$to->toDateString()]);fclose($f);},'school-report.csv',['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'no-store']);
        $data=['metrics'=>$metrics,'from'=>$from->toDateString(),'to'=>$to->toDateString(),'school'=>DrivingSchool::findOrFail($school)];
        return $r->expectsJson()?response()->json(['data'=>$data]):view('school.report',$data);
    }
}
