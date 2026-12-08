<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Notice extends Model
{
    use HasFactory, SoftDeletes, TracksCreator;

    public const CATEGORIES = [
        'distribution' => 'Licence distribution',
        'examination' => 'Examination',
        'guidelines' => 'Guidelines',
        'general' => 'General announcements',
    ];

    // Existing notices have no category field. Classify from their bilingual titles.
    public const CATEGORY_SQL = "CASE
        WHEN LOWER(title) LIKE '%printed driving licen%' OR LOWER(title) LIKE '%distribution%' OR nepaliTitle LIKE '%वितरण%' THEN 'distribution'
        WHEN LOWER(title) LIKE '%guideline%' OR nepaliTitle LIKE '%कार्यविधि%' OR nepaliTitle LIKE '%निर्देशिका%' THEN 'guidelines'
        WHEN LOWER(title) LIKE '%exam%' OR LOWER(title) LIKE '%trial%' OR nepaliTitle LIKE '%परीक्षा%' THEN 'examination'
        ELSE 'general' END";
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'title',
        'description',
        'nepaliTitle',
        'nepaliDescription',
        'link',
        'status',
        'publish_at',
        'expires_at',
        'source_name',
        'source_url',
        'government_notice_import_id',
    ];

    protected static function booted(): void
    {
        static::saving(function (Notice $notice) {
            if ($notice->status === 'Published' && !$notice->publish_at && ($notice->isDirty('status') || !$notice->exists)) {
                $notice->publish_at = now();
            }
        });
    }

    protected $casts = [
        'publish_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function scopeVisibleToLearners($query)
    {
        return $query->where('status', 'Published')
            ->where(fn ($builder) => $builder->whereNull('publish_at')->orWhere('publish_at', '<=', now()))
            ->where(fn ($builder) => $builder->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function getPublicationStateAttribute(): string
    {
        if ($this->status !== 'Published') return $this->status;
        if ($this->publish_at?->isFuture()) return 'Scheduled';
        if ($this->expires_at?->isPast()) return 'Expired';
        return 'Active';
    }
}
