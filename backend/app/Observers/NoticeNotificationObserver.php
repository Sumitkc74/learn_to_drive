<?php
namespace App\Observers;
use App\Models\{Notice, User};
use Illuminate\Support\Facades\DB;
class NoticeNotificationObserver {
    // Fields whose change makes a notice materially new to learners.
    private const MATERIAL = ['status', 'title', 'description', 'nepaliTitle',
        'nepaliDescription', 'link', 'publish_at', 'expires_at'];

    // A relevant notice notifies every active learner once, when it is
    // actually visible: Published, publish_at reached and not expired.
    // Scheduled notices are picked up later by
    // notices:dispatch-due-notifications.
    public function saved(Notice $notice): void {
        self::notifyIfDue($notice);
    }

    /**
     * Unpublishing, republishing or materially editing a notice makes
     * it notify again: clear notified_at in the same save, so the
     * saved() hook (or the scheduler, if rescheduled into the future)
     * re-notifies once it is visible. A no-op save keeps notified_at.
     */
    public function updating(Notice $notice): void {
        if ($notice->notified_at && $notice->isDirty(self::MATERIAL)) {
            $notice->notified_at = null;
        }
    }

    /** A restored notice is a republication: notify again if due. */
    public function restored(Notice $notice): void {
        if ($notice->notified_at) {
            $notice->forceFill(['notified_at' => null])->saveQuietly();
        }
        self::notifyIfDue($notice);
    }

    /** Notify learners if the notice is due and not yet notified. */
    public static function notifyIfDue(Notice $notice): bool {
        if ($notice->status !== 'Published' || $notice->notified_at) return false;
        if ($notice->publish_at && $notice->publish_at->isFuture()) return false;
        if ($notice->expires_at && !$notice->expires_at->isFuture()) return false;
        if (!$notice->isRelevant()) return false;
        return DB::transaction(function () use ($notice) {
            // Claim the notification first so concurrent saves/scheduler
            // runs cannot notify twice. The claim re-checks visibility
            // so a notice unpublished/rescheduled after the checks
            // above is not notified.
            $claimed = DB::table('notices')->where('id', $notice->id)
                ->whereNull('notified_at')->where('status', 'Published')
                ->where(fn ($q) => $q->whereNull('publish_at')->orWhere('publish_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->whereNull('deleted_at')
                ->update(['notified_at' => now()]);
            if (!$claimed) return false;
            $notice->notified_at = now();
            $ids = User::where('is_active', true)->whereIn('role', ['User', 'PremiumUser'])->pluck('id');
            if ($ids->isEmpty()) return true;
            $now = now();
            DB::table('school_notifications')->insert($ids->map(fn ($id) => [
                'user_id' => $id, 'message' => \App\Services\SchoolNotifications::truncate($notice->title), 'kind' => 'notice',
                'link' => route('learn.detail', ['notice', $notice->id]),
                'created_at' => $now, 'updated_at' => $now,
            ])->all());
            return true;
        });
    }
}
