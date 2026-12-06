<?php
namespace App\Services;
use App\Models\PremiumPayment;
use App\Models\SchoolLessonPayment;
use Illuminate\Support\Facades\DB;

/**
 * Stale pending payments expire instead of blocking the learner
 * forever: a manual Premium submission after 7 days (its reference
 * is released so the same real transaction can be resubmitted), a
 * gateway checkout after 24 hours. A gateway payment is verified
 * first and only expires when the provider says it is not paid;
 * when verification is unavailable it stays Pending, because it
 * could already be paid. An expired gateway payment can still be
 * verified later if the money turns up after all.
 */
class PaymentExpiry {
    public function expireStalePremium(?int $userId = null, ?string $onlyGateway = null): int {
        $count = 0;
        PremiumPayment::where('status', 'Pending')
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($onlyGateway === 'manual', fn ($q) => $q->where('gateway', 'manual'))
            ->when($onlyGateway === 'gateway', fn ($q) => $q->whereIn('gateway', ['khalti', 'esewa']))
            ->chunkById(100, function ($payments) use (&$count) {
                foreach ($payments as $payment) {
                    if ($this->expirePremiumPayment($payment)) $count++;
                }
            });
        return $count;
    }

    public function expirePremiumPayment(PremiumPayment $payment): bool {
        if ($payment->status !== 'Pending' || !$payment->created_at) return false;
        if ($payment->gateway === 'manual') {
            if ($payment->created_at->gt(now()->subDays(max(1, (int) config('payments.pending_manual_expiry_days', 7))))) return false;
            return DB::transaction(function () use ($payment) {
                $locked = PremiumPayment::lockForUpdate()->find($payment->id);
                if (!$locked || $locked->gateway !== 'manual' || $locked->status !== 'Pending'
                    || $locked->created_at->gt(now()->subDays(max(1, (int) config('payments.pending_manual_expiry_days', 7))))) return false;
                $reference = $locked->provider_id;
                // Release the reference (kept in the audit entry) so a
                // learner who really paid can resubmit the same
                // transaction instead of being blocked forever.
                $locked->update(['status' => 'Expired', 'expired_at' => now(), 'provider_id' => null]);
                \App\Models\AuditLog::create(['actor_id' => null, 'event' => 'premium.manual_expired',
                    'subject_type' => PremiumPayment::class, 'subject_label' => 'Manual Premium payment expired',
                    'old_values' => ['status' => 'Pending'],
                    'new_values' => ['payment_id' => $locked->id, 'user_id' => $locked->user_id, 'reference' => $reference]]);
                SchoolNotifications::send($locked->user_id,
                    'Your manual Premium payment submission expired without review. If you paid, submit it again with the same reference.',
                    'payment', route('learn.payments'));
                return true;
            });
        }
        if (!in_array($payment->gateway, ['khalti', 'esewa'], true)) return false;
        if ($payment->created_at->gt(now()->subHours(max(1, (int) config('payments.pending_gateway_expiry_hours', 24))))) return false;
        // Verify before expiring: never expire a payment that could
        // already be paid, and never expire on a verification error.
        try {
            if (app(PremiumGateway::class)->verify($payment)) return false;
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
        return DB::transaction(function () use ($payment) {
            $locked = PremiumPayment::lockForUpdate()->find($payment->id);
            if (!$locked || $locked->status !== 'Pending'
                || $locked->created_at->gt(now()->subHours(max(1, (int) config('payments.pending_gateway_expiry_hours', 24))))) return false;
            $locked->update(['status' => 'Expired', 'expired_at' => now()]);
            \App\Models\AuditLog::create(['actor_id' => null, 'event' => 'premium.gateway_expired',
                'subject_type' => PremiumPayment::class, 'subject_label' => 'Gateway Premium payment expired',
                'old_values' => ['status' => 'Pending'],
                'new_values' => ['payment_id' => $locked->id, 'user_id' => $locked->user_id, 'gateway' => $locked->gateway]]);
            SchoolNotifications::send($locked->user_id,
                'Your pending Premium checkout expired. Start a new checkout if you still want Premium; do not pay the old one.',
                'payment', route('learn.payments'));
            return true;
        });
    }

    public function expireStaleSchool(): int {
        $count = 0;
        SchoolLessonPayment::where('status', 'Pending')
            ->chunkById(100, function ($payments) use (&$count) {
                foreach ($payments as $payment) {
                    if ($this->expireSchoolPayment($payment)) $count++;
                }
            });
        return $count;
    }

    public function expireSchoolPayment(SchoolLessonPayment $payment): bool {
        if ($payment->status !== 'Pending' || !$payment->created_at) return false;
        if ($payment->created_at->gt(now()->subHours(max(1, (int) config('schools.pending_payment_expiry_hours', 24))))) return false;
        if ($payment->booking?->isPracticeBooking()) return false;
        try {
            if (app(SchoolLessonGateway::class)->verify($payment)) return false;
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
        return DB::transaction(function () use ($payment) {
            $locked = SchoolLessonPayment::lockForUpdate()->find($payment->id);
            if (!$locked || $locked->status !== 'Pending'
                || $locked->created_at->gt(now()->subHours(max(1, (int) config('schools.pending_payment_expiry_hours', 24))))) return false;
            $locked->update(['status' => 'Expired', 'expired_at' => now()]);
            \App\Models\AuditLog::create(['actor_id' => null, 'event' => 'school.payment_expired',
                'subject_type' => SchoolLessonPayment::class, 'subject_label' => 'School lesson payment expired',
                'old_values' => ['status' => 'Pending'],
                'new_values' => ['payment_id' => $locked->id, 'gateway' => $locked->gateway]]);
            $learnerId = $locked->booking?->learner_id;
            if ($learnerId) {
                SchoolNotifications::send($learnerId,
                    'Your pending school lesson checkout expired. Start a new checkout from your booking receipt; do not pay the old one.',
                    'payment', route('learn.lesson-payment.show', $locked->id));
            }
            return true;
        });
    }
}
