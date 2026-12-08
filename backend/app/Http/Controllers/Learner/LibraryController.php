<?php
namespace App\Http\Controllers\Learner;
use App\Models\{Question,TrafficSign,VisionTest,ExamPaper,ExamInformation,Tutorial,Notice,LearnerPracticeAttempt};
use Illuminate\Http\Request;
class LibraryController extends \App\Http\Controllers\Controller {
    public const TYPES=[
        'traffic-sign'=>[TrafficSign::class,'Traffic signs','name','Learn the signs before you meet them on the road.'],
        'question-bank'=>[ExamPaper::class,'Question banks','name','Download question collections in English or Nepali.'],
        'exam-information'=>[ExamInformation::class,'Exam information','name','Find guidance and documents for your next step.'],
        'tutorial'=>[Tutorial::class,'Tutorials','title','Build your understanding, one lesson at a time.'],
        'vision-test'=>[VisionTest::class,'Vision practice','testNumber','Explore visual recognition exercises for learning.'],
        'notice'=>[Notice::class,'Notices','title','Keep up with current updates and announcements.'],
    ];
    public function home(){
        if(auth()->check() && !session()->has('premium_offer'))return redirect()->route('learn.account');
        $counts=['questions'=>Question::where('status','Published')->whereIn('correctOption',['A','B','C','D'])->count(),'signs'=>TrafficSign::count(),'banks'=>ExamPaper::count()];
        return view('learner.home',compact('counts'));
    }
    public function flashcards(){
        $signs=TrafficSign::with('media')->whereHas('media')->orderBy('id')->simplePaginate(1)->withPath(route('learn.flashcards',[],false));
        return view('learner.flashcards',compact('signs'));
    }
    public function index(Request $request,string $type){
        abort_unless(isset(self::TYPES[$type]),404);[$class,$title,$field,$intro]=self::TYPES[$type];
        if ($type === 'notice') return $this->notices($request);
        $data=$request->validate(['q'=>['nullable','string','max:100'],'language'=>['nullable','in:English,Nepali']]);
        $query=$class::with('media');
        if(!empty($data['q'])) $query->where($field,'like','%'.$data['q'].'%');
        if(in_array($type,['question-bank','exam-information']) && !empty($data['language'])) $query->where('language',$data['language']);
        if($type==='question-bank'){
            // Full collections first, then the topic splits, newest first
            // within each group. The full collections are the ones whose
            // attached PDF is question-bank-english.pdf or
            // question-bank-nepali.pdf, so admin-added banks land in the
            // splits group instead of needing a hardcoded id.
            $table=(new $class)->getTable();
            $query->orderByRaw("(SELECT CASE WHEN file_name IN ('question-bank-english.pdf','question-bank-nepali.pdf') THEN 0 ELSE 1 END FROM media WHERE media.model_type = ? AND media.model_id = {$table}.id ORDER BY media.id LIMIT 1)",[(new $class)->getMorphClass()]);
        }
        $query->latest('id');
        $items=$query->paginate(12)->withQueryString();
        return view('learner.library',compact('type','title','field','intro','items'));
    }
    public function show(string $type,int $id){
        abort_unless(isset(self::TYPES[$type]),404);[$class,$title,$field,$intro]=self::TYPES[$type];
        if ($type === 'notice') {
            $query = Notice::visibleToLearners()->select('notices.*')->selectRaw(Notice::CATEGORY_SQL.' as category');
            $item = (clone $query)->findOrFail($id);
            if (auth()->check()) \App\Models\NoticeRead::firstOrCreate(['user_id' => auth()->id(), 'notice_id' => $item->id], ['read_at' => now()]);
            $related = $query->where('id', '<>', $id)->whereRaw(Notice::CATEGORY_SQL.' = ?', [$item->category])
                ->latest('publish_at')->latest('id')->limit(2)->get();
            return view('learner.notice-detail', compact('item', 'related'));
        }
        $query=$class::with('media');
        $item=$query->findOrFail($id);return view('learner.detail',compact('type','title','field','item'));
    }

    private function notices(Request $request)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100',
            'location' => 'nullable|string|max:100',
            'category' => 'nullable|in:distribution,examination,guidelines,general',
            'days' => 'nullable|in:7,30,90',
            'sort' => 'nullable|in:newest,oldest',
        ]);
        $direction = ($filters['sort'] ?? '') === 'oldest' ? 'asc' : 'desc';
        $items = Notice::visibleToLearners()->select('notices.*')->selectRaw(Notice::CATEGORY_SQL.' as category')
            ->when(filled($filters['q'] ?? null), fn ($query) => $query->where(function ($query) use ($filters) {
                $term = '%'.trim($filters['q']).'%';
                $query->where('title', 'like', $term)->orWhere('nepaliTitle', 'like', $term)
                    ->orWhere('description', 'like', $term)->orWhere('nepaliDescription', 'like', $term);
            }))
            ->when(filled($filters['location'] ?? null), fn ($query) => $query->where(function ($query) use ($filters) {
                $term = '%'.trim($filters['location']).'%';
                $query->where('source_name', 'like', $term)->orWhere('title', 'like', $term)
                    ->orWhere('nepaliTitle', 'like', $term)->orWhere('description', 'like', $term)
                    ->orWhere('nepaliDescription', 'like', $term);
            }))
            ->when($filters['category'] ?? null, fn ($query, $category) => $query->whereRaw(Notice::CATEGORY_SQL.' = ?', [$category]))
            ->when($filters['days'] ?? null, fn ($query, $days) => $query->whereRaw('COALESCE(publish_at, created_at) >= ?', [now()->subDays((int) $days)]))
            ->orderByRaw('COALESCE(publish_at, created_at) '.$direction)->orderBy('id', $direction)
            ->paginate(15)->withQueryString();

        return view('learner.notices', compact('items', 'filters'));
    }
    public function account(Request $request){
        $progress=app(\App\Services\LearnerProgress::class)->forUser($request->user()->id);
        $attempts=LearnerPracticeAttempt::where('user_id',$request->user()->id)->whereNotNull('completed_at')->latest('id')->paginate(10);
        $total=LearnerPracticeAttempt::where('user_id',$request->user()->id)->whereNotNull('completed_at')->count();
        $nextStep=app(\App\Services\LearnerNextStep::class)->forUser($request->user()->id);
        $enrollments=$request->user()->schoolMemberships()->where('role','Student')->with('school')->latest('id')->get();
        $premiumActive=$request->user()->hasPremium();
        // Same rule as User::hasPremium(): a practice enrollment only
        // carries Premium while the school is still practice.
        $schoolPremium=$enrollments->contains(fn($e)=>$e->isEnrollmentActive() && $e->school?->status==='Approved' && (!$e->isPracticeBooking() || $e->school->isPracticeBooking()));
        return view('learner.account',compact('attempts','total','progress','nextStep','enrollments','premiumActive','schoolPremium'));
    }
}
