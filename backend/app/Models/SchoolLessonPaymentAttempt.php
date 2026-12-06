<?php
namespace App\Models;
class SchoolLessonPaymentAttempt extends \Illuminate\Database\Eloquent\Model {
    public $incrementing=false; protected $keyType='string'; protected $guarded=['id'];
    public function payment(){ return $this->belongsTo(SchoolLessonPayment::class,'school_lesson_payment_id'); }
}
