<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LessonSchedule extends Model
{
    protected $fillable = ['instructor_id', 'lesson_vehicle_id', 'days_of_week', 'start_time', 'duration_minutes', 'price_npr', 'meeting_point', 'active'];
    protected $casts = ['days_of_week' => 'array', 'active' => 'boolean'];
    public function instructor() { return $this->belongsTo(User::class, 'instructor_id'); }
    public function vehicle() { return $this->belongsTo(LessonVehicle::class, 'lesson_vehicle_id'); }
    public function lessons() { return $this->hasMany(DrivingLesson::class, 'lesson_schedule_id'); }
}
