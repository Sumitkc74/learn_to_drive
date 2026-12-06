<?php
namespace App\Services;
use App\Models\SchoolLessonPayment;
use Illuminate\Support\Facades\{Http,DB};

class SchoolLessonGateway {
    private function http(){return Http::connectTimeout(10)->timeout(25)->withOptions(['allow_redirects'=>false,'verify'=>config('official-content.ca_bundle') ?: true]);}
    private function khalti(bool $live):string{return $live?'https://khalti.com/api/v2':'https://dev.khalti.com/api/v2';}
    public function ready(string $gateway):bool {
        return config('schools.payments_enabled') && (config('schools.payments_live') || !app()->environment('production'))
            && (bool)match($gateway){'khalti'=>config('payments.khalti_key'),'esewa'=>config('payments.esewa_code') && config('payments.esewa_secret'),default=>false};
    }
    public function start(SchoolLessonPayment $p):array {
        if($p->booking?->isPracticeBooking())throw new \RuntimeException('Practice bookings cannot be paid online.');
        if(!$this->ready($p->gateway) || $p->live!==(bool)config('schools.payments_live'))throw new \RuntimeException('School checkout unavailable.');
        if($p->gateway==='khalti'){
            if($p->checkout_url)return ['url'=>$p->checkout_url];
            $r=$this->http()->withHeaders(['Authorization'=>'Key '.config('payments.khalti_key')])->post($this->khalti($p->live).'/epayment/initiate/',[
                'return_url'=>route('learn.lesson-payment.show',$p->id),'website_url'=>url('/'),'amount'=>$p->amount_paisa,
                'purchase_order_id'=>$p->id,'purchase_order_name'=>'Private driving lesson',
            ]);
            $url=$r->json('payment_url');$id=$r->json('pidx');
            if(!$r->successful() || !is_string($id) || $id==='' || !is_string($url) || parse_url($url,PHP_URL_SCHEME)!=='https'
                || parse_url($url,PHP_URL_USER)!==null || !in_array(parse_url($url,PHP_URL_HOST),['pay.khalti.com','test-pay.khalti.com'],true))throw new \RuntimeException('School checkout unavailable.');
            $p->update(['provider_id'=>$id,'checkout_url'=>$url]);return ['url'=>$url];
        }
        $amount=number_format($p->amount_paisa/100,2,'.','');
        $fields=['amount'=>$amount,'tax_amount'=>'0','total_amount'=>$amount,'transaction_uuid'=>$p->id,'product_code'=>$p->merchant,
            'product_service_charge'=>'0','product_delivery_charge'=>'0','success_url'=>route('learn.lesson-payment.show',$p->id),
            'failure_url'=>route('learn.lesson-payment.show',$p->id),'signed_field_names'=>'total_amount,transaction_uuid,product_code'];
        $fields['signature']=base64_encode(hash_hmac('sha256','total_amount='.$amount.',transaction_uuid='.$p->id.',product_code='.$p->merchant,config('payments.esewa_secret'),true));
        return ['action'=>($p->live?'https://epay.esewa.com.np':'https://rc-epay.esewa.com.np').'/api/epay/main/v2/form','fields'=>$fields];
    }
    // Check one gateway attempt: returns the provider transaction id
    // when that attempt is paid, null when it is not (yet) paid.
    private function checkAttempt(SchoolLessonPayment $p,string $gateway,?string $merchant,?string $providerId):?string {
        if(!$this->ready($gateway) || $p->live!==(bool)config('schools.payments_live'))throw new \RuntimeException('School verification unavailable.');
        if($gateway==='khalti'){
            if(!$providerId)return null;
            $r=$this->http()->withHeaders(['Authorization'=>'Key '.config('payments.khalti_key')])->post($this->khalti($p->live).'/epayment/lookup/',['pidx'=>$providerId]);
            if(!$r->successful())throw new \RuntimeException('Payment verification failed.');
            $d=$r->json();
            if(($d['status']??'')!=='Completed' || ($d['pidx']??'')!==$providerId || ($d['refunded']??false))return null;
            if((string)($d['total_amount']??'')!==(string)$p->amount_paisa)throw new \RuntimeException('Payment amount mismatch.');
            $transaction=$d['transaction_id']??null;
        }else{
            $r=$this->http()->get(($p->live?'https://epay.esewa.com.np':'https://rc.esewa.com.np').'/api/epay/transaction/status/',[
                'product_code'=>$merchant,'total_amount'=>number_format($p->amount_paisa/100,2,'.',''),'transaction_uuid'=>$p->id]);
            if(!$r->successful())throw new \RuntimeException('Payment verification failed.');$d=$r->json();
            if(($d['status']??'')!=='COMPLETE')return null;
            if(($d['transaction_uuid']??'')!==$p->id || ($d['product_code']??'')!==$merchant || !is_numeric($d['total_amount']??null)
                || (int)round((float)$d['total_amount']*100)!==$p->amount_paisa)throw new \RuntimeException('Payment amount mismatch.');
            $transaction=$d['ref_id']??null;
        }
        if(!is_string($transaction) || $transaction==='')throw new \RuntimeException('Missing transaction reference.');
        return $transaction;
    }
    public function verify(SchoolLessonPayment $p):bool {
        if($p->booking?->isPracticeBooking())throw new \RuntimeException('Practice bookings cannot be paid online.');
        if(in_array($p->status,['Paid','RefundRequested','Refunded'],true))return true;
        // The current gateway first, then every kept earlier attempt:
        // switching methods must not lose a payment completed in the
        // original checkout tab.
        $candidates=[[$p->gateway,$p->merchant,$p->provider_id]];
        foreach($p->attempts()->orderBy('created_at')->get() as $attempt)
            $candidates[]=[$attempt->gateway,$attempt->merchant,$attempt->provider_id];
        $transaction=null;$winner=null;$failure=null;
        foreach($candidates as [$gateway,$merchant,$providerId]){
            try { $transaction=$this->checkAttempt($p,$gateway,$merchant,$providerId); }
            catch(\Throwable $e){ $failure=$e; continue; }
            if($transaction!==null){ $winner=[$gateway,$merchant,$providerId]; break; }
        }
        if($transaction===null){
            if($failure)throw $failure;
            return false;
        }
        DB::transaction(function()use($p,$transaction,$winner){
            $booking=\App\Models\LessonBooking::whereKey($p->lesson_booking_id)->lockForUpdate()->firstOrFail();
            $locked=SchoolLessonPayment::whereKey($p->id)->lockForUpdate()->firstOrFail();
            if($locked->status!=='Pending')return;
            $status=in_array($booking->status,['Booked','Completed'],true)?'Paid':'RefundRequested';
            $split=[];
            if($status==='Paid'){
                // The split uses the rate snapshotted at booking time
                // (copied to the payment at checkout for legacy
                // bookings); only a booking with no snapshot at all
                // falls back to the school's current agreed rate.
                $percent=$locked->commission_percent_snapshot ?? $booking->commission_percent_snapshot
                    ?? $booking->lesson?->vehicle?->school?->effectiveCommissionPercent() ?? (int)config('schools.commission_percent');
                $split['commission_paisa']=(int)round($locked->amount_paisa*$percent/100);
                $split['school_payout_paisa']=$locked->amount_paisa-$split['commission_paisa'];
            }
            // Record the attempt that actually paid as the payment's
            // gateway/reference, so receipt and refund use it.
            $locked->update(['gateway'=>$winner[0],'merchant'=>$winner[1],'provider_id'=>$winner[2],'transaction_id'=>$transaction,'status'=>$status,'paid_at'=>now()]+$split);
            SchoolNotifications::send($booking->learner_id,'Your school lesson payment was verified. Check your booking receipt.');
        });return true;
    }
}
