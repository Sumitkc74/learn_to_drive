<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
class SchoolNotifications {
    public static function send(int $userId, string $message, ?string $kind = null, ?string $link = null): void {
        DB::table('school_notifications')->insert(['user_id'=>$userId,'message'=>$message,'kind'=>$kind,'link'=>$link,'created_at'=>now(),'updated_at'=>now()]);
    }
}
