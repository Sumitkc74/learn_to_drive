<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PremiumPayment;
use App\Models\SupportTicket;
use App\Services\PremiumGateway;
use App\Support\AdminTable;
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
        $payments = AdminTable::paginate(
            PremiumPayment::with('user'),
            $request,
            ['gateway', 'status', 'provider_id', 'transaction_id', 'manual_sender', 'manual_sender_name'],
            ['created_at', 'amount_paisa', 'status', 'gateway'],
            [
                'status' => ['allowed' => ['Pending', 'Paid', 'RefundRequested', 'Refunded', 'Rejected', 'Expired', 'Initiation failed']],
                'gateway' => ['allowed' => ['khalti', 'esewa', 'manual']],
            ]
        );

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
}
