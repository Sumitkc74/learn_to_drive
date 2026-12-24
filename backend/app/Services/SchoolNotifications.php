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
        DB::table('school_notifications')->insert(['user_id'=>$userId,'message'=>self::truncate($message),'kind'=>$kind,'link'=>$link !== null ? mb_substr($link, 0, 255) : null,'created_at'=>now(),'updated_at'=>now()]);
        // Also push to opted-in devices (booking, reminder, waitlist and
        // every other notification). After commit so a rolled-back
        // booking never pushes; no-op when VAPID keys are unset.
        $push = fn () => WebPushSender::notifyUser($userId, $message, $link);
        DB::transactionLevel() > 0 ? DB::afterCommit($push) : $push();
    }
}
