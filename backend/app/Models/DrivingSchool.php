<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class DrivingSchool extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    // Logo and gallery follow the configured media disk (R2 in production,
    // via MEDIA_DISK): both render for signed-out learners on the Find
    // Schools listing through the disk's public URL. They must NOT pin the
    // local 'public' disk — Render's free disk is wiped on every deploy.
    // The logo is a single file; the gallery holds up to
    // SchoolMedia::GALLERY_MAX_ITEMS images/videos.
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(\App\Support\SchoolMedia::LOGO_COLLECTION)->singleFile();
        $this->addMediaCollection(\App\Support\SchoolMedia::GALLERY_COLLECTION);
    }

    public function logoUrl(): ?string
    {
        return $this->getFirstMediaUrl(\App\Support\SchoolMedia::LOGO_COLLECTION) ?: null;
    }

    // Smaller WebP variants for listing/detail (Lighthouse: school
    // originals were ~185KiB each displayed at card size). Generated
    // on upload (sync queue by default); existing media get them via
    // `php artisan schools:optimize-images`. Views only reference a
    // variant once it exists, falling back to the original.
    public function registerMediaConversions(?\Spatie\MediaLibrary\MediaCollections\Models\Media $media = null): void
    {
        foreach (\App\Support\SchoolMedia::CONVERSIONS as $name => $width) {
            $this->addMediaConversion($name)
                ->width($width)
                ->format(function_exists('imagewebp') ? 'webp' : (function_exists('imagejpeg') ? 'jpg' : 'png'))
                ->quality(80)
                ->performOnCollections(\App\Support\SchoolMedia::LOGO_COLLECTION, \App\Support\SchoolMedia::GALLERY_COLLECTION);
        }
    }

    // Spatie builds a media URL from $media->model, and eager-loaded
    // media does not carry that inverse relation — so every logo and
    // gallery image on the schools page lazy-loaded its school again
    // (28 queries for 7 schools, every request, because the cached
    // page data is unserialized fresh). Point each loaded media item
    // back at this school so URL generation runs no queries.
    public function primeMediaUrlParents(): void
    {
        if ($this->relationLoaded('media')) {
            foreach ($this->media as $media) {
                $media->setRelation('model', $this);
            }
        }
    }

    protected $fillable = ['name', 'address', 'phone', 'email', 'status', 'latitude', 'longitude',
        'commission_percent', 'enrollment_fee_paisa', 'proposed_commission_percent', 'proposed_enrollment_fee_paisa',
        'rates_declined_at', 'rates_declined_reason', 'rates_declined_by', 'booking_mode',
        'package_14_price_paisa', 'package_30_price_paisa', 'class_seats',
        'class_start_time', 'class_end_time', 'class_breaks',
        'source_name', 'source_url', 'last_verified_at', 'demo_session_id', 'source_school_id'];

    // Proposed rates and decline details are platform/school
    // negotiation state: never serialized by default (any member
    // receiving the full school model in JSON would see them).
    // Owner/Manager responses explicitly makeVisible() them.
    public const RATE_PROPOSAL_FIELDS = ['proposed_commission_percent', 'proposed_enrollment_fee_paisa',
        'rates_declined_at', 'rates_declined_reason', 'rates_declined_by'];
    protected $hidden = self::RATE_PROPOSAL_FIELDS;

    protected $casts = ['latitude' => 'float', 'longitude' => 'float',
        'commission_percent' => 'integer', 'enrollment_fee_paisa' => 'integer',
        'proposed_commission_percent' => 'integer', 'proposed_enrollment_fee_paisa' => 'integer',
        'rates_declined_at' => 'datetime', 'rates_declined_by' => 'integer',
        'package_14_price_paisa' => 'integer', 'package_30_price_paisa' => 'integer', 'class_seats' => 'integer', 'class_breaks' => 'array',
        'last_verified_at' => 'datetime'];

    // Agreed rates are per school. A null agreed value means the school
    // uses the platform default from config — the platform cannot change
    // a school's agreed rate unilaterally; a new rate only applies once
    // the school accepts the platform's proposal.
    public function isPracticeBooking(): bool
    {
        return ($this->booking_mode ?? 'practice') !== 'live';
    }

    public function effectiveCommissionPercent(): int
    {
        return $this->commission_percent ?? (int)config('schools.commission_percent');
    }

    public function effectiveEnrollmentFeePaisa(): int
    {
        return $this->enrollment_fee_paisa ?? (int)config('schools.enrollment_fee_paisa');
    }

    // Package prices are set by the school; null means not offered yet.
    public function packagePricePaisa(int $days): ?int
    {
        return match ($days) {
            14 => $this->package_14_price_paisa,
            30 => $this->package_30_price_paisa,
            default => null,
        };
    }

    // Class operating window set by the school. Unset means the
    // default 06:00-19:00 with no breaks.
    public function classWindowStart(): string
    {
        return $this->class_start_time ?: '06:00';
    }

    public function classWindowEnd(): string
    {
        return $this->class_end_time ?: '19:00';
    }

    /** @return array<int, array{start: string, end: string}> */
    public function classBreaksList(): array
    {
        $breaks = is_string($this->class_breaks)
            ? json_decode($this->class_breaks, true) : $this->class_breaks;
        return collect(is_array($breaks) ? $breaks : [])
            ->filter(fn ($b) => isset($b['start'], $b['end']))
            ->values()->all();
    }

    public function classBreaksText(): string
    {
        return collect($this->classBreaksList())
            ->map(fn ($b) => $b['start'].'-'.$b['end'])->implode("\n");
    }

    // A session fits when it lies inside the operating window and does
    // not cross a break.
    public function sessionFitsWindow(string $time, int $minutes): bool
    {
        $toMinutes = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $start = $toMinutes($time);
        $end = $start + $minutes;
        if ($start < $toMinutes($this->classWindowStart())
            || $end > $toMinutes($this->classWindowEnd())) {
            return false;
        }
        foreach ($this->classBreaksList() as $break) {
            if ($start < $toMinutes($break['end']) && $end > $toMinutes($break['start'])) {
                return false;
            }
        }
        return true;
    }

    public function ratesDeclinedBy()
    {
        return $this->belongsTo(User::class, 'rates_declined_by');
    }

    // A partner school has real Owner/Manager staff who manage it
    // here: a claim an admin approved by granting that role. A
    // listed-only school is a directory entry compiled from a
    // public source: nobody from the school has claimed it, so its
    // instructors/cars/prices are not confirmed by the school.
    // Seeded, demo, test and platform-admin/owner accounts never
    // make a partner (same recognition as revenue/metrics,
    // User::notDemoOrTestAccount): Bagmati and Nepal Driving
    // Center stay Listed while only such staff hold Owner/Manager
    // memberships, even if seeded staff are promoted. Membership
    // itself is untouched — those accounts keep their access, the
    // school just is not labelled a partner.
    public function partnerMemberships()
    {
        return $this->hasMany(SchoolMembership::class)
            ->whereIn('role', ['Owner', 'Manager'])
            ->whereHas('user', fn ($u) => $u->where('is_active', true)
                ->whereNull('suspended_at')
                ->notDemoOrTestAccount());
    }

    public function isPartner(): bool
    {
        if (array_key_exists('partner_memberships_count', $this->attributes)) {
            return (int) $this->attributes['partner_memberships_count'] > 0;
        }
        return $this->partnerMemberships()->exists();
    }

    // Machine-readable form of the Partner/Listed label, for the
    // mobile API (web views render the plain-English label).
    public function listingType(): string
    {
        return $this->isPartner() ? 'partner' : 'listed';
    }

    // Only an http(s) source link is ever shown or serialized: an
    // admin-entered javascript:/data: value must not become a link.
    public function publicSourceUrl(): ?string
    {
        $url = trim((string) $this->source_url);
        return $url !== '' && in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['http', 'https'], true)
            ? $url : null;
    }

    // verified = checked within the re-verification window;
    // stale = checked, but longer ago than the window;
    // unrecorded = no check date on file. Never guessed.
    public function verificationState(): string
    {
        if (!$this->last_verified_at) return 'unrecorded';
        return $this->last_verified_at->copy()->addDays(
            max(1, (int) config('schools.reverification_days', 180)))->isFuture()
            ? 'verified' : 'stale';
    }

    // Re-check expiry policy: when the re-check date is missed the
    // listing is FLAGGED (badge on listing/detail/compare, flag in
    // admin) and stays visible — it is never hidden for staleness
    // alone, so learners still see the school with an honest
    // out-of-date label. Only status (Pending/Suspended) hides a
    // listing. See config/schools.php reverification_days.
    public function isReverificationOverdue(): bool
    {
        return $this->verificationState() === 'stale';
    }

    public function nextReverificationDue(): ?\Carbon\Carbon
    {
        return $this->last_verified_at?->copy()->addDays(
            max(1, (int) config('schools.reverification_days', 180)));
    }

    public function demoSession() { return $this->belongsTo(DemoSession::class); }
    public function sourceSchool() { return $this->belongsTo(self::class, 'source_school_id'); }
    public function scopePublicListing($query) { return $query->whereNull('demo_session_id'); }
    public function isDemoClone(): bool { return $this->demo_session_id !== null; }
    public function memberships()
    {
        return $this->hasMany(SchoolMembership::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'school_memberships')
            ->withPivot('role')
            ->withTimestamps();
    }
}
