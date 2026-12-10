<?php
namespace App\Support;
use Closure;
use Illuminate\Support\Facades\Cache;

// Cache for public, non-personalized query results only (homepage
// stats, schools directory/detail, notices). Uses the configured
// cache store (file on Render); no Redis needed. Invalidation bumps
// a per-group version so every key in the group is orphaned at once
// (file cache has no tags); orphaned entries expire by TTL.
class PublicCache
{
    public const TTL_HOME = 600;     // 10 minutes
    public const TTL_SCHOOLS = 600;  // 10 minutes
    public const TTL_NOTICES = 300;  // 5 minutes

    public static function remember(string $group, string $key, int $ttl, Closure $callback): mixed
    {
        return Cache::remember(
            'public:'.$group.':v'.self::version($group).':'.$key,
            $ttl,
            $callback
        );
    }

    public static function invalidate(string ...$groups): void
    {
        foreach ($groups as $group) {
            $key = 'public:'.$group.':version';
            Cache::add($key, 1);
            Cache::increment($key);
        }
    }

    private static function version(string $group): int
    {
        return (int) Cache::rememberForever('public:'.$group.':version', fn () => 1);
    }
}
