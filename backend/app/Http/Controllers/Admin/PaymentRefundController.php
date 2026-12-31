<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PremiumPayment;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Str;
use App\Services\PremiumGateway;
use App\Support\AdminTable;
use App\Support\DemoPrivacy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PaymentRefundController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->role === 'Admin', 403);

        // Apply the search, status/gateway filters, sorting, and page
        // size the table-controls UI sends, instead of always showing
        // the latest unfiltered page.
        $demoAdmin = DemoPrivacy::isDemoAdmin();
        $payments = AdminTable::paginate(
            PremiumPayment::select(['id', 'user_id', 'gateway', 'live', 'manual_method', 'provider_id',
                    'manual_sender', 'manual_sender_name', 'manual_note', 'manual_screenshot_path',
                    'excluded_from_revenue_at', 'excluded_from_revenue_reason',
                    'amount_paisa', 'status', 'paid_at', 'access_until', 'created_at'])
                ->with('user:id,name,email'),
            $request,
            // Demo admin: searching by reference or sender would confirm
            // a real payment/sender exists, so only non-personal fields.
            $demoAdmin ? ['gateway', 'status'] : ['gateway', 'status', 'provider_id', 'transaction_id', 'manual_sender', 'manual_sender_name'],
            ['created_at', 'amount_paisa', 'status', 'gateway'],
            [
                'status' => ['allowed' => ['Pending', 'Paid', 'RefundRequested', 'Refunded', 'Rejected', 'Expired', 'Initiation failed']],
                'gateway' => ['allowed' => ['khalti', 'esewa', 'manual', 'admin_grant']],
                'excluded' => ['allowed' => ['yes', 'no'], 'apply' => fn ($q, $v) => $v === 'yes' ? $q->whereNotNull('excluded_from_revenue_at') : $q->whereNull('excluded_from_revenue_at')],
            ]
        );
        if ($demoAdmin) {
            foreach ($payments->items() as $payment) {
                DemoPrivacy::maskPremiumPayment($payment);
            }
        }

        return view('admin.payments.index', compact('payments'));
    }

    public function refund(Request $request, PremiumPayment $payment, PremiumGateway $gateway)
    {
        abort_unless($request->user()?->role === 'Admin', 403);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            // Khalti refunds call the provider; manual/eSewa refunds
            // are record-only. The gateway locks and claims the
            // payment before any provider call and throws when the
            // payment cannot be refunded, so success is only reported
            // when a refund was actually recorded.
            $stillPremium = $gateway->refund($payment, $data['reason'] ?? null, $request->user()->id);
            $message = $stillPremium
                ? __('The payment has been refunded. Premium access remains active from another purchase, role, or enrolment.')
                : __('The payment has been refunded and paid access was removed.');
            return redirect()->back()->with('success', $message);
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    // Manual payment review: the admin has checked the learner's
    // reference against the receiving account. Approving grants Premium
    // and closes any open Premium upgrade request from that learner.
    public function screenshot(PremiumPayment $payment)
    {
        abort_unless(request()->user()?->role === 'Admin', 403);
        abort_if(DemoPrivacy::isDemoAdmin(), 403, 'Demo admin accounts cannot view payment screenshots.');
        abort_unless($payment->gateway === 'manual' && $payment->manual_screenshot_path, 404);
        $disk = Storage::disk('learning-content');
        abort_unless($disk->exists($payment->manual_screenshot_path), 404);
        $mime = match (strtolower(pathinfo($payment->manual_screenshot_path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };

        return $disk->response($payment->manual_screenshot_path, null, ['Content-Type'=>$mime,'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']);
    }

    // Deletes the proof screenshot once the admin has decided, and clears
    // the stored path only when the delete succeeded, so a failed delete
    // never loses the reference to a file still on the disk.
    private function deleteScreenshot(PremiumPayment $payment): void
    {
        if (! $payment->manual_screenshot_path) return;
        try {
            if (Storage::disk('learning-content')->delete($payment->manual_screenshot_path)) {
                $payment->update(['manual_screenshot_path'=>null]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function approveManual(Request $request, PremiumPayment $payment, PremiumGateway $gateway)
    {
        abort_unless($request->user()?->role === 'Admin', 403);

        try {
            // grantManual locks the payment and re-checks Pending
            // inside the transaction (and refuses duplicates and
            // lifetime holders), so a stale page or a racing reject
            // cannot double-grant. The transaction reference the
            // learner submitted is stored, never the payment UUID.
            $gateway->grantManual($payment, $payment->provider_id, $request->user()->id);
            SupportTicket::where('user_id', $payment->user_id)
                ->where('subject', 'Premium upgrade request')
                ->whereIn('status', ['New', 'In Progress'])
                ->update(['status' => 'Resolved']);
            $this->deleteScreenshot($payment->fresh());
            return redirect()->back()->with('success', __('Manual payment approved. Premium access is active.'));
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function rejectManual(Request $request, PremiumPayment $payment)
    {
        abort_unless($request->user()?->role === 'Admin', 403);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            // Lock and re-check Pending inside the transaction so a
            // racing approve cannot be overwritten by a reject (or the
            // other way round). The submitted reference is released so
            // the learner can resubmit the same real transaction after
            // a rejection; it stays in the audit entry.
            $rejected = DB::transaction(function () use ($request, $payment, $data) {
                $locked = PremiumPayment::lockForUpdate()->findOrFail($payment->id);
                if ($locked->gateway !== 'manual' || $locked->status !== 'Pending') {
                    throw new \RuntimeException(__('Only a pending manual payment can be rejected.'));
                }
                $reference = $locked->provider_id;
                $locked->update([
                    'status' => 'Rejected',
                    'review_note' => $data['reason'] ?? null,
                    'provider_id' => null,
                ]);
                AuditLog::create([
                    'actor_id' => $request->user()->id,
                    'event' => 'premium.manual_rejected',
                    'subject_type' => PremiumPayment::class,
                    'subject_label' => 'Manual Premium payment rejected',
                    'old_values' => ['status' => 'Pending'],
                    'new_values' => [
                        'payment_id' => $locked->id,
                        'user_id' => $locked->user_id,
                        'amount_paisa' => $locked->amount_paisa,
                        'reference' => $reference,
                        'reason' => $data['reason'] ?? null,
                    ],
                ]);
                $message = 'Your manual payment was rejected. No Premium access was added.';
                if (!empty($data['reason'])) $message .= ' Reason: '.\Illuminate\Support\Str::limit($data['reason'], 200);
                \App\Services\SchoolNotifications::send($locked->user_id, $message, 'payment', route('learn.payments'));

                return $locked;
            });
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        $this->deleteScreenshot($rejected);

        return redirect()->back()->with('success', __('Manual payment rejected. No Premium access was added.'));
    }

    // Mark/unmark a payment as excluded from revenue (test, demo,
    // owner, free, or any irregularity) with a reason. This is the
    // no-code-change way to fix revenue: the flag, who set it, when,
    // and why are stored on the payment and in the audit log, and
    // DashboardController::revenue() respects it. Access is untouched.
    public function toggleRevenueExclusion(Request $request, PremiumPayment $payment)
    {
        abort_unless($request->user()?->role === 'Admin', 403);
        $data = $request->validate([
            'excluded' => ['required', 'boolean'],
            'reason' => ['nullable', 'required_if:excluded,1,true', 'string', 'max:255'],
        ]);
        DB::transaction(function () use ($request, $payment, $data) {
            $locked = PremiumPayment::lockForUpdate()->findOrFail($payment->id);
            $was = $locked->excluded_from_revenue_at !== null;
            $locked->update($data['excluded'] ? [
                'excluded_from_revenue_at' => now(),
                'excluded_from_revenue_by' => $request->user()->id,
                'excluded_from_revenue_reason' => $data['reason'],
            ] : [
                'excluded_from_revenue_at' => null,
                'excluded_from_revenue_by' => null,
                'excluded_from_revenue_reason' => null,
            ]);
            AuditLog::create([
                'actor_id' => $request->user()->id,
                'event' => $data['excluded'] ? 'premium.excluded_from_revenue' : 'premium.included_in_revenue',
                'subject_type' => PremiumPayment::class,
                'subject_label' => $data['excluded'] ? 'Premium payment excluded from revenue' : 'Premium payment included in revenue',
                'old_values' => ['excluded' => $was],
                'new_values' => ['payment_id' => $locked->id, 'user_id' => $locked->user_id, 'amount_paisa' => $locked->amount_paisa, 'reason' => $data['reason'] ?? null],
            ]);
        });
        return redirect()->back()->with('success', $data['excluded']
            ? __('Payment excluded from revenue. Premium access is unchanged.')
            : __('Payment included in revenue again.'));
    }

    // Grant Premium free (compensation, goodwill, staff): creates an
    // admin_grant payment record of Rs 0, live=false and excluded
    // from revenue, and activates access exactly like a purchase.
    public function grantFree(Request $request, PremiumGateway $gateway)
    {
        abort_unless($request->user()?->role === 'Admin', 403);
        $data = $request->validate([
            'email' => ['required', 'email', 'exists:users,email'],
            'access_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        try {
            $days = $data['access_days'] ?? null;
            if ($days === null) {
                try { $days = $gateway->configuredAccessDays(); } catch (\Throwable) { $days = 0; }
            }
            DB::transaction(function () use ($request, $data, $days) {
                $user = User::where('email', $data['email'])->lockForUpdate()->firstOrFail();
                if ($days <= 0 && PremiumPayment::where('user_id', $user->id)->where('status', 'Paid')->where('access_days', '<=', 0)->exists()) {
                    throw new \RuntimeException(__('This learner already has lifetime Premium access.'));
                }
                $until = $days > 0
                    ? ($user->premium_until?->isFuture() ? $user->premium_until->copy() : now())->addDays($days)
                    : now()->addYears(100);
                $payment = PremiumPayment::create([
                    'id' => (string) Str::uuid(), 'user_id' => $user->id, 'gateway' => 'admin_grant',
                    'live' => false, 'amount_paisa' => 0, 'access_days' => $days, 'status' => 'Paid',
                    'paid_at' => now(), 'access_until' => $until, 'manual_note' => $data['reason'],
                    'excluded_from_revenue_at' => now(), 'excluded_from_revenue_by' => $request->user()->id,
                    'excluded_from_revenue_reason' => 'Free admin grant: '.$data['reason'],
                ]);
                $user->forceFill(['premium_until' => $until])->save();
                AuditLog::create(['actor_id' => $request->user()->id, 'event' => 'premium.admin_grant', 'subject_type' => PremiumPayment::class, 'subject_label' => 'Free Premium granted by admin', 'new_values' => ['payment_id' => $payment->id, 'user_id' => $user->id, 'access_days' => $days, 'reason' => $data['reason']]]);
                \App\Services\SchoolNotifications::send($user->id, 'Premium access is active. Your study chatbot and revision modules are unlocked.', 'premium', route('learn.premium'));
            });
            return redirect()->back()->with('success', __('Free Premium granted. It is not counted as revenue.'));
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    // Record a manual payment the admin received outside the app
    // (cash, bank, wallet) for a learner: a live manual Paid payment
    // that counts in revenue and activates Premium.
    public function recordManual(Request $request, PremiumGateway $gateway)
    {
        abort_unless($request->user()?->role === 'Admin', 403);
        $data = $request->validate([
            'email' => ['required', 'email', 'exists:users,email'],
            'amount_rs' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'method' => ['required', 'in:esewa,khalti,bank'],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        try {
            $days = $gateway->configuredAccessDays();
            DB::transaction(function () use ($request, $data, $days) {
                $user = User::where('email', $data['email'])->lockForUpdate()->firstOrFail();
                if (PremiumPayment::userHasLifetimePaidPremium($user->id)) {
                    throw new \RuntimeException(__('This learner already has lifetime Premium access.'));
                }
                $until = $days > 0
                    ? ($user->premium_until?->isFuture() ? $user->premium_until->copy() : now())->addDays($days)
                    : now()->addYears(100);
                $payment = PremiumPayment::create([
                    'id' => (string) Str::uuid(), 'user_id' => $user->id, 'gateway' => 'manual',
                    'live' => true, 'amount_paisa' => (int) round($data['amount_rs'] * 100),
                    'access_days' => $days, 'status' => 'Paid', 'paid_at' => now(), 'access_until' => $until,
                    'manual_method' => $data['method'], 'provider_id' => $data['reference'] ?? null,
                    'transaction_id' => $data['reference'] ?? null, 'manual_note' => $data['note'] ?? null,
                ]);
                $user->forceFill(['premium_until' => $until])->save();
                AuditLog::create(['actor_id' => $request->user()->id, 'event' => 'premium.manual_recorded_by_admin', 'subject_type' => PremiumPayment::class, 'subject_label' => 'Manual Premium payment recorded by admin', 'new_values' => ['payment_id' => $payment->id, 'user_id' => $user->id, 'amount_paisa' => $payment->amount_paisa, 'method' => $data['method'], 'reference' => $data['reference'] ?? null, 'note' => $data['note'] ?? null]]);
                \App\Services\SchoolNotifications::send($user->id, 'Premium access is active. Your study chatbot and revision modules are unlocked.', 'premium', route('learn.premium'));
            });
            return redirect()->back()->with('success', __('Manual payment recorded and Premium activated. It counts in revenue.'));
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }
}
