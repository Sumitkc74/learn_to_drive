<?php
namespace App\Http\Controllers\Learner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Models\PremiumPayment;
use App\Models\User;
use App\Services\PremiumGateway;
class PaymentController extends \App\Http\Controllers\Controller {
    public function index(Request $r){return view('learner.payments',['payments'=>PremiumPayment::where('user_id',$r->user()->id)->latest()->paginate(10)]);}
    // Manual payment: the learner has already paid by bank transfer or
    // to the owner's personal wallet. Only the reference is recorded
    // here; Premium activates when an admin approves it.
    public function manual(Request $r,PremiumGateway $gateway){
        abort_unless(config('payments.manual.enabled') && (int)config('payments.amount_paisa')>=1000,503,__('Manual payment is not available yet.'));
        // Block only a lifetime paid holder. Enrolment or timed
        // Premium may still buy (timed access stacks), matching the
        // gateway checkout rule.
        if($gateway->hasLifetimePaidPremium($r->user()->id))return redirect()->route('learn.premium')->with('success',__('You already have lifetime Premium access.'));
        try{$accessDays=$gateway->configuredAccessDays();}catch(\Throwable $e){abort(503,__('Manual payment is not available yet.'));}
        $methods=$this->manualMethods();
        $data=$r->validate([
            'method'=>['required',Rule::in($methods)],
            'sender_name'=>['required','string','max:100'],
            'sender'=>['required','string','max:100'],
            'reference'=>['required','string','max:100'],
            'screenshot'=>['nullable','image','mimes:jpg,jpeg,png,webp','max:5120'],
            'note'=>['nullable','string','max:500'],
        ]);
        $reference=trim($data['reference']);
        // Fast pre-checks before storing any screenshot; the locked
        // transaction below re-checks them so concurrent submissions
        // cannot create two pending payments or reuse one reference.
        $existing=PremiumPayment::where('user_id',$r->user()->id)->where('gateway','manual')->where('status','Pending')->first();
        if($existing)return redirect()->route('learn.payments.show',$existing)->with('error',__('You already have a manual payment waiting for review.'));
        if(PremiumPayment::where('provider_id',$reference)->exists())throw ValidationException::withMessages(['reference'=>__('This transaction reference has already been submitted.')]);
        $id=(string)Str::uuid();
        $screenshotPath=null;
        if ($r->hasFile('screenshot')) {
            try {
                $screenshotPath=$r->file('screenshot')->storeAs('manual-payment-proofs/'.$id, 'proof.'.$r->file('screenshot')->extension(), 'learning-content');
            } catch (\Throwable $e) {
                report($e);
                return redirect()->back()->withInput()->with('error',__('Your screenshot could not be saved. Try again, or submit without it.'));
            }
        }
        try {
            $p=DB::transaction(function()use($r,$gateway,$data,$reference,$id,$screenshotPath,$accessDays){
                User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();
                if($gateway->hasLifetimePaidPremium($r->user()->id))throw ValidationException::withMessages(['reference'=>__('You already have lifetime Premium access.')]);
                $existing=PremiumPayment::where('user_id',$r->user()->id)->where('gateway','manual')->where('status','Pending')->lockForUpdate()->first();
                if($existing)return $existing;
                if(PremiumPayment::where('provider_id',$reference)->lockForUpdate()->exists())throw ValidationException::withMessages(['reference'=>__('This transaction reference has already been submitted.')]);
                // Demo (practice) submissions are not live payments;
                // real receiving details mean real money, so live.
                return PremiumPayment::create(['id'=>$id,'user_id'=>$r->user()->id,'gateway'=>'manual','live'=>!config('payments.manual.demo'),'amount_paisa'=>config('payments.amount_paisa'),'access_days'=>$accessDays,'provider_id'=>$reference,'manual_method'=>$data['method'],'manual_sender'=>$data['sender'],'manual_sender_name'=>$data['sender_name'],'manual_screenshot_path'=>$screenshotPath,'manual_note'=>$data['note']??null]);
            });
        } catch (\Throwable $e) {
            if($screenshotPath){try{Storage::disk('learning-content')->delete($screenshotPath);}catch(\Throwable $ignored){}}
            throw $e;
        }
        if($p->id!==$id){
            if($screenshotPath){try{Storage::disk('learning-content')->delete($screenshotPath);}catch(\Throwable $ignored){}}
            return redirect()->route('learn.payments.show',$p)->with('error',__('You already have a manual payment waiting for review.'));
        }
        return redirect()->route('learn.payments.show',$p)->with('success',__('Manual payment submitted. The admin team will check your payment and activate Premium.'));
    }
    // Only payment methods with receiving details configured are offered.
    public function manualMethods():array {
        $methods=[];
        if(config('payments.manual.esewa_id'))$methods[]='esewa';
        if(config('payments.manual.khalti_id'))$methods[]='khalti';
        if(config('payments.manual.bank_details'))$methods[]='bank';
        return $methods;
    }
    public function checkout(Request $r,PremiumGateway $gateway){
        $data=$r->validate(['gateway'=>'required|in:khalti,esewa']);
        abort_unless($gateway->ready($data['gateway']) && (int)config('payments.amount_paisa')>=1000,503,__('This payment option is not configured.'));
        if($gateway->hasLifetimePaidPremium($r->user()->id))return redirect()->route('learn.premium')->with('success',__('You already have lifetime Premium access.'));
        $p=PremiumPayment::create(['id'=>(string)Str::uuid(),'user_id'=>$r->user()->id,'gateway'=>$data['gateway'],'live'=>config('payments.live'),'merchant'=>$data['gateway']==='esewa'?config('payments.esewa_code'):null,'amount_paisa'=>config('payments.amount_paisa'),'access_days'=>$gateway->configuredAccessDays()]);
        try {
            if($p->gateway==='khalti')return redirect()->away($gateway->startKhalti($p));
            return response()->view('learner.checkout',['payment'=>$p]+$gateway->esewaForm($p))->header('Cache-Control','private, no-store');
        }catch(\Throwable $e){$p->update(['status'=>'Initiation failed']);return redirect()->route('learn.payments.show',$p)->with('error',__('Checkout could not start. No Premium access has been added.'));}
    }
    public function show(Request $r,string $id){return view('learner.payment',['payment'=>PremiumPayment::where('user_id',$r->user()->id)->findOrFail($id)]);}
    public function verify(Request $r,string $id,PremiumGateway $gateway){
        $p=PremiumPayment::where('user_id',$r->user()->id)->findOrFail($id);
        if($p->gateway==='manual'){
            if($r->expectsJson())return response()->json(['paid'=>$p->status==='Paid','status'=>$p->status]);
            return redirect()->route('learn.payments.show',$p)->with('error',__('Your manual payment is waiting for review.'));
        }
        try{$paid=$gateway->verify($p);}catch(\Throwable $e){
            if($r->expectsJson())return response()->json(['paid'=>false,'status'=>$p->status],200);
            return redirect()->route('learn.payments.show',$p)->with('error',__('Payment could not be verified yet. If money was deducted, do not pay again; check the status later or contact support.'));
        }
        if($r->expectsJson())return response()->json(['paid'=>$paid,'status'=>$p->fresh()->status]);
        return redirect()->route('learn.payments.show',$p)->with($paid?'success':'error',$paid?__('Payment verified. Premium access is active.'):__('Payment is not confirmed yet. Check again later if money was deducted.'));
    }
}
