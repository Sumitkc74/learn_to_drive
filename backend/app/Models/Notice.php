<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Notice extends Model
{
    use HasFactory, SoftDeletes, TracksCreator;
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
        'category',
        'transport_office',
        'district',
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
        'notified_at' => 'datetime',
        'link_checked_at' => 'datetime',
    ];

    public function governmentImport()
    {
        return $this->belongsTo(GovernmentNoticeImport::class, 'government_notice_import_id');
    }

    /** Date the government originally published this notice, if recorded. */
    public function originalPublishedAt(): ?\Illuminate\Support\Carbon
    {
        return $this->governmentImport?->source_published_at;
    }

    /**
     * Date this notice was brought into Learn to Drive: when the
     * importer fetched it from the government website, falling back
     * to when the notice row was created on approval. Null for
     * admin-written announcements, which were never imported.
     */
    public function importedAt(): ?\Illuminate\Support\Carbon
    {
        if ($this->government_notice_import_id === null) return null;
        return $this->governmentImport?->fetched_at ?? $this->created_at;
    }

    /** Date shown to learners: original government publication date when
     *  recorded, else this site's publish/added date. The import date
     *  (when we fetched it) is never the headline date. */
    public function displayDate(): ?\Illuminate\Support\Carbon
    {
        return $this->originalPublishedAt() ?? $this->publish_at ?? $this->created_at;
    }

    private const DISPLAY_DATE_SQL = 'COALESCE((SELECT source_published_at FROM government_notice_imports WHERE government_notice_imports.id = notices.government_notice_import_id), notices.publish_at, notices.created_at)';

    public function scopeOrderByDisplayDate($query, string $direction = 'desc')
    {
        return $query->orderByRaw(self::DISPLAY_DATE_SQL.' '.(strtolower($direction) === 'asc' ? 'ASC' : 'DESC'));
    }

    public function scopeWhereDisplayDateAtLeast($query, $date)
    {
        return $query->whereRaw(self::DISPLAY_DATE_SQL.' >= ?', [$date]);
    }

    public function scopeVisibleToLearners($query)
    {
        return $query->where('status', 'Published')
            ->where(fn ($builder) => $builder->whereNull('publish_at')->orWhere('publish_at', '<=', now()))
            ->where(fn ($builder) => $builder->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** True when the weekly link check found the source link dead. */
    public function sourceLinkBroken(): bool
    {
        return $this->link_status === 'dead';
    }

    // Notice categories (see the add_categories migration); the
    // notices list and detail views label rows from this map.
    public const CATEGORIES = [
        'Exam' => 'Exam',
        'Licence' => 'Licence',
        'Renewal' => 'Renewal',
        'Vehicle' => 'Vehicle',
        'General' => 'General',
    ];

    // Words that mark a notice as exam-related for the notifications bell.
    public const EXAM_KEYWORDS = ['exam', 'trial', 'license', 'licence', 'परीक्षा', 'लिखित', 'लाइसेन्स', 'अनुमतिपत्र'];

    // Admin-written notices (not imported from a government site) are the
    // app's own announcements: new features and updates.
    public function isAnnouncement(): bool
    {
        return $this->government_notice_import_id === null;
    }

    public function isExamRelated(): bool
    {
        $text = mb_strtolower(collect([$this->title, $this->description, $this->nepaliTitle, $this->nepaliDescription])->filter()->implode(' '));
        foreach (self::EXAM_KEYWORDS as $word) {
            if (str_contains($text, mb_strtolower($word))) return true;
        }
        return false;
    }

    // Personally relevant to a learner: exam news or an app announcement.
    // Every other notice still lives in the full notices list.
    public function isRelevant(): bool
    {
        return $this->isAnnouncement() || $this->isExamRelated();
    }

    public function getPublicationStateAttribute(): string
    {
        if ($this->status !== 'Published') return $this->status;
        if ($this->publish_at?->isFuture()) return 'Scheduled';
        if ($this->expires_at?->isPast()) return 'Expired';
        return 'Active';
    }
}
