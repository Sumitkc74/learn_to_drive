<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Contracts\Auth\MustVerifyEmail;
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
        'phone_verified_at' => 'datetime',
        'phone_verification_expires_at' => 'datetime',
        'is_seed_admin' => 'boolean',
        'is_active' => 'boolean',
        'suspended_at' => 'datetime',
        'last_login_at' => 'datetime',
    ];

    public function getAvatarUrlAttribute(): string
    {
        return $this->getFirstMediaUrl() ?: asset('dist/img/avatar.png');
    }

    public function hasPremium(): bool
    {
        return $this->is_active && (in_array($this->role,['Admin','PremiumUser']) || $this->premium_until?->isFuture()
            || $this->schoolMemberships()->where('role','Student')->where(fn($q)=>$q->where('enrollment_status','Active')->orWhereNull('enrollment_status'))->whereHas('school',fn($q)=>$q->where('status','Approved'))->exists());
    }

    public function canBeManagedBy(User $actor): bool
    {
        if ($this->is_seed_admin) {
            return false;
        }

        return $actor->is_seed_admin || $this->role !== 'Admin';
    }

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
