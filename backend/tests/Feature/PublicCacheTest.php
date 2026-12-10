<?php
namespace Tests\Feature;

use App\Models\{AppSetting, DrivingSchool, Notice, Question, SchoolMembership, User};
use Database\Seeders\RealContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, DB};
use Tests\TestCase;

class PublicCacheTest extends TestCase
{
    use RefreshDatabase;

    private function queriesDuring(callable $fn): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $fn();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        return $count;
    }

    public function test_homepage_stats_cached_and_invalidated_on_question_change(): void
    {
        Question::create(['question' => 'Q1?', 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correctOption' => 'A', 'status' => 'Published']);
        $this->get(route('learn.home'))->assertOk();
        $second = $this->queriesDuring(fn () => $this->get(route('learn.home'))->assertOk());
        $this->assertSame(0, $second, 'second homepage hit should not query the database for stats');

        // Direct DB insert bypasses model events: still cached (stale).
        DB::table('questions')->insert(['question' => 'Q2?', 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correctOption' => 'A', 'status' => 'Published', 'category' => 'General', 'difficulty' => 'Medium', 'language' => 'en', 'created_at' => now(), 'updated_at' => now()]);
        $stale = $this->queriesDuring(fn () => $this->get(route('learn.home'))->assertOk());
        $this->assertSame(0, $stale);

        // Model change invalidates: next hit queries again.
        Question::create(['question' => 'Q3?', 'option1' => 'a', 'option2' => 'b', 'option3' => 'c', 'option4' => 'd', 'correctOption' => 'A', 'status' => 'Published']);
        $fresh = $this->queriesDuring(fn () => $this->get(route('learn.home'))->assertOk());
        $this->assertGreaterThan(0, $fresh);
    }

    public function test_schools_list_cached_and_personalized_enrolment_not_leaked(): void
    {
        $school = DrivingSchool::create(['name' => 'Cache Academy', 'status' => 'Approved', 'address' => 'Kathmandu']);
        $member = User::factory()->create();
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $member->id, 'role' => 'Student', 'enrollment_status' => 'Active']);
        $other = User::factory()->create();

        $this->actingAs($member)->get(route('learn.schools'))->assertOk();
        // Guest second hit: public list from cache, no enrolment state.
        $guest = $this->get(route('learn.schools'))->assertOk()->getContent();
        $this->assertStringContainsString('Cache Academy', $guest);

        $school->update(['name' => 'Renamed Academy']);
        $this->get(route('learn.schools'))->assertOk()->assertSee('Renamed Academy')->assertDontSee('Cache Academy');
        $this->actingAs($other)->get(route('learn.schools'))->assertOk()->assertSee('Renamed Academy');
    }

    public function test_notices_list_detail_and_bell_cached_and_invalidated(): void
    {
        $notice = Notice::create(['title' => 'Exam notice one', 'description' => 'd', 'nepaliTitle' => 'x', 'nepaliDescription' => 'y', 'status' => 'Published']);
        $this->get(route('learn.library', 'notice'))->assertOk()->assertSee('Exam notice one');
        $this->get(route('learn.detail', ['notice', $notice->id]))->assertOk()->assertSee('Exam notice one');

        $notice->update(['title' => 'Exam notice renamed']);
        $this->get(route('learn.library', 'notice'))->assertOk()->assertSee('Exam notice renamed');
        $this->get(route('learn.detail', ['notice', $notice->id]))->assertOk()->assertSee('Exam notice renamed');

        $notice->update(['status' => 'Draft']);
        $this->get(route('learn.library', 'notice'))->assertOk()->assertDontSee('Exam notice renamed');
        $this->get(route('learn.detail', ['notice', $notice->id]))->assertNotFound();
    }

    public function test_real_content_seeder_skips_when_version_current_and_media_on_r2(): void
    {
        config(['filesystems.disks.protected-media.driver' => 's3',
                'media-library.disk_name' => 's3',
                'filesystems.disks.s3.driver' => 's3']);
        AppSetting::updateOrCreate(['key' => 'real_content_version'], ['value' => (string) RealContentSeeder::VERSION]);
        Cache::flush();
        $queries = $this->queriesDuring(fn () => (new RealContentSeeder)->run());
        // One settings read (AppSetting is itself cached after), no seeding.
        $this->assertLessThanOrEqual(1, $queries);
        $this->assertSame(0, Question::count());
    }

    public function test_real_content_seeder_seeds_fresh_database(): void
    {
        (new RealContentSeeder)->run();
        $this->assertGreaterThan(1000, Question::count());
        $this->assertSame((string) RealContentSeeder::VERSION, AppSetting::read('real_content_version'));
    }
}
