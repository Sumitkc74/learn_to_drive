<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PremiumPayment;
use App\Models\SupportTicket;
use App\Services\PremiumGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PaymentRefundController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->role === 'Admin', 403);

        $payments = PremiumPayment::with('user')->latest()->paginate(25);

        return view('admin.payments.index', compact('payments'));
    }

    public function refund(Request $request, PremiumPayment $payment, PremiumGateway $gateway)
    {
        abort_unless($request->user()?->role === 'Admin', 403);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($payment->status !== 'Paid') {
            return redirect()->back()->with('error', __('This payment cannot be refunded.'));
        }

        try {
            $gateway->refund($payment, $data['reason'] ?? null);
            $payment->refund($data['reason'] ?? null);
            return redirect()->back()->with('success', __('The payment has been refunded and access was removed.'));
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

        if ($payment->gateway !== 'manual' || $payment->status !== 'Pending') {
            return redirect()->back()->with('error', __('Only a pending manual payment can be approved.'));
        }

        try {
            $gateway->grantManual($payment, $payment->provider_id ?? $payment->id);
            SupportTicket::where('user_id', $payment->user_id)
                ->where('subject', 'Premium upgrade request')
                ->whereIn('status', ['New', 'In Progress'])
                ->update(['status' => 'Resolved']);
            $this->deleteScreenshot($payment);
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

        if ($payment->gateway !== 'manual' || $payment->status !== 'Pending') {
            return redirect()->back()->with('error', __('Only a pending manual payment can be rejected.'));
        }

        $payment->update(['status' => 'Rejected', 'review_note' => $data['reason'] ?? null]);
        $this->deleteScreenshot($payment);

        $message = 'Your manual payment was rejected. No Premium access was added.';
        if (!empty($data['reason'])) $message .= ' Reason: '.\Illuminate\Support\Str::limit($data['reason'], 200);
        \App\Services\SchoolNotifications::send($payment->user_id, $message, 'payment', route('learn.payments'));

        return redirect()->back()->with('success', __('Manual payment rejected. No Premium access was added.'));
    }
}
