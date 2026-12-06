<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassPackage extends Model
{
    protected $fillable = ['user_id', 'driving_school_id', 'days', 'start_date',
        'daily_time', 'session_minutes', 'price_paisa', 'status', 'booking_mode'];

    // Snapshot the school's mode at creation (see LessonBooking).
    protected static function booted(): void
    {
        static::creating(function (ClassPackage $package) {
            if (empty($package->booking_mode)) {
                $package->booking_mode = DrivingSchool::whereKey($package->driving_school_id)
                    ->value('booking_mode') ?? 'practice';
            }
        });
    }

    public function isPracticeBooking(): bool
    {
        return ($this->booking_mode ?? 'practice') !== 'live';
    }

    protected $casts = ['days' => 'integer', 'start_date' => 'date',
        'session_minutes' => 'integer', 'price_paisa' => 'integer'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function school()
    {
        return $this->belongsTo(DrivingSchool::class, 'driving_school_id');
    }

    // An Active package whose last appointment has ended is Completed.
    // Computed on read so the status is right even between sweeps.
    public function refreshCompletion(): void
    {
        if ($this->status !== 'Active') return;
        $lastEnd = $this->appointments()->where('status', 'Booked')->max('ends_at');
        if ($lastEnd && \Carbon\Carbon::parse($lastEnd)->lte(now())) {
            $this->update(['status' => 'Completed']);
        }
    }

    public function appointments()
    {
        return $this->hasMany(PackageAppointment::class)->orderBy('starts_at');
    }
}
