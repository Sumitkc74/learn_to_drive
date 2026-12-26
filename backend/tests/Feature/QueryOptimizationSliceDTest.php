<?php

namespace Tests\Feature;

use App\Http\Controllers\Learner\LibraryController;
use App\Models\DrivingSchool;
use App\Models\VisionTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/**
 * Slice D item 16 pins for the optimizations documented in
 * docs/database-query-case-study.md: the composite indexes exist
 * with the intended columns, library search ranks exact > prefix >
 * contains over the camelCase testNumber column, and primed media
 * parents make URL generation query-free. Page-level query counts
 * live in SchoolsPerformanceTest / SchoolDetailPageTest.
 */
class QueryOptimizationSliceDTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, list<string>> index name => columns, in order */
    private function indexesOf(string $table): array
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            // PRAGMA is SQLite-only. pg_indexes carries the CREATE
            // INDEX statement; the column list is its final
            // parenthesised part, in index order.
            $indexes = [];
            foreach (DB::select(
                'SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = ? AND tablename = ?',
                ['public', $table]) as $index) {
                if (! preg_match('/\(([^()]*)\)\s*$/', $index->indexdef, $m)) {
                    continue;
                }
                $indexes[$index->indexname] = array_map(
                    fn ($column) => trim(explode(' ', trim($column))[0], '"'),
                    explode(',', $m[1]));
            }

            return $indexes;
        }
        if ($driver === 'mysql') {
            $indexes = [];
            foreach (DB::select(
                'SELECT INDEX_NAME AS name, COLUMN_NAME AS col FROM information_schema.STATISTICS'
                .' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
                [$table]) as $row) {
                $indexes[$row->name][] = $row->col;
            }

            return $indexes;
        }
        $indexes = [];
        foreach (DB::select("PRAGMA index_list('{$table}')") as $index) {
            $columns = [];
            foreach (DB::select("PRAGMA index_info('{$index->name}')") as $column) {
                $columns[$column->seqno] = $column->name;
            }
            ksort($columns);
            $indexes[$index->name] = array_values($columns);
        }

        return $indexes;
    }

    public function test_hot_path_composite_indexes_exist_with_intended_columns(): void
    {
        // 2026_12_10_000010_add_public_query_indexes
        $this->assertSame(['status', 'publish_at', 'expires_at', 'id'],
            $this->indexesOf('notices')['notices_visible_idx'] ?? null);
        $questions = $this->indexesOf('questions');
        $this->assertSame(['status', 'language', 'category'],
            $questions['questions_practice_idx'] ?? null);
        $this->assertSame(['status', 'licence_category', 'category'],
            $questions['questions_pool_idx'] ?? null);
        $this->assertSame(['model_type', 'model_id', 'collection_name'],
            $this->indexesOf('media')['media_collection_idx'] ?? null);

        // 2026_09_28_000014_index_school_lesson_queries
        $this->assertSame(['status', 'name'],
            $this->indexesOf('driving_schools')['schools_status_name_idx'] ?? null);
        $this->assertSame(['user_id', 'role', 'driving_school_id'],
            $this->indexesOf('school_memberships')['memberships_staff_lookup_idx'] ?? null);
        $lessons = $this->indexesOf('driving_lessons');
        $this->assertSame(['lesson_vehicle_id', 'cancelled', 'starts_at', 'ends_at'],
            $lessons['lessons_vehicle_schedule_idx'] ?? null);
        $this->assertSame(['cancelled', 'starts_at'],
            $lessons['lessons_availability_idx'] ?? null);
        $bookings = $this->indexesOf('lesson_bookings');
        $this->assertSame(['driving_lesson_id', 'status'],
            $bookings['bookings_lesson_status_idx'] ?? null);
        $this->assertSame(['learner_id', 'status', 'id'],
            $bookings['bookings_learner_status_idx'] ?? null);
    }

    public function test_library_search_ranks_exact_then_prefix_then_contains(): void
    {
        // testNumber is the camelCase column that folded to lowercase
        // unquoted on PostgreSQL; ranking must still hold (the SQL
        // quotes it through the grammar and casts before LOWER()).
        VisionTest::create(['testNumber' => 'x42x', 'image' => 'plate.png']);
        VisionTest::create(['testNumber' => '42x', 'image' => 'plate.png']);
        VisionTest::create(['testNumber' => '42', 'image' => 'plate.png']);
        VisionTest::create(['testNumber' => '7', 'image' => 'plate.png']);

        $groups = LibraryController::searchGroups('42');
        $this->assertArrayHasKey('vision-test', $groups);
        $this->assertSame(['42', '42x', 'x42x'],
            $groups['vision-test']['items']->pluck('testNumber')
                ->map(fn ($value) => (string) $value)->all());
    }

    public function test_primed_media_parents_make_url_generation_query_free(): void
    {
        $school = DrivingSchool::create(['name' => 'Prime Academy', 'status' => 'Approved']);
        foreach (['school-logo', 'school-gallery'] as $i => $collection) {
            Media::create([
                'model_type' => DrivingSchool::class, 'model_id' => $school->id,
                'uuid' => \Illuminate\Support\Str::uuid(), 'collection_name' => $collection,
                'name' => "img{$i}", 'file_name' => "img{$i}.jpg", 'mime_type' => 'image/jpeg',
                'disk' => 'public', 'conversions_disk' => 'public', 'size' => 1000,
                'manipulations' => [], 'custom_properties' => [],
                'generated_conversions' => [], 'responsive_images' => []]);
        }

        $fresh = DrivingSchool::with('media')->findOrFail($school->id);
        $this->assertFalse($fresh->media->first()->relationLoaded('model'));
        $fresh->primeMediaUrlParents();

        DB::enableQueryLog();
        foreach ($fresh->media as $media) {
            $this->assertSame($fresh->id, $media->model->id);
            $this->assertNotSame('', $media->getUrl());
        }
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame([], array_column($queries, 'query'),
            'Primed media URL generation queried: '.json_encode(array_column($queries, 'query')));
    }
}
