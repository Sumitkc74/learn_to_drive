<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\{SchoolLessonPayment,SchoolLessonPaymentAttempt};
use App\Support\DemoPrivacy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class SchoolPaymentController extends Controller {
    public function index(){
        $payments=SchoolLessonPayment::with('booking.learner','booking.lesson.vehicle.school','attempts')->latest()->paginate(25);
        // Demo admin: mask the learner and provider references before
        // render so they never reach the HTML.
        if(DemoPrivacy::isDemoAdmin())foreach($payments->items() as $payment)DemoPrivacy::maskSchoolLessonPayment($payment);
        return view('admin.schools.payments',['payments'=>$payments]);
    }
    public function refund(Request $r,string $payment){
        $d=$r->validate(['refund_reference'=>'required|string|max:255|unique:school_lesson_payments,refund_reference','confirmed'=>'accepted']);
        DB::transaction(function()use($r,$payment,$d){
            $p=SchoolLessonPayment::whereKey($payment)->lockForUpdate()->firstOrFail();abort_unless($p->status==='RefundRequested',422);
            $p->update(['status'=>'Refunded','refund_reference'=>$d['refund_reference'],'refunded_at'=>now()]);
            \App\Models\AuditLog::create(['actor_id'=>$r->user()->id,'event'=>'school.refund_recorded','subject_type'=>SchoolLessonPayment::class,'subject_label'=>'School refund','new_values'=>['payment_id'=>$p->id,'reference'=>$d['refund_reference']]]);
            \App\Services\SchoolNotifications::send($p->booking->learner_id,'Your school lesson refund was recorded. View your receipt.');
        });
        return back()->with('success',__('Completed merchant refund recorded.'));
    }
    // Records a completed merchant refund for a duplicate paid
    // attempt flagged by verification (the main payment stays Paid).
    public function refundAttempt(Request $r,string $attempt){
        $d=$r->validate(['refund_reference'=>'required|string|max:255|unique:school_lesson_payment_attempts,refund_reference|unique:school_lesson_payments,refund_reference','confirmed'=>'accepted']);
        DB::transaction(function()use($r,$attempt,$d){
            $a=SchoolLessonPaymentAttempt::whereKey($attempt)->lockForUpdate()->firstOrFail();
            abort_unless($a->refund_requested_at && !$a->refunded_at,422);
            $a->update(['status'=>'Refunded','refund_reference'=>$d['refund_reference'],'refunded_at'=>now()]);
            \App\Models\AuditLog::create(['actor_id'=>$r->user()->id,'event'=>'school.duplicate_refund_recorded','subject_type'=>SchoolLessonPayment::class,'subject_label'=>'Duplicate school refund','new_values'=>['payment_id'=>$a->school_lesson_payment_id,'attempt_id'=>$a->id,'reference'=>$d['refund_reference']]]);
            \App\Services\SchoolNotifications::send($a->payment->booking->learner_id,'Your duplicate school lesson payment refund was recorded. View your receipt.');
        });
        return back()->with('success',__('Completed merchant refund recorded.'));
    }

    // Mark/unmark a school lesson payment as excluded from revenue
    // (test/demo/owner/irregular) with a reason; revenue() respects
    // the flag. Booking and access are untouched.
    public function toggleRevenueExclusion(Request $r,string $payment){
        abort_unless($r->user()?->role==='Admin',403);
        $d=$r->validate(['excluded'=>['required','boolean'],'reason'=>['nullable','required_if:excluded,1,true','string','max:255']]);
        DB::transaction(function()use($r,$payment,$d){
            $p=SchoolLessonPayment::whereKey($payment)->lockForUpdate()->firstOrFail();
            $was=$p->excluded_from_revenue_at!==null;
            $p->update($d['excluded']?['excluded_from_revenue_at'=>now(),'excluded_from_revenue_by'=>$r->user()->id,'excluded_from_revenue_reason'=>$d['reason']]
                :['excluded_from_revenue_at'=>null,'excluded_from_revenue_by'=>null,'excluded_from_revenue_reason'=>null]);
            \App\Models\AuditLog::create(['actor_id'=>$r->user()->id,'event'=>$d['excluded']?'school.excluded_from_revenue':'school.included_in_revenue','subject_type'=>SchoolLessonPayment::class,'subject_label'=>$d['excluded']?'School payment excluded from revenue':'School payment included in revenue','old_values'=>['excluded'=>$was],'new_values'=>['payment_id'=>$p->id,'amount_paisa'=>$p->amount_paisa,'reason'=>$d['reason']??null]]);
        });
        return back()->with('success',$d['excluded']?__('Payment excluded from revenue.'):__('Payment included in revenue again.'));
    }
}
