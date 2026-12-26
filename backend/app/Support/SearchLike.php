<?php

namespace App\Support;

/**
 * Case-insensitive LIKE operator for the active connection.
 *
 * SQLite and MySQL LIKE are case-insensitive for ASCII, PostgreSQL
 * LIKE is not: a search for "beta" or "Stop" silently missed
 * "Beta Driving" / "No stopping ahead" on Postgres (production and
 * the Postgres CI job) while passing on SQLite. PostgreSQL spells
 * the case-insensitive form ILIKE; every other driver keeps LIKE.
 * Same rule Question::scopeServableInPractice already used inline.
 */
class SearchLike
{
    /** @param object $query Eloquent/query builder (or relation) */
    public static function operator(object $query): string
    {
        return $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
    }
}
