<?php
namespace App\Services;
use App\Models\{PremiumPayment,User};
use Illuminate\Support\Facades\{Http,DB};
class PremiumGateway {
    public function ready(string $gateway):bool {
        return config('payments.enabled') && config('payments.amount_paisa')>=1000 && (config('payments.lifetime') || config('payments.days')>0)
            && (config('payments.live') || !app()->environment('production'))
            && match($gateway){'khalti'=>(bool)config('payments.khalti_key'),'esewa'=>(bool)(config('payments.esewa_code') && config('payments.esewa_secret')),default=>false};
    }
    // access_days 0 on a payment record means lifetime, so it may only
    // be recorded when lifetime pricing is explicitly configured. A
    // missing/zero access-days setting with lifetime off is a
    // misconfiguration and must fail closed instead of selling
    // lifetime access for a timed price.
    public function configuredAccessDays():int {
        if(config('payments.lifetime'))return 0;
        $days=(int)config('payments.days');
        if($days<=0)throw new \RuntimeException('Premium access duration is not configured.');
        return $days;
    }
    public function hasLifetimePaidPremium(int $userId):bool {
        return PremiumPayment::userHasLifetimePaidPremium($userId);
    }
    private function http(){return Http::connectTimeout(10)->timeout(25)->withOptions(['allow_redirects'=>false,'verify'=>config('official-content.ca_bundle') ?: true]);}
    private function khaltiBase($live){return $live?'https://khalti.com/api/v2':'https://dev.khalti.com/api/v2';}
    private function esewaBase($live){return $live?'https://epay.esewa.com.np':'https://rc-epay.esewa.com.np';}
    public function startKhalti(PremiumPayment $payment):string {
        $response=$this->http()->withHeaders(['Authorization'=>'Key '.config('payments.khalti_key')])->post($this->khaltiBase($payment->live).'/epayment/initiate/',[
            'return_url'=>route('learn.payments.return',$payment),'website_url'=>url('/'),
            'amount'=>$payment->amount_paisa,'purchase_order_id'=>$payment->id,'purchase_order_name'=>'Learn to Drive Premium - '.($payment->access_days>0 ? $payment->access_days.' days' : 'Lifetime access'),
        ]);
        $url=$response->json('payment_url');$id=$response->json('pidx');
        if(!$response->successful() || !is_string($id) || !$id || !is_string($url) || parse_url($url,PHP_URL_SCHEME)!=='https' || !in_array(parse_url($url,PHP_URL_HOST),['pay.khalti.com','test-pay.khalti.com']))throw new \RuntimeException('Checkout unavailable.');
        $payment->update(['provider_id'=>$id]);return $url;
    }
    public function esewaForm(PremiumPayment $p):array {
        $amount=number_format($p->amount_paisa/100,2,'.','');
        $fields=['amount'=>$amount,'tax_amount'=>'0','total_amount'=>$amount,'transaction_uuid'=>$p->id,'product_code'=>$p->merchant,'product_service_charge'=>'0','product_delivery_charge'=>'0','success_url'=>route('learn.payments.return',$p),'failure_url'=>route('learn.payments.show',$p),'signed_field_names'=>'total_amount,transaction_uuid,product_code'];
        $fields['signature']=base64_encode(hash_hmac('sha256','total_amount='.$amount.',transaction_uuid='.$p->id.',product_code='.$p->merchant,config('payments.esewa_secret'),true));
        return ['action'=>$this->esewaBase($p->live).'/api/epay/main/v2/form','fields'=>$fields];
    }
    public function verify(PremiumPayment $p):bool {
        if($p->status==='Paid')return true;
        // Only a Pending gateway payment may grant. Manual payments are
        // approved by an admin, never verified through a gateway (the
        // old fall-through treated them as eSewa), and a Rejected,
        // Refunded, RefundRequested, or failed payment must not be
        // re-granted by a later verify call.
        // An Expired checkout may still have been paid late, so it
        // stays verifiable. Verification uses the payment's stored
        // live flag, never the current config: flipping test/live
        // or turning payments off must not strand an already-paid
        // learner (starting a new checkout stays gated by ready()).
        if(!in_array($p->gateway,['khalti','esewa'],true) || !in_array($p->status,['Pending','Expired'],true))return false;
        if($p->gateway==='khalti'){
            if(!$p->provider_id)return false;
            if(!config('payments.khalti_key'))throw new \RuntimeException('Verification unavailable.');
            $r=$this->http()->withHeaders(['Authorization'=>'Key '.config('payments.khalti_key')])->post($this->khaltiBase($p->live).'/epayment/lookup/',['pidx'=>$p->provider_id]);
            if(!$r->successful())throw new \RuntimeException('Lookup failed.');
            $d=$r->json();
            if(($d['status'] ?? '')!=='Completed' || ($d['pidx'] ?? '')!==$p->provider_id || ($d['refunded'] ?? false))return false;
            if((string)($d['total_amount'] ?? '')!==(string)$p->amount_paisa)throw new \RuntimeException('Amount mismatch.');
            $transaction=$d['transaction_id'] ?? null;
        }else{
            if(!$p->merchant)throw new \RuntimeException('Verification unavailable.');
            $base=$p->live?'https://epay.esewa.com.np':'https://rc.esewa.com.np';
            $r=$this->http()->get($base.'/api/epay/transaction/status/',['product_code'=>$p->merchant,'total_amount'=>number_format($p->amount_paisa/100,2,'.',''),'transaction_uuid'=>$p->id]);
            if(!$r->successful())throw new \RuntimeException('Lookup failed.');$d=$r->json();
            if(($d['status'] ?? '')!=='COMPLETE')return false;
            if(($d['transaction_uuid'] ?? '')!==$p->id || ($d['product_code'] ?? '')!==$p->merchant || !is_numeric($d['total_amount'] ?? null) || (int)round((float)$d['total_amount']*100)!==$p->amount_paisa)throw new \RuntimeException('Payment mismatch.');
            $transaction=$d['ref_id'] ?? null;
        }
        if(!is_string($transaction) || $transaction==='')throw new \RuntimeException('Missing transaction.');
        return DB::transaction(function()use($p,$transaction){
            $payment=PremiumPayment::lockForUpdate()->findOrFail($p->id);
            if($payment->status==='Paid')return true;
            if(!in_array($payment->gateway,['khalti','esewa'],true) || !in_array($payment->status,['Pending','Expired'],true))return false;
            try { $this->grant($payment,$transaction); }
            catch (\RuntimeException $e) {
                if ($payment->fresh()->status !== 'RefundRequested') throw $e;
                return false;
            }
            return true;
        });
    }
    // Manual payment approval: the admin has checked the learner's
    // transaction reference against the receiving account, so no gateway
    // lookup runs. Same grant as a verified gateway payment.
    public function grantManual(PremiumPayment $p,?string $transactionId,?int $actorId=null):void {
        DB::transaction(function()use($p,$transactionId,$actorId){
            $payment=PremiumPayment::lockForUpdate()->findOrFail($p->id);
            if($payment->gateway!=='manual' || $payment->status!=='Pending')throw new \RuntimeException('Only a pending manual payment can be approved.');
            // A demo submission (live=false, made against the demo
            // receiving accounts) must not become real Premium once
            // manual payments go live: real receiving details are
            // configured (demo mode off) or gateway payments are live.
            // While demo mode is still on it stays approvable, which
            // is the simulated flow working as intended.
            if(!$payment->live && (!config('payments.manual.demo') || config('payments.live')))throw new \RuntimeException('This demo manual payment can no longer be approved now that manual payments are live. Reject it instead.');
            $user=User::lockForUpdate()->findOrFail($payment->user_id);
            // Safest duplicate guard: if a sibling manual payment that
            // was already pending when this one was submitted has since
            // been approved, this is a duplicate of one real payment,
            // not a renewal (a renewal is submitted after the earlier
            // approval). Approving it would double-grant.
            $duplicate=PremiumPayment::where('user_id',$payment->user_id)
                ->where('gateway','manual')->where('status','Paid')
                ->where('id','!=',$payment->id)
                ->where('paid_at','>=',$payment->created_at)->exists();
            if($duplicate)throw new \RuntimeException('Another manual payment from this learner was already approved. Reject this duplicate instead of approving it.');
            if(PremiumPayment::userHasLifetimePaidPremium($payment->user_id))throw new \RuntimeException('This learner already has lifetime Premium access.');
            // The learner-supplied transaction reference is the
            // transaction_id; never substitute the payment's own UUID.
            // Legacy pending payments without a reference record null.
            $this->grant($payment,$transactionId ?: $payment->provider_id);
            \App\Models\AuditLog::create(['actor_id'=>$actorId,'event'=>'premium.manual_approved','subject_type'=>PremiumPayment::class,'subject_label'=>'Manual Premium payment approved','old_values'=>['status'=>'Pending'],'new_values'=>['payment_id'=>$payment->id,'user_id'=>$payment->user_id,'amount_paisa'=>$payment->amount_paisa,'reference'=>$payment->provider_id]]);
        });
    }
    private function grant(PremiumPayment $payment,?string $transaction):void {
        if($payment->access_days<=0 && !config('payments.lifetime'))throw new \RuntimeException('Premium access duration is not configured.');
        $user=User::lockForUpdate()->findOrFail($payment->user_id);
        // Two pending checkouts can both be paid; the second lifetime
        // payment must not silently extend/reset access. Record it as
        // needing a refund instead of granting again.
        if($payment->access_days<=0 && PremiumPayment::where('user_id',$payment->user_id)
            ->where('id','!=',$payment->id)->where('status','Paid')->where('gateway','!=','admin_grant')
            ->where('access_days','<=',0)->exists()){
            $payment->update(['status'=>'RefundRequested','refund_status'=>'duplicate_lifetime',
                'transaction_id'=>$transaction,'paid_at'=>now(),'expired_at'=>null]);
            throw new \RuntimeException('Duplicate lifetime Premium payment recorded for refund.');
        }
        // access_days 0 means lifetime: a 100-year expiry, which
        // hasPremium() treats as active. Timed access stacks onto
        // any existing future expiry; lifetime resets to now + 100y.
        $until=$payment->access_days>0
            ? ($user->premium_until?->isFuture()?$user->premium_until->copy():now())->addDays($payment->access_days)
            : now()->addYears(100);
        $user->forceFill(['premium_until'=>$until])->save();
        $payment->update(['status'=>'Paid','transaction_id'=>$transaction,'paid_at'=>now(),'access_until'=>$until,'expired_at'=>null]);
        SchoolNotifications::send($payment->user_id,'Premium access is active. Your study chatbot and revision modules are unlocked.','premium',route('learn.premium'));
    }

    // Refunds a Paid Premium payment. Khalti refunds go through the
    // provider; manual and eSewa refunds are record-only (the money is
    // returned outside the app, like school lesson refunds) and are
    // recorded here so access and the audit trail stay correct.
    //
    // The payment row is locked and claimed (Paid -> RefundRequested)
    // before any provider call, so a concurrent refund cannot also
    // call the provider or double-record. A claim left behind by a
    // crashed request can be retried after 10 minutes. Returns whether
    // the learner still has Premium afterwards; throws instead of
    // reporting success when nothing was refunded.
    public function refund(PremiumPayment $payment, ?string $reason = null, ?int $actorId = null): bool
    {
        $claimed = DB::transaction(function () use ($payment, $reason) {
            $locked = PremiumPayment::lockForUpdate()->findOrFail($payment->id);
            if ($locked->status === 'Refunded') {
                throw new \RuntimeException('This payment has already been refunded.');
            }
            if ($locked->status === 'RefundRequested') {
                if ($locked->updated_at && $locked->updated_at->greaterThan(now()->subMinutes(10))) {
                    throw new \RuntimeException('A refund for this payment is already in progress.');
                }
                // Stale claim from an interrupted attempt: reclaim it.
                // The provider may already have refunded, so the retry
                // must look up before calling refund again.
                $locked->update(['refund_status' => 'processing_retry', 'refund_reason' => $reason]);
                return $locked;
            }
            if ($locked->status !== 'Paid') {
                throw new \RuntimeException('This payment cannot be refunded.');
            }
            $locked->update([
                'status' => 'RefundRequested',
                'refund_status' => 'processing',
                'refund_reason' => $reason,
            ]);
            return $locked;
        });

        try {
            if ($claimed->gateway === 'khalti') {
                if (! $claimed->provider_id) {
                    throw new \RuntimeException('No provider transaction was captured for this Khalti payment.');
                }
                if ($claimed->refund_status === 'processing_retry') {
                    $lookup = $this->http()
                        ->withHeaders(['Authorization' => 'Key '.config('payments.khalti_key')])
                        ->post($this->khaltiBase($claimed->live).'/epayment/lookup/', ['pidx' => $claimed->provider_id]);
                    if ($lookup->successful() && ($lookup->json('refunded') ?? false)) {
                        return $claimed->recordRefund($reason, $actorId)
                            ?? throw new \RuntimeException('This payment has already been refunded.');
                    }
                }
                $response = $this->http()
                    ->withHeaders(['Authorization' => 'Key '.config('payments.khalti_key')])
                    ->post($this->khaltiBase($claimed->live).'/refund/', [
                        'pidx' => $claimed->provider_id,
                        'amount' => $claimed->amount_paisa,
                        'remarks' => $reason ?: 'Refund requested via Learn to Drive admin workflow',
                    ]);
                if (! $response->successful()) {
                    throw new \RuntimeException('Refund request failed with the payment provider.');
                }
            } elseif (! in_array($claimed->gateway, ['manual', 'esewa', 'admin_grant'], true)) {
                throw new \RuntimeException('Unsupported gateway for refunds.');
            }
            // manual / esewa: record-only, no provider call exists.
        } catch (\Throwable $e) {
            // Outcome unknown (timeout/crash may follow a successful
            // provider refund): keep the claim so a retry looks up
            // first instead of refunding twice. Access stays until
            // the refund is confirmed and recorded.
            DB::transaction(function () use ($claimed) {
                $locked = PremiumPayment::lockForUpdate()->findOrFail($claimed->id);
                if ($locked->status === 'RefundRequested') {
                    $locked->update(['refund_status' => 'unknown']);
                }
            });
            throw $e;
        }

        $stillPremium = $claimed->recordRefund($reason, $actorId);
        if ($stillPremium === null) {
            throw new \RuntimeException('This payment has already been refunded.');
        }

        return $stillPremium;
    }
}
