<?php

namespace App\Services;

use App\Models\DrivingLesson;
use App\Models\SchoolLessonPayment;
use Illuminate\Support\Facades\DB;

/**
 * Cancelling a published lesson, shared by the instructor and admin
 * actions so both paths treat bookings, payments, the waitlist, and
 * notifications identically. Callers scope/lock the lesson row inside
 * their own transaction; this runs inside that transaction.
 */
class LessonCancellation
{
    /**
     * @param  string  $actor  'instructor' or 'admin' — only changes the
     *                         wording learners see (and, for an admin,
     *                         the instructor is told too).
     * @return bool false when the lesson was already cancelled, so a
     *              repeat click sends no duplicate notifications.
     */
    public static function cancel(DrivingLesson $slot, string $actor = 'instructor'): bool
    {
        abort_unless($slot->starts_at->isFuture(), 422);
        if ($slot->cancelled) {
            return false;
        }

        $slot->update(['cancelled' => true]);

        $waitlistMessage = $actor === 'admin'
            ? 'A lesson on your waitlist was cancelled by an administrator.'
            : 'A lesson on your waitlist was cancelled by the instructor.';
        foreach (DB::table('lesson_waitlist')->where('driving_lesson_id', $slot->id)->whereIn('status', ['Waiting', 'Notified', 'Offered'])->get() as $entry) {
            SchoolNotifications::send($entry->user_id, $waitlistMessage);
        }
        DB::table('lesson_waitlist')->where('driving_lesson_id', $slot->id)->update(['status' => 'Cancelled', 'updated_at' => now()]);

        $bookingMessage = $actor === 'admin'
            ? 'An administrator cancelled your driving lesson. Check your booking and any refund status.'
            : 'Your instructor cancelled a driving lesson. Check your booking and any refund status.';
        $bookings = $slot->bookings()->where('status', 'Booked')->lockForUpdate()->get();
        foreach ($bookings as $booking) {
            SchoolLessonPayment::where('lesson_booking_id', $booking->id)->where('status', 'Paid')->update(['status' => 'RefundRequested']);
            // Stored mode: an old practice booking stays labelled
            // practice even if the school has since flipped to live.
            SchoolNotifications::send($booking->learner_id, $booking->isPracticeBooking()
                ? 'Your practice booking was cancelled. No real seat was reserved.'
                : $bookingMessage);
        }
        $slot->bookings()->where('status', 'Booked')->update(['status' => 'Cancelled', 'active_lesson_id' => null]);

        if ($actor === 'admin') {
            $instructorId = $slot->vehicle?->instructor_id;
            if ($instructorId) {
                SchoolNotifications::send($instructorId, 'An administrator cancelled one of your driving lessons.');
            }
        }

        return true;
    }
}
