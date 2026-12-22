<?php

namespace Tests\Feature;

use App\Models\DrivingSchool;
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
