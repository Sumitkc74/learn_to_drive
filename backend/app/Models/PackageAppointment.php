<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PackageAppointment extends Model
{
    protected $fillable = ['class_package_id', 'appointment_date', 'starts_at',
        'ends_at', 'instructor_id', 'lesson_vehicle_id', 'status'];

    protected $casts = ['appointment_date' => 'date',
        'starts_at' => 'datetime', 'ends_at' => 'datetime'];

    public function package()
    {
        return $this->belongsTo(ClassPackage::class, 'class_package_id');
    }

    public function instructor()
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    public function vehicle()
    {
        return $this->belongsTo(LessonVehicle::class, 'lesson_vehicle_id');
    }
}
