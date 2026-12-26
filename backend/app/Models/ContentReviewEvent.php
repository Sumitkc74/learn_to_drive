<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

/** One editorial workflow transition (draft/review/approve/...). */
class ContentReviewEvent extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['created_at' => 'datetime'];
    public function actor() { return $this->belongsTo(User::class, 'actor_id'); }
}
