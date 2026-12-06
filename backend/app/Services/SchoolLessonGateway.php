<?php
namespace App\Services;
use App\Models\SchoolLessonPayment;
use App\Models\SchoolLessonPaymentAttempt;
use App\Models\User;
use Illuminate\Support\Facades\{Http,DB};
use Illuminate\Support\Str;

class SchoolLessonGateway {
    private function http(){return Http::connectTimeout(10)->timeout(25)->withOptions(['allow_redirects'=>false,'verify'=>config('official-content.ca_bundle') ?: true]);}
    private function khalti(bool $live):string{return $live?'https://khalti.com/api/v2':'https://dev.khalti.com/api/v2';}
    // Gate for starting a NEW checkout only. Verification of an
    // existing payment deliberately does not use this: flipping
    // test/live or turning the kill-switch off must not strand a
    // learner who already paid (see checkAttempt()).
    public function ready(string $gateway):bool {
        return config('schools.payments_enabled') && (config('schools.payments_live') || !app()->environment('production'))
            && (bool)match($gateway){'khalti'=>config('payments.khalti_key'),'esewa'=>config('payments.esewa_code') && config('payments.esewa_secret'),default=>false};
    }
    public function start(SchoolLessonPayment $p):array {
        if($p->booking?->isPracticeBooking())throw new \RuntimeException('Practice bookings cannot be paid online.');
        // Hold the payment row lock across initiation so a concurrent
        // gateway switch (which locks booking, then payment) or a
        // verify transition cannot interleave and lose the Khalti
        // provider reference this call is about to store.
        return DB::transaction(function()use($p){
            $locked=SchoolLessonPayment::whereKey($p->id)->lockForUpdate()->firstOrFail();
            if($locked->status!=='Pending')throw new \RuntimeException('School checkout unavailable.');
            if(!$this->ready($locked->gateway) || $locked->live!==(bool)config('schools.payments_live'))throw new \RuntimeException('School checkout unavailable.');
            if($locked->gateway==='khalti'){
                if($locked->checkout_url)return ['url'=>$locked->checkout_url];
                $r=$this->http()->withHeaders(['Authorization'=>'Key '.config('payments.khalti_key')])->post($this->khalti($locked->live).'/epayment/initiate/',[
                    'return_url'=>route('learn.lesson-payment.show',$locked->id),'website_url'=>url('/'),'amount'=>$locked->amount_paisa,
                    'purchase_order_id'=>$locked->id,'purchase_order_name'=>'Private driving lesson',
                ]);
                $url=$r->json('payment_url');$id=$r->json('pidx');
                if(!$r->successful() || !is_string($id) || $id==='' || !is_string($url) || parse_url($url,PHP_URL_SCHEME)!=='https'
                    || parse_url($url,PHP_URL_USER)!==null || !in_array(parse_url($url,PHP_URL_HOST),['pay.khalti.com','test-pay.khalti.com'],true))throw new \RuntimeException('School checkout unavailable.');
                $locked->update(['provider_id'=>$id,'checkout_url'=>$url]);return ['url'=>$url];
            }
            $amount=number_format($locked->amount_paisa/100,2,'.','');
            $fields=['amount'=>$amount,'tax_amount'=>'0','total_amount'=>$amount,'transaction_uuid'=>$locked->id,'product_code'=>$locked->merchant,
                'product_service_charge'=>'0','product_delivery_charge'=>'0','success_url'=>route('learn.lesson-payment.show',$locked->id),
                'failure_url'=>route('learn.lesson-payment.show',$locked->id),'signed_field_names'=>'total_amount,transaction_uuid,product_code'];
            $fields['signature']=base64_encode(hash_hmac('sha256','total_amount='.$amount.',transaction_uuid='.$locked->id.',product_code='.$locked->merchant,config('payments.esewa_secret'),true));
            return ['action'=>($locked->live?'https://epay.esewa.com.np':'https://rc-epay.esewa.com.np').'/api/epay/main/v2/form','fields'=>$fields];
        });
    }
    // Check one gateway attempt: returns the provider transaction id
    // when that attempt is paid, null when it is not (yet) paid.
    // The attempt's stored live flag and amount decide the endpoint
    // and expected total — never the current config — so an
    // already-paid attempt verifies even after a test/live flip or
    // with the payments kill-switch off. Only the credential needed
    // to ask the provider must still be configured (Khalti lookup
    // needs its key; eSewa status needs only the stored merchant).
    private function checkAttempt(SchoolLessonPayment $p,array $candidate):?string {
        $gateway=$candidate['gateway'];$merchant=$candidate['merchant'];
        $providerId=$candidate['provider_id'];$live=(bool)$candidate['live'];
        $amount=(int)$candidate['amount_paisa'];
        if($gateway==='khalti'){
            if(!$providerId)return null;
            if(!config('payments.khalti_key'))throw new \RuntimeException('School verification unavailable.');
            $r=$this->http()->withHeaders(['Authorization'=>'Key '.config('payments.khalti_key')])->post($this->khalti($live).'/epayment/lookup/',['pidx'=>$providerId]);
            if(!$r->successful())throw new \RuntimeException('Payment verification failed.');
            $d=$r->json();
            if(($d['status']??'')!=='Completed' || ($d['pidx']??'')!==$providerId || ($d['refunded']??false))return null;
            if((string)($d['total_amount']??'')!==(string)$amount)throw new \RuntimeException('Payment amount mismatch.');
            $transaction=$d['transaction_id']??null;
        }elseif($gateway==='esewa'){
            if(!$merchant)throw new \RuntimeException('School verification unavailable.');
            $r=$this->http()->get(($live?'https://epay.esewa.com.np':'https://rc.esewa.com.np').'/api/epay/transaction/status/',[
                'product_code'=>$merchant,'total_amount'=>number_format($amount/100,2,'.',''),'transaction_uuid'=>$p->id]);
            if(!$r->successful())throw new \RuntimeException('Payment verification failed.');$d=$r->json();
            if(($d['status']??'')!=='COMPLETE')return null;
            if(($d['transaction_uuid']??'')!==$p->id || ($d['product_code']??'')!==$merchant || !is_numeric($d['total_amount']??null)
                || (int)round((float)$d['total_amount']*100)!==$amount)throw new \RuntimeException('Payment amount mismatch.');
            $transaction=$d['ref_id']??null;
        }else{
            throw new \RuntimeException('School verification unavailable.');
        }
        if(!is_string($transaction) || $transaction==='')throw new \RuntimeException('Missing transaction reference.');
        return $transaction;
    }
    // Every distinct attempt that could have taken money: the
    // payment's current gateway state first, then each kept earlier
    // attempt. eSewa attempts under one merchant are the same
    // transaction (keyed by payment id), so they are checked once.
    private function candidates(SchoolLessonPayment $p):array {
        $all=[['gateway'=>$p->gateway,'merchant'=>$p->merchant,'provider_id'=>$p->provider_id,
            'live'=>(bool)$p->live,'amount_paisa'=>(int)$p->amount_paisa,'attempt_id'=>null,'checkout_url'=>$p->checkout_url]];
        foreach($p->attempts()->orderBy('created_at')->orderBy('id')->get() as $attempt)
            $all[]=['gateway'=>$attempt->gateway,'merchant'=>$attempt->merchant,'provider_id'=>$attempt->provider_id,
                'live'=>$attempt->live===null?(bool)$p->live:(bool)$attempt->live,
                'amount_paisa'=>$attempt->amount_paisa===null?(int)$p->amount_paisa:(int)$attempt->amount_paisa,
                'attempt_id'=>$attempt->id,'checkout_url'=>$attempt->checkout_url];
        $seen=[];$candidates=[];
        foreach($all as $candidate){
            $key=$candidate['gateway']==='esewa'
                ? 'esewa|'.$candidate['merchant'].'|'.$candidate['amount_paisa']
                : $candidate['gateway'].'|'.$candidate['provider_id'];
            if(isset($seen[$key]))continue;
            $seen[$key]=true;$candidates[]=$candidate;
        }
        return $candidates;
    }
    private function isRecordedWinner(SchoolLessonPayment $p,array $candidate):bool {
        if(!in_array($p->status,['Paid','RefundRequested','Refunded'],true) || !$p->transaction_id)return false;
        if($candidate['gateway']!==$p->gateway)return false;
        return $candidate['gateway']==='esewa'
            ? $candidate['merchant']===$p->merchant
            : $candidate['provider_id']!==null && $candidate['provider_id']===$p->provider_id;
    }
    public function verify(SchoolLessonPayment $p):bool {
        if($p->booking?->isPracticeBooking())throw new \RuntimeException('Practice bookings cannot be paid online.');
        $alreadyPaid=in_array($p->status,['Paid','RefundRequested','Refunded'],true);
        if(!$alreadyPaid && !in_array($p->status,['Pending','Expired'],true))return false;
        // Check ALL attempts, not just the first paid one: paying in
        // two checkout tabs must surface the second payment for
        // refund instead of silently keeping it. The recorded
        // winner of an already-paid payment is not re-checked, so
        // re-verifying still discovers a later second payment
        // without repeating the winner lookup.
        $paid=[];$failure=null;
        foreach($this->candidates($p) as $candidate){
            if($this->isRecordedWinner($p,$candidate))continue;
            try { $transaction=$this->checkAttempt($p,$candidate); }
            catch(\Throwable $e){ $failure=$e; continue; }
            if($transaction!==null && !collect($paid)->contains(fn($x)=>$x['transaction']===$transaction))
                $paid[]=$candidate+['transaction'=>$transaction];
        }
        if($paid===[]){
            if($failure)throw $failure;
            return $alreadyPaid;
        }
        if($failure)report($failure);
        DB::transaction(function()use($p,$paid,$alreadyPaid){
            $booking=\App\Models\LessonBooking::whereKey($p->lesson_booking_id)->lockForUpdate()->firstOrFail();
            $locked=SchoolLessonPayment::whereKey($p->id)->lockForUpdate()->firstOrFail();
            $extras=$paid;
            if(in_array($locked->status,['Pending','Expired'],true)){
                $winner=$paid[0];$extras=array_slice($paid,1);
                $status=in_array($booking->status,['Booked','Completed'],true)?'Paid':'RefundRequested';
                $split=[];
                if($status==='Paid'){
                    // The split uses the rate snapshotted at booking time
                    // (copied to the payment at checkout for legacy
                    // bookings); only a booking with no snapshot at all
                    // falls back to the school's current agreed rate.
                    $percent=$locked->commission_percent_snapshot ?? $booking->commission_percent_snapshot
                        ?? $booking->lesson?->vehicle?->school?->effectiveCommissionPercent() ?? (int)config('schools.commission_percent');
                    $split['commission_paisa']=(int)round($winner['amount_paisa']*$percent/100);
                    $split['school_payout_paisa']=$winner['amount_paisa']-$split['commission_paisa'];
                }
                // Record the attempt that actually paid as the payment's
                // gateway/reference, so receipt and refund use it.
                $locked->update(['gateway'=>$winner['gateway'],'merchant'=>$winner['merchant'],'provider_id'=>$winner['provider_id'],
                    'live'=>$winner['live'],'amount_paisa'=>$winner['amount_paisa'],'checkout_url'=>$winner['checkout_url'] ?? null,
                    'transaction_id'=>$winner['transaction'],'status'=>$status,'paid_at'=>now(),'expired_at'=>null]+$split);
                if($winner['attempt_id']){
                    SchoolLessonPaymentAttempt::whereKey($winner['attempt_id'])->lockForUpdate()->first()
                        ?->update(['transaction_id'=>$winner['transaction'],'status'=>'Paid','paid_at'=>now()]);
                }
                SchoolNotifications::send($booking->learner_id,'Your school lesson payment was verified. Check your booking receipt.');
            }elseif(!in_array($locked->status,['Paid','RefundRequested','Refunded'],true)){
                return;
            }
            // Flag every additional paid attempt for refund, once.
            foreach($extras as $extra){
                $attempt=$extra['attempt_id']
                    ? SchoolLessonPaymentAttempt::whereKey($extra['attempt_id'])->lockForUpdate()->first()
                    : SchoolLessonPaymentAttempt::where('school_lesson_payment_id',$locked->id)
                        ->when($extra['provider_id']!==null,fn($q)=>$q->where('provider_id',$extra['provider_id']))
                        ->when($extra['provider_id']===null,fn($q)=>$q->where('gateway',$extra['gateway'])->where('merchant',$extra['merchant']))
                        ->lockForUpdate()->first();
                if(!$attempt){
                    $attempt=new SchoolLessonPaymentAttempt;
                    $attempt->forceFill(['id'=>(string)Str::uuid(),'school_lesson_payment_id'=>$locked->id,
                        'gateway'=>$extra['gateway'],'merchant'=>$extra['merchant'],'provider_id'=>$extra['provider_id'],
                        'checkout_url'=>$extra['checkout_url'] ?? null,'live'=>$extra['live'],'amount_paisa'=>$extra['amount_paisa']])->save();
                }
                if($attempt->refund_requested_at)continue;
                $attempt->update(['transaction_id'=>$extra['transaction'],'status'=>'RefundRequested',
                    'paid_at'=>now(),'refund_requested_at'=>now()]);
                \App\Models\AuditLog::create(['actor_id'=>null,'event'=>'school.duplicate_payment_refund_requested',
                    'subject_type'=>SchoolLessonPayment::class,'subject_label'=>'Duplicate school lesson payment flagged for refund',
                    'new_values'=>['payment_id'=>$locked->id,'attempt_id'=>$attempt->id,'gateway'=>$extra['gateway'],
                        'transaction_id'=>$extra['transaction'],'amount_paisa'=>$extra['amount_paisa']]]);
                SchoolNotifications::send($booking->learner_id,
                    'We found a second payment for your school lesson. It has been flagged for refund; do not pay again.',
                    'payment',route('learn.lesson-payment.show',$locked->id));
                foreach(User::where('role','Admin')->where('is_active',true)->pluck('id') as $adminId){
                    SchoolNotifications::send((int)$adminId,
                        'A duplicate school lesson payment was flagged for refund. Review it in School Payments.',
                        'payment',route('admin.school-payments'));
                }
            }
        });return true;
    }
}
