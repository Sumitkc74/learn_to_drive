<?php
namespace App\Support;
use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

// Cache for public, non-personalized query results only (homepage
// stats, schools directory/detail, notices). Invalidation bumps a
// per-group version so every key in the group is orphaned at once
// (file cache has no tags); orphaned entries expire by TTL.
//
// Production runs CACHE_DRIVER=database on a remote database, which
// made every "cached" read a remote round-trip (version lookup +
// value lookup per remember()) and the schools page took ~4.6s to
// first byte despite being cached. Public data is identical for
// every visitor and the app runs as one instance, so when the
// default store is the database this uses the local file store
// instead. Other environments (tests use the array store) keep the
// configured store, so test isolation is unchanged.
class PublicCache
{
    public const TTL_HOME = 600;     // 10 minutes
    public const TTL_SCHOOLS = 600;  // 10 minutes
    public const TTL_NOTICES = 300;  // 5 minutes
    // Guest course counts change as seats book; a minute bounds how
    // stale "no upcoming courses" can be even without invalidation
    // (lesson/booking saves also invalidate the schools group).
    public const TTL_COURSE_COUNTS = 60;

    // Per-request version memo: a page asks for the same group's
    // version several times. Web requests only — long-running
    // console processes must always re-read it.
    private static array $versions = [];

    private static function store(): Repository
    {
        return config('cache.default') === 'database'
            ? Cache::store('file')
            : Cache::store();
    }

    public static function remember(string $group, string $key, int $ttl, Closure $callback): mixed
    {
        return self::store()->remember(
            'public:'.$group.':v'.self::version($group).':'.$key,
            $ttl,
            $callback
        );
    }

    public static function invalidate(string ...$groups): void
    {
        foreach ($groups as $group) {
            $key = 'public:'.$group.':version';
            self::store()->add($key, 1);
            self::store()->increment($key);
            unset(self::$versions[$group]);
        }
    }

    private static function version(string $group): int
    {
        if (!app()->runningInConsole() && isset(self::$versions[$group])) {
            return self::$versions[$group];
        }
        $version = (int) self::store()->rememberForever('public:'.$group.':version', fn () => 1);
        if (!app()->runningInConsole()) {
            self::$versions[$group] = $version;
        }
        return $version;
    }
}
