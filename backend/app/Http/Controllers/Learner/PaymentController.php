<?php
namespace App\Http\Controllers\Learner;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Models\PremiumPayment;
use App\Services\PremiumGateway;
class PaymentController extends \App\Http\Controllers\Controller {
    public function index(Request $r){return view('learner.payments',['payments'=>PremiumPayment::where('user_id',$r->user()->id)->latest()->paginate(10)]);}
    // Manual payment: the learner has already paid by bank transfer or
    // to the owner's personal wallet. Only the reference is recorded
    // here; Premium activates when an admin approves it.
    public function manual(Request $r){
        abort_unless(config('payments.manual.enabled') && (int)config('payments.amount_paisa')>=1000,503,__('Manual payment is not available yet.'));
        if($r->user()->hasPremium())return redirect()->route('learn.premium')->with('success',__('Premium is active'));
        $methods=$this->manualMethods();
        $data=$r->validate([
            'method'=>['required',Rule::in($methods)],
            'sender_name'=>['required','string','max:100'],
            'sender'=>['required','string','max:100'],
            'screenshot'=>['nullable','image','mimes:jpg,jpeg,png,webp','max:5120'],
            'note'=>['nullable','string','max:500'],
        ]);
        $existing=PremiumPayment::where('user_id',$r->user()->id)->where('gateway','manual')->where('status','Pending')->first();
        if($existing)return redirect()->route('learn.payments.show',$existing)->with('error',__('You already have a manual payment waiting for review.'));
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
        $p=PremiumPayment::create(['id'=>$id,'user_id'=>$r->user()->id,'gateway'=>'manual','live'=>true,'amount_paisa'=>config('payments.amount_paisa'),'access_days'=>config('payments.lifetime')?0:config('payments.days'),'provider_id'=>null,'manual_method'=>$data['method'],'manual_sender'=>$data['sender'],'manual_sender_name'=>$data['sender_name'],'manual_screenshot_path'=>$screenshotPath,'manual_note'=>$data['note']??null]);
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
        $p=PremiumPayment::create(['id'=>(string)Str::uuid(),'user_id'=>$r->user()->id,'gateway'=>$data['gateway'],'live'=>config('payments.live'),'merchant'=>$data['gateway']==='esewa'?config('payments.esewa_code'):null,'amount_paisa'=>config('payments.amount_paisa'),'access_days'=>config('payments.lifetime')?0:config('payments.days')]);
        try {
            if($p->gateway==='khalti')return redirect()->away($gateway->startKhalti($p));
            return response()->view('learner.checkout',['payment'=>$p]+$gateway->esewaForm($p))->header('Cache-Control','private, no-store');
        }catch(\Throwable $e){$p->update(['status'=>'Initiation failed']);return redirect()->route('learn.payments.show',$p)->with('error',__('Checkout could not start. No Premium access has been added.'));}
    }
    public function show(Request $r,string $id){return view('learner.payment',['payment'=>PremiumPayment::where('user_id',$r->user()->id)->findOrFail($id)]);}
    public function verify(Request $r,string $id,PremiumGateway $gateway){
        $p=PremiumPayment::where('user_id',$r->user()->id)->findOrFail($id);
        try{$paid=$gateway->verify($p);}catch(\Throwable $e){
            if($r->expectsJson())return response()->json(['paid'=>false,'status'=>$p->status],200);
            return redirect()->route('learn.payments.show',$p)->with('error',__('Payment could not be verified yet. If money was deducted, do not pay again; check the status later or contact support.'));
        }
        if($r->expectsJson())return response()->json(['paid'=>$paid,'status'=>$p->fresh()->status]);
        return redirect()->route('learn.payments.show',$p)->with($paid?'success':'error',$paid?__('Payment verified. Premium access is active.'):__('Payment is not confirmed yet. Check again later if money was deducted.'));
    }
}
