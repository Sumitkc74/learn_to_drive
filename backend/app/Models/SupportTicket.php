<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportTicket extends Model
{
    public const TYPES = ['Complaint', 'Feature request', 'Content report', 'Data deletion', 'School claim', 'Other'];
    public const STATUSES = ['New', 'In Progress', 'Resolved'];
    /** Structured outcome for reported-content tickets. */
    public const RESOLUTIONS = ['fixed', 'not_a_problem', 'duplicate', 'needs_source_check'];
    protected $casts = ['resolved_at' => 'datetime'];
    protected $guarded = ['id'];
    public function user() { return $this->belongsTo(User::class); }
    public function replies() { return $this->hasMany(SupportReply::class)->orderBy('id'); }
}
