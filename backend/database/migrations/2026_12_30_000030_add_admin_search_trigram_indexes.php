<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Trigram (pg_trgm) GIN indexes for the admin global search
// (Admin\SearchController), which runs ILIKE '%term%' across the 31
// text/varchar columns below. A leading-wildcard ILIKE cannot use a
// plain btree index, so every section was a sequential scan; a
// gin_trgm_ops index can answer it (PostgreSQL can bitmap-OR the
// per-column indexes for the OR across a section's columns). Terms
// shorter than three characters still fall back to a scan — pg_trgm
// has no trigram to look up — which is fine at these table sizes.
//
// Column list verified against the create/widen migrations: every
// searched column is string/text (descriptions and questions.
// explanation are TEXT since the widening migrations), so none are
// skipped. Note the table is exam_information (singular, Laravel's
// uncountable plural for ExamInformation), and camelCase columns
// (phoneNumber, nepaliTitle, ...) are quoted identifiers in
// PostgreSQL, so they are double-quoted here exactly as created.
//
// PostgreSQL-only: SQLite (the test suite) has no pg_trgm, so up()
// and down() are no-ops there. Index creation is deliberately NOT
// concurrent and NOT wrapped in a try/catch:
//  - tables are small (questions ~1,178 rows), so the brief write
//    lock of a plain CREATE INDEX is negligible, and CONCURRENTLY
//    cannot run inside the migration transaction;
//  - pg_trgm is a trusted extension (PostgreSQL 13+), so the
//    database owner can CREATE EXTENSION without superuser, which
//    is the normal Aiven setup. If the Aiven role is ever denied,
//    the migration must fail loudly at deploy time rather than
//    silently leave the search on sequential scans while everyone
//    believes it is indexed; enable pg_trgm for the database, then
//    re-run — IF NOT EXISTS makes the re-run safe either way.
return new class extends Migration
{
    /** @var array<string, list<string>> table => searched columns */
    private const COLUMNS = [
        'users' => ['name', 'email', 'phoneNumber'],
        'questions' => ['question', 'option1', 'option2', 'option3', 'option4', 'category', 'explanation'],
        'notices' => ['title', 'nepaliTitle', 'description', 'nepaliDescription'],
        'traffic_signs' => ['name', 'nepaliSignName', 'description'],
        'vision_tests' => ['testNumber'],
        'exam_papers' => ['name', 'description'],
        'exam_information' => ['name', 'description'],
        'tutorials' => ['title', 'description', 'videoLink'],
        'driving_schools' => ['name', 'address', 'email', 'phone'],
        'driving_lessons' => ['meeting_point'],
        'lesson_bookings' => ['status'],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement(sprintf(
                    'CREATE INDEX IF NOT EXISTS "%s" ON "%s" USING gin ("%s" gin_trgm_ops)',
                    self::indexName($table, $column),
                    $table,
                    $column
                ));
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        // Drop only this migration's indexes. The pg_trgm extension
        // is left installed: other objects may depend on it, and an
        // unused extension is harmless.
        foreach (array_reverse(self::COLUMNS, true) as $table => $columns) {
            foreach (array_reverse($columns) as $column) {
                DB::statement(sprintf('DROP INDEX IF EXISTS "%s"', self::indexName($table, $column)));
            }
        }
    }

    private static function indexName(string $table, string $column): string
    {
        // e.g. users_phonenumber_trgm_idx; longest is
        // exam_information_description_trgm_idx (38 chars, well under
        // PostgreSQL's 63-byte identifier limit).
        return $table.'_'.strtolower($column).'_trgm_idx';
    }
};
