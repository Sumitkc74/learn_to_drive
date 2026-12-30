<?php

namespace Tests\Feature;

use App\Models\{DrivingSchool, LessonVehicle, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The schools page took ~4.6s to first byte in production despite
// the public cache: the cache store was the remote database, so
// every cached read was a round-trip, and guest course counts were
// one uncached nested query. These tests pin the local behaviour:
// a warm guest load runs almost no queries, and the skeleton
// loading assets ship with the page.
class SchoolsPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_warm_guest_schools_page_runs_almost_no_queries(): void
    {
        DrivingSchool::create(['name' => 'Alpha Academy', 'status' => 'Approved', 'address' => 'Kathmandu']);
        DrivingSchool::create(['name' => 'Beta Academy', 'status' => 'Approved', 'address' => 'Pokhara']);

        // First load fills the public cache (list, staff, guest
        // course counts, notice bell).
        $this->get(route('learn.schools'))->assertOk();

        DB::enableQueryLog();
        $this->get(route('learn.schools'))->assertOk()->assertSee('Alpha Academy');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Session/auth housekeeping may query, but the directory
        // data itself must come from cache: no school, lesson,
        // booking, waitlist or media queries on a warm load.
        $dataQueries = array_filter($queries, fn ($q) => preg_match(
            '/driving_schools|driving_lessons|lesson_bookings|lesson_waitlist|lesson_vehicles|school_memberships|from .?media.?/i',
            $q['query']));
        $this->assertSame([], array_values($dataQueries),
            'Warm schools page queried directory data: '.json_encode(array_column($dataQueries, 'query')));
    }

    // Production cache is serialized (file store), unlike the array
    // store in tests: unserialized media lost its parent relation and
    // every logo/gallery URL lazy-loaded its school — 28 queries on
    // every warm schools page (~3.5s against the remote database).
    public function test_warm_schools_page_with_media_runs_no_queries_under_serialized_cache(): void
    {
        config(['cache.default' => 'database',
            'cache.stores.file.path' => storage_path('framework/cache/profile-test')]);
        \Illuminate\Support\Facades\Cache::store('file')->clear();

        for ($i = 1; $i <= 3; $i++) {
            $school = DrivingSchool::create(['name' => "School $i", 'status' => 'Approved']);
            foreach (['school-logo', 'school-gallery', 'school-gallery'] as $j => $collection) {
                \Spatie\MediaLibrary\MediaCollections\Models\Media::create([
                    'model_type' => DrivingSchool::class, 'model_id' => $school->id,
                    'uuid' => \Illuminate\Support\Str::uuid(), 'collection_name' => $collection,
                    'name' => "img$j", 'file_name' => "img$j.jpg", 'mime_type' => 'image/jpeg',
                    'disk' => 'public', 'conversions_disk' => 'public', 'size' => 1000,
                    'manipulations' => [], 'custom_properties' => [],
                    'generated_conversions' => [], 'responsive_images' => []]);
            }
        }

        $this->get(route('learn.schools'))->assertOk();
        DB::enableQueryLog();
        $this->get(route('learn.schools'))->assertOk()->assertSee('School 1');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame([], array_column($queries, 'query'),
            'Warm schools page queried: '.json_encode(array_column($queries, 'query')));
    }

    // Detail page stayed ~2.6s after the schools fix: guests paid
    // the full slot computation (busy intervals, holds, swap-expiry
    // UPDATE) although slots render only in the signed-in booking
    // form. Warm guest detail must now run zero queries under the
    // serialized production cache; signed-in keeps live slots but
    // without the expiry write or duplicate membership/swap queries.
    public function test_warm_school_detail_guest_runs_no_queries_and_signed_in_stays_lean(): void
    {
        config(['cache.default' => 'database',
            'cache.stores.file.path' => storage_path('framework/cache/profile-test')]);
        \Illuminate\Support\Facades\Cache::store('file')->clear();

        $school = DrivingSchool::create(['name' => 'Nepal Driving Center',
            'address' => 'Chabahil', 'status' => 'Approved', 'class_seats' => 2]);
        $this->makePartner($school);
        foreach (['Sita Tamang', 'Ram Bahadur'] as $i => $name) {
            $instructor = User::factory()->create(['name' => $name, 'is_active' => true]);
            SchoolMembership::create(['driving_school_id' => $school->id,
                'user_id' => $instructor->id, 'role' => 'Instructor']);
            LessonVehicle::create(['driving_school_id' => $school->id,
                'instructor_id' => $instructor->id, 'name' => "Car $i",
                'registration' => "Ba $i", 'transmission' => 'Manual']);
        }
        foreach (['school-logo', 'school-gallery', 'school-gallery', 'school-gallery'] as $j => $collection) {
            \Spatie\MediaLibrary\MediaCollections\Models\Media::create([
                'model_type' => DrivingSchool::class, 'model_id' => $school->id,
                'uuid' => \Illuminate\Support\Str::uuid(), 'collection_name' => $collection,
                'name' => "img$j", 'file_name' => "img$j.jpg", 'mime_type' => 'image/jpeg',
                'disk' => 'public', 'conversions_disk' => 'public', 'size' => 1000,
                'manipulations' => [], 'custom_properties' => [],
                'generated_conversions' => [], 'responsive_images' => []]);
        }
        $learner = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id,
            'user_id' => $learner->id, 'role' => 'Student']);
        $url = '/learn/schools/'.$school->id;

        $this->get($url)->assertOk(); // warm detail + bell + counts
        DB::flushQueryLog(); DB::enableQueryLog();
        $this->get($url)->assertOk()->assertSee('Nepal Driving Center')
            ->assertSee('Sign in to book a package');
        $guestQueries = DB::getQueryLog(); DB::disableQueryLog();
        $this->assertSame([], array_column($guestQueries, 'query'),
            'Warm guest detail queried: '.json_encode(array_column($guestQueries, 'query')));

        $this->actingAs($learner)->get($url)->assertOk(); // warm + expiry throttle
        DB::flushQueryLog(); DB::enableQueryLog();
        $this->actingAs($learner)->get($url)->assertOk()->assertSee('Book package');
        $queries = array_column(DB::getQueryLog(), 'query'); DB::disableQueryLog();
        $this->assertSame([], array_values(array_filter($queries,
            fn ($q) => str_starts_with($q, 'update'))),
            'Signed-in detail wrote: '.json_encode($queries));
        $this->assertLessThan(16, count($queries),
            'Signed-in detail ran '.count($queries).' queries: '.json_encode($queries));
    }

    public function test_skeleton_loading_assets_ship_with_learner_pages(): void
    {
        DrivingSchool::create(['name' => 'Alpha Academy', 'status' => 'Approved']);
        $content = $this->get(route('learn.schools'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/learner-skeleton\.js\?v=\d+/', $content);

        $js = file_get_contents(public_path('js/learner-skeleton.js'));
        $this->assertStringContainsString('/learn/schools', $js);
        $this->assertStringContainsString('pageshow', $js);

        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertStringContainsString('.skeleton-card', $css);
        $this->assertStringContainsString('prefers-reduced-motion', $css);
    }
}
