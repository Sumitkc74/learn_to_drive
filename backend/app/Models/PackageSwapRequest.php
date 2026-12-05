<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PackageSwapRequest extends Model
{
    protected $fillable = ['requester_id', 'target_user_id', 'driving_school_id',
        'class_package_id', 'days', 'start_date', 'daily_time', 'session_minutes', 'status', 'held_until'];

    protected $casts = ['days' => 'integer', 'start_date' => 'date',
        'session_minutes' => 'integer', 'held_until' => 'datetime'];

    public function requester()
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function targetUser()
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    public function school()
    {
        return $this->belongsTo(DrivingSchool::class, 'driving_school_id');
    }

    public function conflictingPackage()
    {
        return $this->belongsTo(ClassPackage::class, 'class_package_id');
    }
}
