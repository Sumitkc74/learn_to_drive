<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class User extends Authenticatable implements HasMedia, MustVerifyEmail
{
    use HasApiTokens, HasFactory, Notifiable, InteractsWithMedia, TracksCreator;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phoneNumber',
        'role',
        'is_seed_admin',
        'is_active',
        'suspended_at',
        'suspension_reason',
        'last_login_at',
        'profileImage',
        'phone_verified_at',
        'must_change_password',
        'is_demo',
        'demo_session_id',
        'demo_role',
        'licence_category',
        'exam_date',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'google_id', 'mfa_secret', 'mfa_recovery_codes', 'mfa_last_step',
        'password',
        'remember_token',
        'phone_verification_code',
        'phone_verification_expires_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'premium_until'=>'datetime',
        'mfa_secret' => 'encrypted',
        'mfa_recovery_codes' => 'encrypted:array',
        'email_verified_at' => 'datetime',
        'review_backfilled_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'phone_verification_expires_at' => 'datetime',
        'is_seed_admin' => 'boolean',
        'is_active' => 'boolean',
        'is_demo' => 'boolean',
        'suspended_at' => 'datetime',
        'last_login_at' => 'datetime',
        'exam_date' => 'date',
    ];

    /**
     * Emails are stored trimmed and lowercased so the unique index, login
     * lookups, and Google matching all agree on one canonical form
     * (Postgres unique indexes are case-sensitive).
     */
    public static function normalizeEmail(?string $email): ?string
    {
        return $email === null ? null : mb_strtolower(trim($email));
    }

    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn ($value) => is_string($value) ? self::normalizeEmail($value) : $value,
        );
    }

    /** Case-insensitive lookup, tolerant of pre-normalization stored rows. */
    public static function findByEmailInsensitive(?string $email): ?self
    {
        $normalized = self::normalizeEmail($email);
        if ($normalized === null || $normalized === '') {
            return null;
        }

        return static::whereRaw('LOWER(email) = ?', [$normalized])->orderBy('id')->first();
    }

    /** True when another account already uses this email in any case. */
    public static function emailTakenByAnother(?string $email, ?int $ignoreId = null): bool
    {
        $normalized = self::normalizeEmail($email);
        if ($normalized === null || $normalized === '') {
            return false;
        }

        return static::whereRaw('LOWER(email) = ?', [$normalized])
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    public function getAvatarUrlAttribute(): string
    {
        $media = $this->getFirstMedia();
        if ($media) {
            $disk = \Illuminate\Support\Facades\Storage::disk($media->disk);
            $driver = config("filesystems.disks.{$media->disk}.driver");
            // Remote disks (R2/S3) are trusted as-is; checking them would
            // add a network request to every page render. Local disks are
            // checked because the container disk is ephemeral: after a
            // wipe the media row remains but the file is gone.
            if ($driver !== 'local' || $disk->exists($media->getPathRelativeToRoot())) {
                return $media->getUrl();
            }
        }

        return asset('dist/img/avatar.png');
    }

    /** Real accounts only: one-click demo admin/student accounts are for viewing, never counted as users. */
    public function scopeNotDemo($query)
    {
        return $query->where(fn ($q) => $q->where('is_demo', false)->orWhereNull('is_demo'));
    }

    /**
     * Real accounts only: not demo, test, admin or owner (seed
     * admin) accounts. Shared recognition for revenue/metrics and
     * for school partner status (DrivingSchool::partnerMemberships
     * — seeded/demo/test staff never make a school a partner).
     * The platform owner's own Premium payment is not revenue
     * either. Test
     * accounts are
     * recognised by test/demo/example markers in the email or name
     * (e.g. test@…, demo-…@…, …@example.com, "Test User"), because
     * manual test payments are recorded live and would otherwise
     * inflate revenue (Rs 1,000 of test Premium payments, Dec 2026).
     */
    public function scopeNotDemoOrTestAccount($query)
    {
        $table = $query->getModel()->getTable();

        return $query
            ->where(fn ($q) => $q->where($table.'.is_demo', false)->orWhereNull($table.'.is_demo'))
            ->where(fn ($q) => $q->whereRaw("COALESCE(LOWER({$table}.role), '') != ?", ['admin'])
                ->where(fn ($s) => $s->where($table.'.is_seed_admin', false)->orWhereNull($table.'.is_seed_admin')))
            ->whereRaw("COALESCE(LOWER({$table}.email), '') NOT LIKE ?", ['%test%'])
            ->whereRaw("COALESCE(LOWER({$table}.email), '') NOT LIKE ?", ['%demo%'])
            ->whereRaw("COALESCE(LOWER({$table}.email), '') NOT LIKE ?", ['%@example.%'])
            ->whereRaw("COALESCE(LOWER({$table}.name), '') NOT LIKE ?", ['%test%'])
            ->whereRaw("COALESCE(LOWER({$table}.name), '') NOT LIKE ?", ['%demo%'])
            ->whereRaw("COALESCE(LOWER({$table}.name), '') NOT LIKE ?", ['%example%'])
            ->where(fn ($q) => $q->whereRaw("COALESCE(LOWER({$table}.email), '') NOT IN (".implode(',', array_fill(0, max(1, count((array) config('payments.revenue_excluded_emails', []))), '?')).")", (array) config('payments.revenue_excluded_emails', []) ?: ['']));
    }

    /** Active non-admin users who currently have Premium access (same rule as hasPremium, minus Admin). */
    public function scopeWithPremiumAccess($query)
    {
        return $query->where('is_active', true)->where('role', '!=', 'Admin')
            ->where(fn ($q) => $q->where('role', 'PremiumUser')->orWhere('premium_until', '>', now())
                ->orWhereHas('schoolMemberships', fn ($m) => $m->where('role', 'Student')
                    ->where(fn ($e) => $e->where('enrollment_status', 'Active')->orWhereNull('enrollment_status'))
                    ->where(fn ($e) => $e->whereNull('enrollment_ends_at')->orWhere('enrollment_ends_at', '>', now()))
                    ->whereHas('school', fn ($s) => $s->where('status', 'Approved'))
                    ->where(fn ($e) => $e->where('booking_mode', 'live')
                        ->orWhereHas('school', fn ($s) => $s->where('booking_mode', 'practice')))));
    }

    public function hasPremium(): bool
    {
        return $this->is_active && (in_array($this->role,['Admin','PremiumUser']) || $this->premium_until?->isFuture()
            || $this->schoolMemberships()->where('role','Student')->where(fn($q)=>$q->where('enrollment_status','Active')->orWhereNull('enrollment_status'))->where(fn($q)=>$q->whereNull('enrollment_ends_at')->orWhere('enrollment_ends_at','>',now()))->whereHas('school',fn($q)=>$q->where('status','Approved'))
                // A practice enrollment only carries Premium while the
                // school is still practice; flipping to live ends it.
                ->where(fn($q)=>$q->where('booking_mode','live')
                    ->orWhereHas('school',fn($s)=>$s->where('booking_mode','practice')))->exists());
    }

    public function canBeManagedBy(User $actor): bool
    {
        if ($this->is_seed_admin) {
            return false;
        }

        return $actor->is_seed_admin || $this->role !== 'Admin';
    }

    public function demoSession() { return $this->belongsTo(DemoSession::class); }
    public function histories()
    {
        return $this->hasMany(UserHistory::class);
    }

    public function schoolMemberships()
    {
        return $this->hasMany(SchoolMembership::class);
    }

    public function schoolMembershipsForStaff()
    {
        return $this->schoolMemberships()->whereIn('role', ['Owner', 'Manager', 'Instructor']);
    }
}
