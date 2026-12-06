<?php
namespace App\Models;
class SchoolLessonPaymentAttempt extends \Illuminate\Database\Eloquent\Model {
    public $incrementing=false; protected $keyType='string'; protected $guarded=['id'];
    protected $casts=['live'=>'boolean','amount_paisa'=>'integer','paid_at'=>'datetime','refund_requested_at'=>'datetime','refunded_at'=>'datetime'];
    public function payment(){ return $this->belongsTo(SchoolLessonPayment::class,'school_lesson_payment_id'); }
}
