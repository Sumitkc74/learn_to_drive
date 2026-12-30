<?php
namespace App\Models;
class LearnerReviewItem extends \Illuminate\Database\Eloquent\Model
{
    protected $guarded = ['id'];
    protected $casts = ['due_at' => 'datetime', 'last_reviewed_at' => 'datetime', 'interval_days' => 'integer'];
    public function user() { return $this->belongsTo(User::class); }
    public function scopeDue($query) { return $query->where('due_at', '<=', now()); }
}
