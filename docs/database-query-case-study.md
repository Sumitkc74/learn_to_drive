# Database query optimization case study (item 16)

Real optimizations in this codebase, each verified in source on
25 Dec 2026. Numbers are the ones recorded when the fixes landed
(`docs/case-study.md`, test comments); no new benchmark is claimed.
Related: [database-scalability-audit.md](database-scalability-audit.md)
(duplicate audit, schema notes) and [quality.md](quality.md).

## 1. camelCase column folded by PostgreSQL — search 500s

Library search ranked results with a raw ordering expression over the
title column. For vision tests that column is `testNumber`, and
unquoted identifiers fold to lowercase in PostgreSQL, so the live
search referenced a non-existent `testnumber` column and returned
500 — while MySQL, which is case-insensitive here, worked.

Fix (`Learner\LibraryController::searchGroups`, shared by the web
page and the learner API so ranking cannot drift): quote the column
through the query grammar (`$grammar->wrap($field)`) and cast before
`LOWER()` (`TEXT` on PostgreSQL, `CHAR` elsewhere), keeping the
exact > prefix > contains ranking portable across SQLite, MySQL and
PostgreSQL. The search term stays a bound parameter.

Pinned by `LibrarySearchRegressionTest` (match in every collection,
vision test found by number) and `QueryOptimizationSliceDTest`
(exact `42` before prefix `42x` before contains `x42x`).

Lesson: raw SQL is where database portability breaks; route
identifiers through the grammar.

## 2. N+1 from eager-loaded media — 28 queries per schools page

The schools directory eager-loaded each school's media, but Spatie
builds a media URL from `$media->model`, and eager-loaded media does
not carry that inverse relation. Every logo/gallery URL therefore
lazy-loaded its school again: 28 queries for 7 schools on every
request, because cached page data is unserialized fresh.

Fix (`DrivingSchool::primeMediaUrlParents`): after loading, point
each media item back at its school with
`$media->setRelation('model', $this)`, so URL generation runs no
queries. Called from the web directory/detail
(`Learner\SchoolMapController`) and the mobile API
(`API\MobileDrivingController`). Together with smaller WebP image
variants and OPcache, schools-page server response went from ~4.6 s
to 0.57–0.88 s on the small demo container.

Pinned by `SchoolsPerformanceTest` (warm guest directory and detail
run zero data queries under the serialized production cache;
signed-in detail stays lean with no writes) and
`QueryOptimizationSliceDTest` (primed media URL generation is
query-free).

Related N+1 shapes fixed the same way — select the related state in
the main query instead of per row:

- Booking provider availability is computed with `withExists` in the
  bookings query (`Learner\DrivingLessonController::bookings`), not
  one query per displayed booking.
- Held waitlist offers for a lesson list are one `whereIn` query
  keyed by lesson id, not a lookup per lesson.
- Bulk-import duplicate detection uses one bounded candidate query
  per upload (imports capped at 500 rows) instead of up to 500
  per-row duplicate queries (`Admin\BulkImportController`).

## 3. Composite indexes for the hot public paths

Two reversible migrations, each checked against existing indexes
first so nothing duplicates a single-column index that already
existed:

`2026_09_28_000014_index_school_lesson_queries`

| Index | Columns | Serves |
| --- | --- | --- |
| `schools_status_name_idx` | driving_schools(status, name) | approved-school directory sort |
| `memberships_staff_lookup_idx` | school_memberships(user_id, role, driving_school_id) | user → school staff lookup |
| `vehicles_instructor_school_idx` | lesson_vehicles(instructor_id, driving_school_id) | instructor cars |
| `lessons_vehicle_schedule_idx` | driving_lessons(lesson_vehicle_id, cancelled, starts_at, ends_at) | overlap checks per vehicle |
| `lessons_availability_idx` | driving_lessons(cancelled, starts_at) | available lessons |
| `bookings_lesson_status_idx` | lesson_bookings(driving_lesson_id, status) | bookings per lesson |
| `bookings_learner_status_idx` | lesson_bookings(learner_id, status, id) | learner booking history |

`2026_12_10_000010_add_public_query_indexes`

| Index | Columns | Serves |
| --- | --- | --- |
| `notices_visible_idx` | notices(status, publish_at, expires_at, id) | `visibleToLearners()` window, newest first |
| `questions_practice_idx` | questions(status, language, category) | practice/mock draws |
| `questions_pool_idx` | questions(status, licence_category, category) | official-pool draws |
| `media_collection_idx` | media(model_type, model_id, collection_name) | media per collection (morph index has no collection) |

`QueryOptimizationSliceDTest` asserts each index exists after
migrations with exactly these columns in this order, so a future
migration cannot silently drop or reorder one. Index *use* by the
planner was confirmed with SQLite EXPLAIN when the school/lesson
indexes landed (database-scalability-audit.md); production
PostgreSQL plans have not been re-measured here.

## 4. The cache that cost more than the query

Public pages were "cached", yet the schools page took ~4.6 s to
first byte: production `CACHE_DRIVER=database` on a remote database
made every cached read two remote round-trips (version lookup +
value lookup). `App\Support\PublicCache` now uses the local file
store when the configured store is the database — public data is
identical for every visitor and the app runs as one instance — with
per-group version bumps for invalidation and TTLs of 60–600 s by
volatility. Tests keep the array store, so isolation is unchanged.
Pinned by `PublicCacheTest` and `SchoolsPerformanceTest`.

## 5. Bounded reads everywhere else

- API list endpoints select only the columns they return and eager
  load `media` (`API\*Controller`), instead of hydrating full models.
- Long scans stream: `chunkById(100)` for scheduled jobs (reminders,
  expiry, finalizing mocks), `cursor()` for exports, audits and
  progress aggregation — memory stays flat as tables grow.
- Search and list pages paginate or `limit(10)` per group; the
  offline pack selects only the columns it ships and eager loads
  media once for all questions/signs.

## Limits

- `%term%` LIKE searches and `LOWER(TRIM(...))` normalization can
  still scan rows; indexed full-text search is justified only when
  measured traffic demands it (database-scalability-audit.md).
- Figures above are from the small demo container and the recorded
  fixes, not a load test. Concurrent booking/import behaviour and
  production PostgreSQL query plans remain unmeasured.
