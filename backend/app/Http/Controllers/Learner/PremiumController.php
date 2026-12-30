<?php
namespace App\Http\Controllers\Learner;
use App\Models\{User,PremiumChatTurn};
use App\Services\{PracticeRevision,LearnerChat};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class PremiumController extends \App\Http\Controllers\Controller {
    public function index(\App\Services\PremiumGateway $gateway){
        // Auto-update after payment, without a manual "check status" tap:
        // if the payer closed the gateway tab instead of returning, their
        // next Premium visit re-checks recent pending payments against
        // the gateway and credits Premium if one is paid. Throttled to
        // once per 5 minutes per session so page loads don't hammer
        // the gateways. Guests have no payments, so this is a no-op.
        if(auth()->check()){
            $last=session('premium_auto_verify_at');
            if(!$last || now()->diffInMinutes($last)>=5){
                session(['premium_auto_verify_at'=>now()]);
                $pending=\App\Models\PremiumPayment::where('user_id',auth()->id())->where('status','Pending')->where('gateway','!=','manual')->where('created_at','>=',now()->subDay())->latest()->limit(3)->get();
                foreach($pending as $p){try{$gateway->verify($p);}catch(\Throwable $e){}}
            }
        }
        return view('learner.premium');
    }
    public function requestUpgrade(Request $request){
        if($request->user()->hasPremium())return $request->expectsJson()?response()->json(['message'=>__('Premium is active')]):redirect()->route('learn.premium');
        $data=$request->validate(['message'=>['nullable','string','max:2000']]);
        $message=trim($data['message'] ?? '');
        $ticket=DB::transaction(function()use($request,$message){
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $existing=\App\Models\SupportTicket::where('user_id',$request->user()->id)->where('subject','Premium upgrade request')->whereIn('status',['New','In Progress'])->first();
            if($existing)return $existing;
            return \App\Models\SupportTicket::firstOrCreate([
                'user_id'=>$request->user()->id,'type'=>'Feature request','subject'=>'Premium upgrade request','status'=>'New',
            ],['message'=>$message!==''?$message:__('I would like Premium access to the study chatbot and personalized revision modules. Please let me know the upgrade arrangements.')]);
        });
        if($request->expectsJson())return response()->json(['data'=>['ticket_id'=>$ticket->id],'message'=>__('Your Premium request is with the admin team. No payment has been taken.')]);
        return redirect()->route('learn.support.show',$ticket)->with('success',__('Your Premium request is with the admin team. No payment has been taken.'));
    }
    public function modules(Request $request,PracticeRevision $revision){
        $modules=$revision->questions($request->user()->id)->groupBy('category');
        $weakTopics=$revision->weakTopics($request->user()->id);
        return view('learner.revision',compact('modules','weakTopics'));
    }
    public function chat(Request $request,PracticeRevision $revision){
        $request->validate(['question_id'=>'nullable|integer']);
        $focus=$request->filled('question_id')?$revision->questions($request->user()->id)->firstWhere('id',(int)$request->question_id):null;
        if($request->filled('question_id'))abort_unless($focus,404);
        $turns=PremiumChatTurn::where('user_id',$request->user()->id)->latest('id')->limit(20)->get()->reverse();
        return view('learner.chat',compact('turns','focus'));
    }
    public function message(Request $request,LearnerChat $chat,PracticeRevision $revision){
        $data=$request->validate(['message'=>'required|string|max:2000','question_id'=>'nullable|integer']);
        $questions=$revision->questions($request->user()->id);
        if(!empty($data['question_id'])){
            $focus=$questions->firstWhere('id',(int)$data['question_id']);abort_unless($focus,404);
            $questions=collect([$focus]);
        }
        if(!config('pdf-translation.gemini_key'))return $request->expectsJson()?response()->json(['message'=>__('The study chatbot is not configured yet.')],503):back()->with('error',__('The study chatbot is not configured yet. Your revision modules are still available.'));
        $turn=DB::transaction(function()use($request,$data){
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $start=now('Asia/Kathmandu')->startOfDay()->setTimezone(config('app.timezone'));
            // Failed provider turns are refunded: only completed (and
            // still-pending, to block parallel bypass) turns count.
            $count=PremiumChatTurn::where('user_id',$request->user()->id)->where('created_at','>=',$start)->whereIn('status',['Complete','Pending'])->count();
            if($count>=max(0,config('premium.daily_chat_limit')))throw \Illuminate\Validation\ValidationException::withMessages(['message'=>__('You have reached today’s chat limit. Try again tomorrow (Nepal time).')]);
            return PremiumChatTurn::create(['user_id'=>$request->user()->id,'message'=>$data['message']]);
        });
        try {
            $history=PremiumChatTurn::where('user_id',$request->user()->id)->where('status','Complete')->where('id','<',$turn->id)->latest('id')->limit(4)->get()->reverse();
            $answer=$chat->answer($data['message'],$history,$questions);
            $turn->update(['answer'=>$answer,'status'=>'Complete']);
        }catch(\App\Services\AiUsageLimitException $e){
            $turn->update(['status'=>'Failed','error'=>\App\Support\AiFailureReason::fromMessage($e->getMessage())]);
            if($request->expectsJson())return response()->json(['message'=>__($e->getMessage())],429);
            return redirect()->route('learn.premium.chat')->with('error',__($e->getMessage()));
        }catch(\Throwable $e){
            // Keep the reason on the turn itself: the live site has no
            // readable log (Render free has no shell, and the stderr
            // channel does not surface in the log view), so the admin
            // dashboard shows the last failures with their reason.
            // Only the plain-English category is stored, never the
            // raw provider message.
            $turn->update(['status'=>'Failed','error'=>\App\Support\AiFailureReason::fromMessage($e->getMessage())]);
            app(\App\Services\Monitoring::class)->externalFailure('gemini','premium_chat',$e);
            report($e);
            if($request->expectsJson())return response()->json(['message'=>__('The chatbot could not respond. Please try again later.')],503);
            return redirect()->route('learn.premium.chat')->with('error',__('The chatbot could not respond. Please try again later.'));
        }
        if($request->expectsJson())return response()->json(['answer'=>$answer]);
        return redirect()->route('learn.premium.chat',array_filter(['question_id'=>$data['question_id'] ?? null]));
    }
}
