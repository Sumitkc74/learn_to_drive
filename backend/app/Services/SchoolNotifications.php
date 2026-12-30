<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
class SchoolNotifications {
    // school_notifications.message is varchar(255): a long school or
    // learner name must truncate safely instead of failing the insert
    // (and rolling back the enrolment/booking that sent it).
    public static function truncate(string $message): string {
        return mb_strlen($message) > 255 ? mb_substr($message, 0, 252).'...' : $message;
    }
    public static function send(int $userId, string $message, ?string $kind = null, ?string $link = null): void {
        $recipient = \App\Models\User::whereKey($userId)->first(['id','is_demo','demo_session_id']);
        $actor = auth()->user();
        // Demo activity never messages real people or another
        // visitor's demo copy; same-session demo notices stay in-app.
        if (($actor?->is_demo ?? false) && !($recipient?->is_demo && $actor->demo_session_id && (int)$recipient->demo_session_id === (int)$actor->demo_session_id)) return;
        DB::table('school_notifications')->insert(['user_id'=>$userId,'message'=>self::truncate($message),'kind'=>$kind,'link'=>$link !== null ? mb_substr($link, 0, 255) : null,'created_at'=>now(),'updated_at'=>now()]);
        // Also push to opted-in devices (booking, reminder, waitlist and
        // every other notification). After commit so a rolled-back
        // booking never pushes; no-op when VAPID keys are unset.
        if ($recipient?->is_demo) return;
        $push = fn () => WebPushSender::notifyUser($userId, $message, $link);
        DB::transactionLevel() > 0 ? DB::afterCommit($push) : $push();
    }
}
