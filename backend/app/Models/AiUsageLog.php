<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class AiUsageLog extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['day' => 'date'];
    public function user() { return $this->belongsTo(User::class); }
}
