<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Escalating per-account sign-in lockout, layered on top of the flat
 * route throttle (5/minute per account, generous per-IP cap for shared
 * NAT addresses). Consecutive credential failures lock the account for
 * 1 minute after 5, 5 minutes after 10, 15 minutes after 15, and
 * 60 minutes after 20. A successful sign-in clears the counter.
 *
 * State lives in the cache keyed by a hash of the normalized email, so
 * unknown addresses lock exactly like real ones and no account
 * existence is revealed by the lockout behaviour.
 */
class LoginLockout
{
    /** Consecutive failures => lock duration in seconds. */
    private const TIERS = [
        20 => 3600,
        15 => 900,
        10 => 300,
        5 => 60,
    ];

    private static function key(string $email): string
    {
        return 'login-lockout:'.hash('sha256', (string) User::normalizeEmail($email));
    }

    /** Seconds remaining on an active lock, or 0 when not locked. */
    public static function lockedFor(string $email): int
    {
        $state = Cache::get(self::key($email));
        $until = is_array($state) ? (int) ($state['locked_until'] ?? 0) : 0;

        return max(0, $until - time());
    }

    public static function recordFailure(string $email): void
    {
        $key = self::key($email);
        $state = Cache::get($key);
        $failures = (is_array($state) ? (int) ($state['failures'] ?? 0) : 0) + 1;

        $lockedUntil = is_array($state) ? (int) ($state['locked_until'] ?? 0) : 0;
        foreach (self::TIERS as $threshold => $seconds) {
            if ($failures >= $threshold) {
                $lockedUntil = max($lockedUntil, time() + $seconds);
                break;
            }
        }

        // Keep the counter for a day so slow, spaced-out guessing still
        // escalates; a success (clear()) resets it immediately.
        Cache::put($key, ['failures' => $failures, 'locked_until' => $lockedUntil], now()->addDay());
    }

    public static function clear(string $email): void
    {
        Cache::forget(self::key($email));
    }
}
