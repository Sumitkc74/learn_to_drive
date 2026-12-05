<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassPackage extends Model
{
    protected $fillable = ['user_id', 'driving_school_id', 'days', 'start_date',
        'daily_time', 'session_minutes', 'price_paisa', 'status'];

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

    public function appointments()
    {
        return $this->hasMany(PackageAppointment::class)->orderBy('starts_at');
    }
}
