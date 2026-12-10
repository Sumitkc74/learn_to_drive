<?php
namespace App\Support;
use App\Models\Notice;
use Illuminate\Support\Facades\{Auth, DB};

class LearnerNotifications
{
    public const PANEL_LIMIT = 5;

    // Signed-in learners get their own notification feed (bookings, Premium,
    // payments, ticket replies, relevant notices) — unread first, then newest.
    // Guests have no feed, so they see the latest personally relevant public
    // notices instead: exam news and app announcements.
    public static function data(): array
    {
        $user = Auth::user();
        if (!$user) {
            // Guest bell is public data: cache it. Signed-in feed and
            // unread count below stay per-user and uncached.
            $notices = PublicCache::remember('notices', 'bell', PublicCache::TTL_NOTICES, fn () =>
                Notice::visibleToLearners()->orderByRaw('COALESCE(publish_at, created_at) DESC')->orderByDesc('id')->take(20)->get()
                    ->filter(fn ($notice) => $notice->isRelevant())->take(self::PANEL_LIMIT)->values());
            return ['notifications' => collect(), 'unread' => null, 'notices' => $notices];
        }
        $notifications = DB::table('school_notifications')->where('user_id', $user->id)
            ->orderByRaw('CASE WHEN read_at IS NULL THEN 0 ELSE 1 END')->latest('id')
            ->take(self::PANEL_LIMIT)->get();
        $unread = DB::table('school_notifications')->where('user_id', $user->id)->whereNull('read_at')->count();
        return ['notifications' => $notifications, 'unread' => $unread, 'notices' => collect()];
    }
}
