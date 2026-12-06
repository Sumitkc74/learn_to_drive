<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class LessonBooking extends Model
{
    protected $fillable = ['driving_lesson_id', 'learner_id', 'active_lesson_id', 'status', 'commission_percent_snapshot', 'booking_mode'];

    // Snapshot the school's mode at creation so a later practice->live
    // flip never re-labels an old practice booking as real.
    protected static function booted(): void
    {
        static::creating(function (LessonBooking $booking) {
            if (empty($booking->booking_mode)) {
                $booking->booking_mode = DrivingLesson::with('vehicle.school')
                    ->find($booking->driving_lesson_id)?->vehicle?->school?->booking_mode ?? 'practice';
            }
        });
    }

    public function isPracticeBooking(): bool
    {
        return ($this->booking_mode ?? 'practice') !== 'live';
    }
    protected $casts = ['commission_percent_snapshot' => 'integer'];
    public function lesson() { return $this->belongsTo(DrivingLesson::class, 'driving_lesson_id'); }
    public function learner() { return $this->belongsTo(User::class, 'learner_id'); }
    public function payment() { return $this->hasOne(SchoolLessonPayment::class); }
}
