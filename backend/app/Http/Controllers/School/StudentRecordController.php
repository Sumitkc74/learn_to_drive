<?php
namespace App\Http\Controllers\School;

use App\Http\Controllers\Controller;
use App\Models\{DrivingSchool, SchoolMembership, AuditLog};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentRecordController extends Controller
{
    public const TYPES = ['Written', 'Practical', 'Medical', 'Other'];
    public const RESULTS = ['Scheduled', 'Awaiting result', 'Passed', 'Failed', 'Absent', 'Cancelled'];

    protected function member(Request $request, int $school): SchoolMembership {
        return $request->user()->schoolMemberships()->where('driving_school_id', $school)
            ->whereHas('school', fn($q) => $q->where('status', 'Approved'))->firstOrFail();
    }

    protected function students(Request $request, int $school, SchoolMembership $member) {
        $today=now('Asia/Kathmandu')->toDateString();
        return SchoolMembership::where('driving_school_id', $school)->where('role', 'Student')
            ->when($member->role === 'Student', fn($q) => $q->where('user_id', $request->user()->id))
            // Instructor access is current only: the student must be
            // actively enrolled and in a current (not closed/finished)
            // batch this instructor teaches. A finished batch roster
            // or an ended enrollment must not grant access forever.
            // Owner/Manager keep historical record access (email is
            // still masked once enrollment ends, see maskEmail()).
            ->when($member->role === 'Instructor', fn($q) => $q
                ->where(fn($x) => $x->where('enrollment_status','Active')->orWhereNull('enrollment_status'))
                ->where(fn($x) => $x->whereNull('enrollment_ends_at')->orWhere('enrollment_ends_at','>',now()))
                ->whereExists(function($sub) use ($request, $school, $today) {
                    $sub->selectRaw('1')->from('school_batch_members as bm')->join('school_batches as b','b.id','=','bm.school_batch_id')
                        ->join('school_courses as c','c.id','=','b.school_course_id')->where('c.driving_school_id',$school)
                        ->where('b.instructor_id',$request->user()->id)->where('b.closed',false)
                        ->where(fn($x) => $x->where('b.ends_on','>=',$today)
                            ->orWhereExists(fn($s) => $s->selectRaw('1')->from('school_class_sessions as cs')
                                ->whereColumn('cs.school_batch_id','b.id')->where('cs.cancelled',false)
                                ->where('cs.ends_at','>',now())))
                        ->whereColumn('bm.user_id','school_memberships.user_id');
                }));
    }

    // Email is only returned for a currently enrolled student, and
    // never to an Instructor (matching the school dashboard).
    protected function maskEmail(SchoolMembership $membership, SchoolMembership $member, Request $request): void {
        $canSee=$membership->isEnrollmentActive()
            && (in_array($member->role,['Owner','Manager'],true) || $membership->user_id===$request->user()->id);
        if(!$canSee && $membership->user) $membership->user->email=null;
    }

    public function index(Request $request, int $school) {
        $member=$this->member($request,$school);
        $filters=$request->validate(['q'=>'nullable|string|max:100','result'=>'nullable|in:'.implode(',',self::RESULTS),
            'date_from'=>'nullable|date_format:Y-m-d','date_to'=>'nullable|date_format:Y-m-d'.($request->filled('date_from')?'|after_or_equal:date_from':'')]);
        $studentQuery=$this->students($request,$school,$member)
            // Instructors never see emails, so they cannot search by
            // email either (that would leak it by oracle).
            ->when($filters['q']??null,fn($q,$term)=>$q->whereHas('user',fn($u)=>$u->where(fn($x)=>$x->where('name',\App\Support\SearchLike::operator($x),'%'.$term.'%')
                ->when($member->role!=='Instructor',fn($y)=>$y->orWhere('email',\App\Support\SearchLike::operator($y),'%'.$term.'%')))))
            ->orderBy('id');
        $students=(clone $studentQuery)->with('user:id,name,email')->paginate(20)->withQueryString();
        $students->getCollection()->each(fn($membership)=>$this->maskEmail($membership,$member,$request));
        $schedule=DB::table('school_student_exams as e')->join('users as u','u.id','=','e.user_id')
            ->where('e.driving_school_id',$school)->whereIn('e.user_id',(clone $studentQuery)->select('user_id'))
            ->when($filters['result']??null,fn($q,$result)=>$q->where('e.result',$result))
            ->when($filters['date_from']??null,fn($q,$date)=>$q->where('e.exam_date','>=',$date))
            ->when($filters['date_to']??null,fn($q,$date)=>$q->where('e.exam_date','<=',$date))
            ->select('e.id','e.user_id','u.name','e.category','e.exam_type','e.exam_date','e.result')
            ->orderByDesc('e.exam_date')->orderByDesc('e.id')->paginate(20,['*'],'exam_page')->withQueryString();
        $schedule->getCollection()->transform(fn($exam)=>$this->normalizeExam($exam));
        $school=DrivingSchool::findOrFail($school);
        $results=self::RESULTS;
        return $request->expectsJson()?response()->json(['data'=>$students,'exam_schedule'=>$schedule]):view('school.students.index',compact('students','school','schedule','results'));
    }

    public function show(Request $request,int $school,int $student) {
        $member=$this->member($request,$school);
        $membership=$this->students($request,$school,$member)->with('user:id,name,email')->where('user_id',$student)->firstOrFail();
        $this->maskEmail($membership,$member,$request);
        $student=$membership->user;
        $exams=DB::table('school_student_exams')->where('driving_school_id',$school)->where('user_id',$student->id)->orderByDesc('exam_date')->orderByDesc('id')->paginate(15)->withQueryString();
        $exams->getCollection()->transform(fn($exam)=>$this->normalizeExam($exam));
        $licences=DB::table('school_student_licences')->where('driving_school_id',$school)->where('user_id',$student->id)->orderBy('category')->get();
        $canEdit=in_array($member->role,['Owner','Manager'],true);
        $school=DrivingSchool::findOrFail($school);
        $types=self::TYPES; $results=self::RESULTS;
        $data=compact('student','school','exams','licences','canEdit','types','results');
        return $request->expectsJson()?response()->json(['data'=>$data]):view('school.students.show',$data);
    }

    /** Present legacy stale rows consistently (finding 47). */
    protected function normalizeExam($exam) {
        $today=now('Asia/Kathmandu')->toDateString();
        if(($exam->result ?? null)==='Scheduled' && ($exam->exam_date ?? '')<$today) $exam->result='Awaiting result';
        if(($exam->result ?? null)==='Cancelled') $exam->result_date=null;
        return $exam;
    }

    public function save(Request $request,int $school,int $student,string $kind) {
        abort_unless(in_array($kind,['exam','licence'],true),404);
        $member=$this->member($request,$school);
        abort_unless(in_array($member->role,['Owner','Manager'],true),403);
        if(is_string($request->input('category'))) $request->merge(['category'=>mb_strtoupper(trim($request->input('category')))]);
        $rules=['id'=>'nullable|integer|min:1','version'=>'required_with:id|integer|min:1',
            'category'=>'required|string|max:30|regex:/^[A-Z0-9][A-Z0-9 .\/-]*$/','notes'=>'nullable|string|max:1000'];
        $today=now('Asia/Kathmandu')->toDateString();
        $rules += $kind==='exam' ? [
            'exam_type'=>'required|in:'.implode(',',self::TYPES),'exam_date'=>'required|date_format:Y-m-d',
            'centre'=>'nullable|string|max:160','result'=>'required|in:'.implode(',',self::RESULTS),
            'result_date'=>'nullable|date_format:Y-m-d|after_or_equal:exam_date|before_or_equal:'.$today,
        ] : ['issued_on'=>'required|date_format:Y-m-d|before_or_equal:'.$today,
            'expires_on'=>'nullable|date_format:Y-m-d|after_or_equal:issued_on'];
        $data=$request->validate($rules);
        if($kind==='exam') {
            if(in_array($data['result'],['Passed','Failed','Absent','Awaiting result'],true) && $data['exam_date']>$today)
                throw ValidationException::withMessages(['result'=>__('A future exam cannot have an outcome yet.')]);
            if(in_array($data['result'],['Passed','Failed','Absent'],true) && empty($data['result_date']))
                throw ValidationException::withMessages(['result_date'=>__('Enter the date the result was recorded.')]);
            if(in_array($data['result'],['Scheduled','Awaiting result'],true) && !empty($data['result_date']))
                throw ValidationException::withMessages(['result_date'=>__('Leave the result date empty until an outcome is available.')]);
            // Normalize stale states instead of storing them: a past exam
            // is no longer merely Scheduled, and a Cancelled exam has no
            // result date.
            if($data['result']==='Scheduled' && $data['exam_date']<$today) $data['result']='Awaiting result';
            if($data['result']==='Cancelled') $data['result_date']=null;
        }
        DB::transaction(function() use($request,$school,$student,$kind,$data) {
            DrivingSchool::whereKey($school)->lockForUpdate()->firstOrFail();
            $member=$this->member($request,$school);
            abort_unless(in_array($member->role,['Owner','Manager'],true),403);
            $this->students($request,$school,$member)->where('user_id',$student)->firstOrFail();
            $table=$kind==='exam'?'school_student_exams':'school_student_licences';
            $query=DB::table($table)->where('driving_school_id',$school)->where('user_id',$student);
            $id=$data['id']??null;
            $version=$data['version']??null;
            unset($data['id'],$data['version']);
            if($id) {
                $existing=(clone $query)->where('id',$id)->lockForUpdate()->first();
                abort_unless($existing,404);
                if($existing->version!=$version) throw ValidationException::withMessages(['version'=>__('This record changed. Reload the page before saving.')]);
            }
            $duplicate=(clone $query)->where('category',$data['category'])->when($id,fn($q)=>$q->where('id','!=',$id));
            if($kind==='exam') $duplicate->where('exam_type',$data['exam_type'])->where('exam_date',$data['exam_date']);
            if($duplicate->exists()) throw ValidationException::withMessages(['category'=>__('This record already exists. Edit the existing record instead.')]);
            $data+=['recorded_by'=>$request->user()->id,'updated_at'=>now()];
            if($id) (clone $query)->where('id',$id)->update($data+['version'=>$version+1]);
            else $id=DB::table($table)->insertGetId($data+['driving_school_id'=>$school,'user_id'=>$student,'created_at'=>now()]);
            AuditLog::create(['actor_id'=>$request->user()->id,'event'=>'school.student_'.$kind.'_saved',
                'subject_type'=>DrivingSchool::class,'subject_id'=>$school,'subject_label'=>'Student record',
                'new_values'=>['student_id'=>$student,'record_id'=>$id]]);
        });
        return $request->expectsJson()?response()->json(['message'=>__('Student record saved.')]):redirect()->route('learn.school.students.show',[$school,$student])->with('success',__('Student record saved.'));
    }
}
