<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SchoolJoinRequest extends Model
{
    use HasFactory;

    protected $fillable = ['driving_school_id', 'user_id', 'status', 'enrollment_fee_paisa', 'expires_at', 'pending_key'];
    protected $casts = ['enrollment_fee_paisa' => 'integer', 'expires_at' => 'datetime'];

    public function school()
    {
        return $this->belongsTo(DrivingSchool::class, 'driving_school_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
