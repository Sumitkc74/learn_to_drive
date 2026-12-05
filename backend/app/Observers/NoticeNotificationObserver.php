<?php
namespace App\Observers;
use App\Models\{Notice, User};
use Illuminate\Support\Facades\DB;
class NoticeNotificationObserver {
    // A relevant notice notifies every active learner once, when it is
    // actually visible: Published, publish_at reached and not expired.
    // Scheduled notices are picked up later by
    // notices:dispatch-due-notifications; notified_at makes re-publishing
    // an archived notice a no-op instead of a second notification.
    public function saved(Notice $notice): void {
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
            // runs cannot notify twice.
            $claimed = DB::table('notices')->where('id', $notice->id)
                ->whereNull('notified_at')->where('status', 'Published')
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
