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
        // Detail page eager-loads appointments; don't re-query max().
        $lastEnd = $this->relationLoaded('appointments')
            ? $this->appointments->where('status', 'Booked')->max('ends_at')
            : $this->appointments()->where('status', 'Booked')->max('ends_at');
        if ($lastEnd && \Carbon\Carbon::parse($lastEnd)->lte(now())) {
            // Conditional update: only complete a package that is still
            // Active in the database, so a concurrent cancellation is
            // never overwritten back to Completed.
            $updated = static::whereKey($this->id)->where('status', 'Active')
                ->update(['status' => 'Completed', 'updated_at' => now()]);
            if ($updated) {
                $this->status = 'Completed';
                $this->syncOriginalAttribute('status');
            } else {
                // Someone else changed it first; reflect that instead
                // of leaving this instance claiming Active.
                $this->status = static::whereKey($this->id)->value('status') ?? $this->status;
                $this->syncOriginalAttribute('status');
            }
        }
    }

    public function appointments()
    {
        return $this->hasMany(PackageAppointment::class)->orderBy('starts_at');
    }
}
