<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SchoolMembership extends Model
{
    use HasFactory;

    protected $fillable = ['driving_school_id', 'user_id', 'role', 'enrollment_source', 'enrollment_fee_paisa', 'enrollment_status', 'enrollment_ends_at', 'booking_mode'];

    // Snapshot the school's mode at creation (see LessonBooking).
    protected static function booted(): void
    {
        static::creating(function (SchoolMembership $membership) {
            if (empty($membership->booking_mode)) {
                $membership->booking_mode = DrivingSchool::whereKey($membership->driving_school_id)
                    ->value('booking_mode') ?? 'practice';
            }
        });
    }

    public function isPracticeBooking(): bool
    {
        return ($this->booking_mode ?? 'practice') !== 'live';
    }
    protected $casts = ['share_progress' => 'boolean', 'enrollment_fee_paisa' => 'integer', 'enrollment_ends_at' => 'datetime'];

    // Active means the status says so and any scheduled end has not
    // passed yet (the expiry sweep that flips the status is scheduled
    // separately; this check is correct even before it runs).
    public function isEnrollmentActive(): bool
    {
        return ($this->enrollment_status ?? 'Active') === 'Active'
            && ($this->enrollment_ends_at === null || $this->enrollment_ends_at->isFuture());
    }

    public function school()
    {
        return $this->belongsTo(DrivingSchool::class, 'driving_school_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
