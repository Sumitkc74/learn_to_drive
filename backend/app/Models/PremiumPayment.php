<?php
namespace App\Models;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PremiumPayment extends \Illuminate\Database\Eloquent\Model {
    public $incrementing=false;protected $keyType='string';
    // Explicit allow-list (not $guarded = []): every field the app
    // mass-assigns on a payment, and nothing else. Creation sets the
    // server-side fields; verify() and refund() set the rest. No
    // user-controlled field may ever be mass-assigned onto a payment.
    protected $fillable=['id','user_id','gateway','live','merchant','amount_paisa','access_days','status','provider_id','transaction_id','paid_at','access_until','refund_status','refund_reason','refunded_at','manual_method','manual_sender','manual_sender_name','manual_screenshot_path','manual_note','review_note','expired_at','excluded_from_revenue_at','excluded_from_revenue_by','excluded_from_revenue_reason'];
    protected $casts=['live'=>'boolean','paid_at'=>'datetime','access_until'=>'datetime','refunded_at'=>'datetime','expired_at'=>'datetime','excluded_from_revenue_at'=>'datetime'];

    // Payments an admin flagged as not revenue (test/demo/owner/free)
    // never count, on top of the automatic account rules.
    public function scopeCountsTowardRevenue($query) { return $query->whereNull('excluded_from_revenue_at'); }
    public function excludedBy() { return $this->belongsTo(User::class, 'excluded_from_revenue_by'); }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // A lifetime purchase is a Paid payment recorded with access_days 0
    // (only ever created when lifetime pricing is explicitly configured;
    // see PremiumGateway::configuredAccessDays()). Refunded payments no
    // longer count, so a refunded lifetime holder may buy again.
    public static function userHasLifetimePaidPremium(int $userId): bool
    {
        return static::where('user_id', $userId)
            ->where('status', 'Paid')
            ->where('gateway', '!=', 'admin_grant')
            ->where('access_days', 0)
            ->exists();
    }

    // Replays the remaining Paid payments in paid order, applying the
    // same stacking rule grant() used (timed access stacks onto a
    // still-future expiry, otherwise it starts at payment time), so
    // refunding one of several stacked purchases removes exactly that
    // purchase's contribution instead of all paid access. Returns null
    // when no Paid payment remains. Role-based and enrolment Premium
    // are separate (User::hasPremium) and are not touched here.
    public static function recomputedPremiumUntil(int $userId): ?Carbon
    {
        $until = null;
        $payments = static::where('user_id', $userId)
            ->where('status', 'Paid')
            ->orderBy('paid_at')
            ->orderBy('created_at')
            ->get();
        foreach ($payments as $payment) {
            if ($payment->access_days <= 0) {
                $lifetime = $payment->access_until
                    ?? ($payment->paid_at ?? now())->copy()->addYears(100);
                if (! $until || $lifetime->greaterThan($until)) {
                    $until = $lifetime->copy();
                }
                continue;
            }
            $paidAt = $payment->paid_at ?? $payment->created_at ?? now();
            $base = ($until && $until->greaterThan($paidAt)) ? $until : $paidAt->copy();
            $candidate = $base->copy()->addDays($payment->access_days);
            if (! $until || $candidate->greaterThan($until)) {
                $until = $candidate;
            }
        }

        return $until;
    }

    // Records a completed refund: marks the payment Refunded, clears
    // its stale access_until, and recomputes the learner's paid
    // premium_until from the remaining Paid payments. Only a Paid
    // payment, or one already claimed as RefundRequested by
    // PremiumGateway::refund(), may transition; anything else is a
    // no-op reported as null so callers never claim a refund happened
    // when it did not. Returns whether the learner still has Premium
    // afterwards (another paid purchase, role, or enrolment).
    public function recordRefund(?string $reason = null, ?int $actorId = null): ?bool
    {
        return DB::transaction(function () use ($reason, $actorId) {
            $payment = static::lockForUpdate()->findOrFail($this->id);
            if (! in_array($payment->status, ['Paid', 'RefundRequested'], true)) {
                return null;
            }

            $user = User::lockForUpdate()->findOrFail($payment->user_id);
            $payment->update([
                'status' => 'Refunded',
                'refund_status' => 'refunded',
                'refund_reason' => $reason,
                'refunded_at' => now(),
                'access_until' => null,
            ]);
            $user->forceFill([
                'premium_until' => static::recomputedPremiumUntil($user->id),
            ])->save();

            AuditLog::create([
                'actor_id' => $actorId,
                'event' => 'premium.refund_recorded',
                'subject_type' => static::class,
                'subject_id' => null,
                'subject_label' => 'Premium payment refund',
                'old_values' => ['status' => 'Paid'],
                'new_values' => [
                    'payment_id' => $payment->id,
                    'user_id' => $payment->user_id,
                    'gateway' => $payment->gateway,
                    'amount_paisa' => $payment->amount_paisa,
                    'reason' => $reason,
                ],
            ]);

            $stillPremium = $user->hasPremium();
            \App\Services\SchoolNotifications::send(
                $payment->user_id,
                $stillPremium
                    ? 'Your Premium payment was refunded. Your Premium access remains active.'
                    : 'Your Premium payment was refunded and your paid Premium access has ended.',
                'payment',
                route('learn.payments')
            );

            return $stillPremium;
        });
    }
}
