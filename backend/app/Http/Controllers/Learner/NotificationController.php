<?php
namespace App\Http\Controllers\Learner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class NotificationController extends \App\Http\Controllers\Controller {
    public function index(Request $r){
        \App\Services\LessonWaitlist::advanceExpired();
        $notifications=DB::table('school_notifications')->where('user_id',$r->user()->id)->latest('id')->paginate(20);
        return view('learner.notifications',compact('notifications'));
    }
    // Opening a notification marks it read, like opening a notice did.
    public function open(Request $r,int $id){
        $n=DB::table('school_notifications')->where('user_id',$r->user()->id)->where('id',$id)->firstOrFail();
        if(!$n->read_at)DB::table('school_notifications')->where('id',$n->id)->update(['read_at'=>now()]);
        return $n->link ? redirect()->to($n->link) : back();
    }
    // No success banner: tapping it just clears the badge.
    public function markAllRead(Request $r){
        DB::table('school_notifications')->where('user_id',$r->user()->id)->whereNull('read_at')->update(['read_at'=>now()]);
        return back();
    }
}
