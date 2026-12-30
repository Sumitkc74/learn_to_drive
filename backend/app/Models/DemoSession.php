<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class DemoSession extends Model {
 protected $fillable=['token_hash','source_school_id','school_id','last_role','expires_at'];
 protected $hidden=['token_hash'];
 protected $casts=['expires_at'=>'datetime'];
 public function users(){return $this->hasMany(User::class);}
 public function school(){return $this->belongsTo(DrivingSchool::class,'school_id');}
 public function sourceSchool(){return $this->belongsTo(DrivingSchool::class,'source_school_id');}
 public function userForRole(string $role): ?User { return $this->users()->where('demo_role',$role)->first(); }
 public function isExpired(): bool { return !$this->expires_at || $this->expires_at->isPast(); }
}
