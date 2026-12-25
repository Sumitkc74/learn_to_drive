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
    private function demoRefusal(Request $r){
        // Demo student already has Premium; real money must never move
        // on a throwaway demo account.
        return ($r->user()->is_demo ?? false)
            ? redirect()->route('learn.premium')->with('error',__('Demo accounts already have Premium, so payments are turned off for them. Create a real account to pay.'))
            : null;
    }
    public function index(Request $r){return view('learner.payments',['payments'=>PremiumPayment::where('user_id',$r->user()->id)->latest()->paginate(10)]);}
    // Manual payment: the learner has already paid by bank transfer or
    // to the owner's personal wallet. Only the reference is recorded
    // here; Premium activates when an admin approves it.
    public function manual(Request $r,PremiumGateway $gateway){
        if($refusal=$this->demoRefusal($r))return $refusal;
        abort_unless(app(\App\Services\PremiumOffer::class)->manualAvailable(),503,__('Manual payment is not available yet.'));
        // Block only a lifetime paid holder. Enrolment or timed
        // Premium may still buy (timed access stacks), matching the
        // gateway checkout rule.
        if($gateway->hasLifetimePaidPremium($r->user()->id))return redirect()->route('learn.premium')->with('success',__('You already have lifetime Premium access.'));
        try{$accessDays=$gateway->configuredAccessDays();}catch(\Throwable $e){abort(503,__('Manual payment is not available yet.'));}
        // A stale manual submission expires on access instead of
        // blocking a new one forever.
        app(\App\Services\PaymentExpiry::class)->expireStalePremium($r->user()->id,'manual');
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
        if($this->normalizeReference($reference)==='')throw ValidationException::withMessages(['reference'=>__('Enter the transaction reference from your payment.')]);
        // A demo account's simulated reference is stored prefixed, so
        // it cannot burn (unique provider_id) a reference a real
        // learner really paid with.
        // Fast pre-checks before storing any screenshot; the locked
        // transaction below re-checks them so concurrent submissions
        // cannot create two pending payments or reuse one reference.
        $existing=PremiumPayment::where('user_id',$r->user()->id)->where('gateway','manual')->where('status','Pending')->first();
        if($existing)return redirect()->route('learn.payments.show',$existing)->with('error',__('You already have a manual payment waiting for review.'));
        if($this->referenceTaken($reference))throw ValidationException::withMessages(['reference'=>__('This transaction reference has already been submitted.')]);
        $id=(string)Str::uuid();
        $screenshotPath=null;
        if ($r->hasFile('screenshot')) {
            try {
                $screenshotPath=$r->file('screenshot')->storeAs('manual-payment-proofs/'.$id, 'proof.'.$r->file('screenshot')->extension(), 'learning-content');
            } catch (\Throwable $e) {
                app(\App\Services\Monitoring::class)->externalFailure('storage','manual_payment_screenshot',$e);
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
                if($this->referenceTaken($reference,true))throw ValidationException::withMessages(['reference'=>__('This transaction reference has already been submitted.')]);
                // Demo (practice) submissions are not live payments;
                // real receiving details mean real money, so live —
                // except a demo account's simulation, which is never
                // live money even when real details are configured.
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
    // References are compared normalized (trimmed, uppercased, spaces
    // and hyphens removed) across manual payments only, so the same
    // real transaction cannot be resubmitted as "txn-123", "TXN 123"
    // and "TXN123". The reference as entered (trimmed) is stored so
    // the admin can match it against the receiving account statement.
    private function normalizeReference(?string $reference):string {
        return strtoupper(preg_replace('/[\s-]+/','',trim((string)$reference)));
    }
    private function referenceTaken(string $reference,bool $lock=false):bool {
        $normalized=$this->normalizeReference($reference);
        $query=PremiumPayment::where('gateway','manual')->whereNotNull('provider_id');
        if($lock)$query->lockForUpdate();
        return $query->pluck('provider_id')->contains(fn($existing)=>$this->normalizeReference($existing)===$normalized);
    }
    // Only payment methods with receiving details configured are offered.
    public function manualMethods():array {
        return app(\App\Services\PremiumOffer::class)->manualMethods();
    }
    public function checkout(Request $r,PremiumGateway $gateway){
        if($refusal=$this->demoRefusal($r))return $refusal;
        $data=$r->validate(['gateway'=>'required|in:khalti,esewa']);
        abort_unless($gateway->ready($data['gateway']) && (int)config('payments.amount_paisa')>=1000,503,__('This payment option is not configured.'));
        // Verify-then-expire stale gateway checkouts first: one may
        // already be paid and grant lifetime access.
        app(\App\Services\PaymentExpiry::class)->expireStalePremium($r->user()->id,'gateway');
        if($gateway->hasLifetimePaidPremium($r->user()->id))return redirect()->route('learn.premium')->with('success',__('You already have lifetime Premium access.'));
        $p=PremiumPayment::create(['id'=>(string)Str::uuid(),'user_id'=>$r->user()->id,'gateway'=>$data['gateway'],'live'=>config('payments.live'),'merchant'=>$data['gateway']==='esewa'?config('payments.esewa_code'):null,'amount_paisa'=>config('payments.amount_paisa'),'access_days'=>$gateway->configuredAccessDays()]);
        try {
            if($p->gateway==='khalti')return redirect()->away($gateway->startKhalti($p));
            return response()->view('learner.checkout',['payment'=>$p]+$gateway->esewaForm($p))->header('Cache-Control','private, no-store');
        }catch(\Throwable $e){app(\App\Services\Monitoring::class)->externalFailure($p->gateway,'premium_checkout',$e);$p->update(['status'=>'Initiation failed']);return redirect()->route('learn.payments.show',$p)->with('error',__('Checkout could not start. No Premium access has been added.'));}
    }
    public function show(Request $r,string $id){return view('learner.payment',['payment'=>PremiumPayment::where('user_id',$r->user()->id)->findOrFail($id)]);}
    public function verify(Request $r,string $id,PremiumGateway $gateway){
        $p=PremiumPayment::where('user_id',$r->user()->id)->findOrFail($id);
        if($p->gateway==='manual'){
            if($r->expectsJson())return response()->json(['paid'=>$p->status==='Paid','status'=>$p->status]);
            return redirect()->route('learn.payments.show',$p)->with('error',__('Your manual payment is waiting for review.'));
        }
        try{$paid=$gateway->verify($p);}catch(\Throwable $e){app(\App\Services\Monitoring::class)->externalFailure($p->gateway,'premium_verify',$e);
            if($r->expectsJson())return response()->json(['paid'=>false,'status'=>$p->status],200);
            return redirect()->route('learn.payments.show',$p)->with('error',__('Payment could not be verified yet. If money was deducted, do not pay again; check the status later or contact support.'));
        }
        if($r->expectsJson())return response()->json(['paid'=>$paid,'status'=>$p->fresh()->status]);
        return redirect()->route('learn.payments.show',$p)->with($paid?'success':'error',$paid?__('Payment verified. Premium access is active.'):__('Payment is not confirmed yet. Check again later if money was deducted.'));
    }
}
