<?php
namespace App\Http\Controllers\Learner;
use App\Http\Controllers\Controller;
use App\Models\{LessonBooking,SchoolLessonPayment};
use App\Services\{PaymentExpiry,SchoolLessonGateway};
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Cache};
use Illuminate\Support\Str;
class SchoolPaymentController extends Controller {
    // One lock per booking shared by checkout (switch/revive) and
    // start, so switching gateway can never interleave with a
    // checkout initiation storing its provider reference.
    private function checkoutLock(int $booking){
        return Cache::lock('school-checkout-booking-'.$booking,40);
    }
    public function checkout(Request $r,int $booking){
        $data=$r->validate(['gateway'=>'required|in:khalti,esewa']);
        // Ownership first: another learner's booking is a 404 even
        // when payments are not configured.
        LessonBooking::where('learner_id',$r->user()->id)->findOrFail($booking);
        try {
            $p=$this->checkoutLock($booking)->block(2,fn()=>$this->checkoutLocked($r,$booking,$data['gateway']));
        } catch(LockTimeoutException $e){
            return back()->with('error',__('School checkout is busy. Try again in a moment.'));
        }
        return redirect()->route('learn.lesson-payment.show',$p->id);
    }
    private function checkoutLocked(Request $r,int $booking,string $gateway):SchoolLessonPayment{
        $gatewayService=app(SchoolLessonGateway::class);
        $bookingModel=LessonBooking::where('learner_id',$r->user()->id)->findOrFail($booking);
        abort_if($bookingModel->isPracticeBooking(),422,__('Practice bookings cannot be paid online.'));
        $existing=SchoolLessonPayment::where('lesson_booking_id',$booking)->first();
        $justVerifiedUnpaid=false;
        if($existing && $existing->status==='Pending'){
            // Expiry on access: a stale checkout is verified first,
            // then expired, so it can be revived below instead of
            // blocking this booking forever.
            app(PaymentExpiry::class)->expireSchoolPayment($existing);
            $existing=$existing->fresh();
            $justVerifiedUnpaid=$existing->status==='Expired';
        }
        if($existing && $existing->status==='Expired' && !$justVerifiedUnpaid){
            // Never revive (and risk a second charge) while the old
            // checkout could already be paid and unverifiable.
            try {
                if($gatewayService->verify($existing))return $existing->fresh();
            } catch(\Throwable $e){
                report($e);
                abort(422,__('Payment verification is unavailable. Try again later before paying again.'));
            }
            $existing=$existing->fresh();
        }
        return DB::transaction(function()use($r,$booking,$gateway,$gatewayService){
            $b=LessonBooking::where('learner_id',$r->user()->id)->lockForUpdate()->findOrFail($booking);
            // Practice bookings are simulated: never eligible for real
            // checkout, even after the school flips to live (stored mode).
            abort_if($b->isPracticeBooking(),422,__('Practice bookings cannot be paid online.'));
            $p=SchoolLessonPayment::where('lesson_booking_id',$b->id)->lockForUpdate()->first();
            if($p && !in_array($p->status,['Pending','Expired'],true))return $p;
            abort_unless($b->status==='Booked' && $b->lesson->starts_at->isFuture() && \App\Models\DrivingLesson::availableProvider()->whereKey($b->driving_lesson_id)->exists(),422);
            abort_if($b->lesson->price_npr<10,422);
            $live=(bool)config('schools.payments_live');
            $merchant=$gateway==='esewa'?config('payments.esewa_code'):null;
            if(!$p){
                // Creating a payment starts a new checkout: gated.
                abort_unless($gatewayService->ready($gateway),422,__('Online lesson payments are not configured.'));
                $p=new SchoolLessonPayment; $p->forceFill(['id'=>(string)Str::uuid(),'lesson_booking_id'=>$b->id,'amount_paisa'=>$b->lesson->price_npr*100,'gateway'=>$gateway,'live'=>$live,'merchant'=>$merchant,
                    // Copy the booking-time rate snapshot; legacy bookings
                    // without one snapshot the current agreed rate now.
                    'commission_percent_snapshot'=>$b->commission_percent_snapshot ?? $b->lesson->vehicle->school->effectiveCommissionPercent()])->save();
                return $p;
            }
            $switching=$p->status==='Expired' || $p->gateway!==$gateway || (bool)$p->live!==$live
                || ($gateway==='esewa' && $p->merchant!==$merchant);
            if(!$switching){
                // Same gateway/environment on an existing pending
                // payment just resumes it; it is not a new checkout,
                // so the kill-switch does not strand it here (start
                // and verify keep their own rules).
                return $p;
            }
            if($p->status==='Pending' && $p->gateway===$gateway && !$gatewayService->ready($gateway)){
                // Only the environment/merchant drifted and new
                // checkouts are off: keep the existing payment as-is
                // so its already-paid attempt still verifies.
                return $p;
            }
            // Switching gateway/environment or reviving an expired
            // payment starts a new checkout attempt: gated.
            abort_unless($gatewayService->ready($gateway),422,__('Online lesson payments are not configured.'));
            // Snapshot the outgoing attempt (provider reference,
            // environment and amount included) before clearing
            // checkout state, so paying in the original checkout tab
            // still verifies against the kept attempt instead of
            // being lost.
            $kept=$p->attempts()->where('gateway',$p->gateway)
                ->where(fn($q)=>$p->provider_id===null?$q->whereNull('provider_id'):$q->where('provider_id',$p->provider_id))
                ->where(fn($q)=>$p->merchant===null?$q->whereNull('merchant'):$q->where('merchant',$p->merchant))
                ->lockForUpdate()->first();
            if($kept && ($kept->live===null || $kept->amount_paisa===null))
                $kept->update(['live'=>$kept->live ?? (bool)$p->live,'amount_paisa'=>$kept->amount_paisa ?? $p->amount_paisa]);
            if(!$kept){ $attempt=new \App\Models\SchoolLessonPaymentAttempt;
                $attempt->forceFill(['id'=>(string)Str::uuid(),'school_lesson_payment_id'=>$p->id,'gateway'=>$p->gateway,'merchant'=>$p->merchant,'provider_id'=>$p->provider_id,'checkout_url'=>$p->checkout_url,'live'=>(bool)$p->live,'amount_paisa'=>$p->amount_paisa])->save(); }
            $p->update(['gateway'=>$gateway,'merchant'=>$merchant,'live'=>$live,'provider_id'=>null,'checkout_url'=>null,
                'status'=>'Pending','expired_at'=>null,'transaction_id'=>null,'paid_at'=>null,
                'amount_paisa'=>$b->lesson->price_npr*100,
                'commission_percent_snapshot'=>$b->commission_percent_snapshot ?? $p->commission_percent_snapshot ?? $b->lesson->vehicle->school->effectiveCommissionPercent()]);
            return $p;
        });
    }
    public function show(Request $r,string $payment){
        $p=SchoolLessonPayment::whereHas('booking',fn($q)=>$q->where('learner_id',$r->user()->id))->findOrFail($payment);
        // Rendering a receipt never initiates or verifies a payment.
        return view('learner.lessons.receipt',['payment'=>$p]);
    }
    public function start(Request $r,string $payment){
        $p=SchoolLessonPayment::whereHas('booking',fn($q)=>$q->where('learner_id',$r->user()->id))->findOrFail($payment);
        abort_if($p->booking->isPracticeBooking(),422,__('Practice bookings cannot be paid online.'));
        try {
            $checkout=$this->checkoutLock($p->lesson_booking_id)->block(2,function()use($p){
                $fresh=$p->fresh();
                if($fresh->status==='Pending')app(PaymentExpiry::class)->expireSchoolPayment($fresh);
                $fresh=$fresh->fresh();
                abort_unless($fresh->status==='Pending' && $fresh->booking->status==='Booked' && $fresh->booking->lesson->starts_at->isFuture(),422);
                abort_unless(\App\Models\DrivingLesson::availableProvider()->whereKey($fresh->booking->driving_lesson_id)->where('cancelled',false)->exists(),422);
                return app(SchoolLessonGateway::class)->start($fresh);
            });
        }
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){throw $e;}
        catch(\Throwable $e){report($e);return back()->with('error',__('School checkout is unavailable. Try again later.'));}
        if(isset($checkout['url']))return redirect()->away($checkout['url']);
        return view('learner.lessons.checkout',compact('checkout'));
    }
    public function verify(Request $r,string $payment){
        $p=SchoolLessonPayment::whereHas('booking',fn($q)=>$q->where('learner_id',$r->user()->id))->findOrFail($payment);
        abort_if($p->booking->isPracticeBooking(),422,__('Practice bookings cannot be paid online.'));
        try { $paid=app(SchoolLessonGateway::class)->verify($p); }
        catch(\Throwable $e){report($e);return back()->with('error',__('Payment verification is unavailable. Try again later.'));}
        return back()->with($paid?'success':'error',__($paid?'Payment verified.':'Payment is not confirmed yet.'));
    }
}
