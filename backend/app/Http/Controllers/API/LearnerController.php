<?php
namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Learner\LibraryController;
use App\Models\{LearnerBookmark,LearnerPracticeAttempt,Question,PremiumChatTurn};
use App\Services\{LearnerProgress,PracticeRevision};
use App\Support\{LearnerContent,ReportableContent};
use Illuminate\Http\Request;

class LearnerController extends Controller
{
    public function catalog(Request $request)
    {
        // Same auto-update as the web Premium page, for the mobile app:
        // the app refreshes this endpoint when it resumes, so a payment
        // made on the website (or a closed gateway tab) is verified here
        // and Premium flips on in the app without a manual check.
        // Throttled to once per 10 minutes per user.
        if($user=$request->user('sanctum')){
            $key='catalog_auto_verify:'.$user->id;
            if(!\Illuminate\Support\Facades\Cache::has($key)){
                \Illuminate\Support\Facades\Cache::put($key,true,600);
                $pending=\App\Models\PremiumPayment::where('user_id',$user->id)->where('status','Pending')->where('created_at','>=',now()->subDay())->latest()->limit(3)->get();
                foreach($pending as $p){try{app(\App\Services\PremiumGateway::class)->verify($p);}catch(\Throwable $e){}}
            }
        }
        return response()->json(['data'=>[
            'types'=>collect(LibraryController::TYPES)->map(fn($entry,$type)=>['type'=>$type,'title'=>__($entry[1])])->values(),
            'categories'=>Question::where('status','Published')->distinct()->orderBy('category')->pluck('category'),
            'languages'=>['en','ne'],
            'premium'=>array_merge(['active'=>(bool)($request->user('sanctum')?->is_active && $request->user('sanctum')?->hasPremium()),'daily_chat_limit'=>config('premium.daily_chat_limit')],app(\App\Services\PremiumOffer::class)->summary()),
        ]]);
    }

    public function resource(string $type, $item): array
    {
        $field=LibraryController::TYPES[$type][2];
        return [
            'bookmark_id'=>($user=request()->user('sanctum'))?LearnerBookmark::where('user_id',$user->id)->where('content_type',$type)->where('content_id',$item->id)->value('id'):null,
            'id'=>$item->id,'type'=>$type,'title'=>LearnerContent::text($item,$field),
            'description'=>LearnerContent::text($item,'description'),
            'language'=>$item->language ?? null,'file_type'=>$item->file_type ?? null,
            'category'=>$item->category ?? null,
            // Notices carry their publish time (Nepal offset, like the
            // legacy notice API); other types have none.
            'publish_at'=>$type==='notice'?$item->publish_at?->copy()->setTimezone('Asia/Kathmandu')->toIso8601String():null,
            'original_published_at'=>$type==='notice'?$item->originalPublishedAt()?->copy()->setTimezone('Asia/Kathmandu')->toIso8601String():null,
            // Null for an imported notice with no recorded original
            // date; never its import/publish/created date. An
            // announcement's display date is its own publish date.
            'display_date'=>$type==='notice'?$item->displayDate()?->copy()->setTimezone('Asia/Kathmandu')->toIso8601String():null,
            'is_announcement'=>$type==='notice'?$item->isAnnouncement():null,
            'original_date_unknown'=>$type==='notice'?$item->hasUnknownOriginalDate():null,
            'expires_at'=>$type==='notice'?$item->expires_at?->copy()->setTimezone('Asia/Kathmandu')->toIso8601String():null,
            'media_url'=>method_exists($item,'getFirstMediaUrl')?$item->getFirstMediaUrl():null,
            'external_url'=>$type==='tutorial'?$item->videoLink:($type==='notice'?$item->link:null),
        ];
    }

    public function library(Request $request, string $type)
    {
        abort_unless(isset(LibraryController::TYPES[$type]),404);
        [$class,,$field]=LibraryController::TYPES[$type];
        $data=$request->validate(['q'=>'nullable|string|max:100','language'=>'nullable|in:English,Nepali','page'=>'sometimes|integer|min:1','flashcards'=>'sometimes|boolean',
            'category'=>'nullable|in:Exam,Licence,Renewal,Vehicle,General,Mandatory,Prohibitory,Warning,Information,distribution,exam,licence,renewal,vehicle,general',
            'location'=>'nullable|string|max:100','period'=>'nullable|in:30d,year','days'=>'nullable|integer|min:1|max:365']);
        $query=$class::query();
        if($type==='notice')$query->visibleToLearners()->with('governmentImport');else $query->with('media');
        $like=\App\Support\SearchLike::operator($query);
        if(!empty($data['q']))$query->where($field,$like,'%'.$data['q'].'%');
        if(in_array($type,['question-bank','exam-information']) && !empty($data['language']))$query->where('language',$data['language']);
        if($type==='traffic-sign' && $request->boolean('flashcards'))$query->whereHas('media');
        if($type==='traffic-sign' && !empty($data['category']))$query->where('category',$data['category']);
        if($type==='notice'){
            // Same category/location/period rules as the web notices
            // library, including the licence-distribution shortcut.
            if(($data['period'] ?? null)==='30d')$query->whereDisplayDateAtLeast(now()->subDays(30));
            if(($data['period'] ?? null)==='year')$query->whereDisplayDateAtLeast(now()->startOfYear());
            if(!empty($data['days']))$query->whereDisplayDateAtLeast(now()->subDays((int)$data['days']));
            if(!empty($data['category'])){
                if($data['category']==='distribution')$query->where(fn($q)=>$q->where('title',$like,'%licence%')->orWhere('title',$like,'%distribution%')->orWhere('title',$like,'%printed%'));
                else $query->where('category',ucfirst($data['category']));
            }
            if(!empty($data['location']))$query->where(fn($q)=>$q->where('title',$like,'%'.$data['location'].'%')->orWhere('description',$like,'%'.$data['location'].'%'));
            $query->orderByDisplayDate()->orderByDesc('id');
        }else $query->latest('id');
        $page=$query->paginate(12);
        return response()->json(['data'=>$page->getCollection()->map(fn($item)=>$this->resource($type,$item)),
            'next_page'=>$page->hasMorePages()?$page->currentPage()+1:null]);
    }

    public function detail(string $type,int $id)
    {
        abort_unless(isset(LibraryController::TYPES[$type]),404);
        $item=ReportableContent::visible($type,$id);abort_unless($item,404);
        return response()->json(['data'=>$this->resource($type,$item)]);
    }

    // Grouped search across every library type, same query and
    // PostgreSQL-safe ranking as the web library search page.
    public function librarySearch(Request $request)
    {
        $data=$request->validate(['q'=>'nullable|string|max:100']);
        $q=trim($data['q'] ?? '');
        $groups=[];
        foreach(LibraryController::searchGroups($q) as $type=>$group){
            $groups[$type]=['title'=>__($group['title']),
                'items'=>$group['items']->map(fn($item)=>$this->resource($type,$item))->values()];
        }
        return response()->json(['data'=>['q'=>$q,'groups'=>(object)$groups]]);
    }

    // Same public offline pack as the web download (version and
    // generated_at included), as plain JSON for the app to cache.
    public function offlinePack()
    {
        return response()->json(['data'=>app(\App\Http\Controllers\Learner\OfflinePackController::class)->packData()]);
    }

    public function account(Request $request, LearnerProgress $progress)
    {
        $user=$request->user();
        $attempts=LearnerPracticeAttempt::where('user_id',$user->id)->latest('id')->paginate(10);
        return response()->json(['data'=>[
            'user'=>$user->only(['id','name','email','phoneNumber','email_verified_at']),
            'premium'=>$user->hasPremium(),'mfa_enabled'=>(bool)$user->mfa_secret,
            'progress'=>$progress->forUser($user->id),
            'next_step'=>app(\App\Services\LearnerNextStep::class)->forUser($user->id),
            'attempts'=>$attempts->getCollection()->map(fn($a)=>['id'=>$a->id,'score'=>$a->score,'total'=>count($a->questions),'completed_at'=>$a->completed_at,'expires_at'=>$a->expires_at,'status'=>$a->completed_at?'completed':($a->expires_at->isPast()?($a->mode==='mock'?'results_pending':'expired'):'active')]),
            'next_page'=>$attempts->hasMorePages()?$attempts->currentPage()+1:null,
        ]]);
    }

    public function saved(Request $request)
    {
        $page=LearnerBookmark::where('user_id',$request->user()->id)->latest('id')->paginate(12);
        return response()->json(['data'=>$page->getCollection()->map(function($bookmark){
            $item=ReportableContent::visible($bookmark->content_type,$bookmark->content_id);
            return ['bookmark_id'=>$bookmark->id,'resource'=>$item?$this->resource($bookmark->content_type,$item):null];
        }), 'next_page'=>$page->hasMorePages()?$page->currentPage()+1:null]);
    }

    public function save(Request $request,string $type,int $id)
    {
        abort_unless(isset(LibraryController::TYPES[$type]) && ReportableContent::visible($type,$id),404);
        $bookmark=LearnerBookmark::firstOrCreate(['user_id'=>$request->user()->id,'content_type'=>$type,'content_id'=>$id]);
        return response()->json(['data'=>['bookmark_id'=>$bookmark->id],'message'=>__('Resource saved.')]);
    }

    public function unsave(Request $request,int $id)
    {
        LearnerBookmark::where('user_id',$request->user()->id)->findOrFail($id)->delete();
        return response()->json(['message'=>__('Saved resource removed.')]);
    }

    // Simple mistake review is free, same as the web revision page;
    // the personalized set (practice start) and AI coach stay Premium.
    public function revision(Request $request,PracticeRevision $revision)
    {
        $display=app(\App\Services\QuestionExplanationDisplay::class);
        return response()->json(['data'=>$revision->questions($request->user()->id)->map(function($q)use($display){
            $explanation=$display->forQuestion($q);
            return $q->only(['id','question','category','correctOption','option1','option2','option3','option4','image_url'])
                +['explanation'=>$explanation['text'],'explanation_is_fallback'=>$explanation['is_fallback'],
                'image_alt'=>$q->image_url?$q->imageAltText():null];
        })->values()]);
    }

    public function chat(Request $request)
    {
        abort_unless($request->user()->hasPremium(),403);
        return response()->json(['data'=>PremiumChatTurn::where('user_id',$request->user()->id)->latest('id')->limit(20)->get(['id','message','answer','status'])->reverse()->values()]);
    }
    public function payments(Request $request)
    {
        $page=\App\Models\PremiumPayment::where('user_id',$request->user()->id)->latest()->paginate(10);
        return response()->json(['data'=>$page->getCollection()->map(fn($p)=>$p->only(['id','gateway','amount_paisa','status','paid_at','access_until','created_at'])),'next_page'=>$page->hasMorePages()?$page->currentPage()+1:null]);
    }
    public function verifyPayment(Request $request,string $id,\App\Services\PremiumGateway $gateway)
    {
        $payment=\App\Models\PremiumPayment::where('user_id',$request->user()->id)->findOrFail($id);
        try{$paid=$gateway->verify($payment);}catch(\Throwable $e){return response()->json(['message'=>'Payment could not be verified yet. If money was deducted, do not pay again; contact support.'],503);}
        return response()->json(['message'=>$paid?'Payment verified. Premium access is active.':'Payment is not confirmed yet. Check again later if money was deducted.']);
    }

}
