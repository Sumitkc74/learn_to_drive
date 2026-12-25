<?php

namespace Tests\Feature;

use App\Models\DrivingSchool;
use App\Models\GovernmentNoticeImport;
use App\Models\Notice;
use App\Models\Question;
use App\Services\DotmNoticeImporter;
use Database\Seeders\DemoScenarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegionalOfflineNoticeDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_regional_schools_seeded_once_with_practice_courses(): void
    {
        config(['demo.scenarios_enabled' => true, 'demo.scenarios_password' => null]);
        // School logo conversions are queued image jobs; they are not
        // what this test checks (and need JPEG support in GD).
        \Illuminate\Support\Facades\Queue::fake();
        $this->seed(DemoScenarioSeeder::class);
        $this->seed(DemoScenarioSeeder::class);

        foreach (['Pokhara', 'Biratnagar', 'Bharatpur', 'Butwal', 'Dharan', 'Nepalgunj', 'Hetauda', 'Janakpur', 'Birgunj', 'Dhangadhi', 'Itahari', 'Damak', 'Surkhet', 'Dang', 'Banepa', 'Lalitpur', 'Bhaktapur', 'Palpa', 'Baglung', 'Birtamod'] as $city) {
            $this->assertTrue(
                DrivingSchool::where('status', 'Approved')->where('address', 'like', '%'.$city.'%')->exists(),
                "No approved school in {$city}");
        }
        $pokhara = DrivingSchool::where('name', 'ABC Driving and Pre-Test Center')->sole();
        $this->assertSame('9846040789', $pokhara->phone);
        $this->assertSame('practice', $pokhara->booking_mode);
        $this->assertSame(1, DrivingSchool::where('name', 'ABC Driving and Pre-Test Center')->count());
        // Source provenance from the seeder's recorded per-row
        // comments, checked Dec 23 2026: all 22 regional schools
        // carry source_name + that date, none carries a source_url
        // (no full URL was recorded), and non-regional schools get
        // neither.
        $this->assertSame('Public listing, Mahendra Pul Rd, Pokhara', $pokhara->source_name);
        $this->assertSame('2026-12-23', $pokhara->last_verified_at->format('Y-m-d'));
        $this->assertNull($pokhara->source_url);
        $this->assertSame(22, DrivingSchool::whereNotNull('source_name')->count());
        $this->assertSame(22, DrivingSchool::whereDate('last_verified_at', '2026-12-23')->count());
        $this->assertSame(0, DrivingSchool::whereNotNull('source_url')->count());
        $chitwan = DrivingSchool::where('name', 'New Chitwan Driving Center')->sole();
        $this->assertSame('newchitwandriving.com.np / public listing, Bharatpur Height', $chitwan->source_name);
        $this->assertNull(DrivingSchool::where('name', 'Kathmandu Driving Academy')->sole()->source_name);

        // Practice course exists for the regional school too.
        $this->assertTrue(\App\Models\LessonVehicle::where('driving_school_id', $pokhara->id)
            ->whereHas('lessons', fn ($q) => $q->where('scenario_key', 'practice-course'))->exists());
    }

    public function test_regional_school_source_fills_blanks_without_overwriting_admin_values(): void
    {
        config(['demo.scenarios_enabled' => true, 'demo.scenarios_password' => null]);
        \Illuminate\Support\Facades\Queue::fake();
        // A school already live from before source fields existed,
        // and one an admin has since sourced themselves.
        DrivingSchool::create(['name' => 'Dahal Driving School', 'status' => 'Approved', 'address' => 'Bagar, Pokhara']);
        DrivingSchool::create(['name' => 'ABC Driving and Pre-Test Center', 'status' => 'Approved',
            'address' => 'Mahendra Pul Road, Pokhara', 'source_name' => 'Admin checked listing',
            'source_url' => 'https://example.test/listing', 'last_verified_at' => '2026-12-24']);

        $this->seed(DemoScenarioSeeder::class);

        $dahal = DrivingSchool::where('name', 'Dahal Driving School')->sole();
        $this->assertSame('School Facebook page, Bagar, Pokhara-1', $dahal->source_name);
        $this->assertSame('2026-12-23', $dahal->last_verified_at->format('Y-m-d'));
        $abc = DrivingSchool::where('name', 'ABC Driving and Pre-Test Center')->sole();
        $this->assertSame('Admin checked listing', $abc->source_name);
        $this->assertSame('https://example.test/listing', $abc->source_url);
        $this->assertSame('2026-12-24', $abc->last_verified_at->format('Y-m-d'));
    }

    public function test_original_kathmandu_schools_get_verified_source_without_overwriting_admin_values(): void
    {
        config(['demo.scenarios_enabled' => true, 'demo.scenarios_password' => null]);
        \Illuminate\Support\Facades\Queue::fake();
        $names = ['Bagmati Driving Center', 'Nepal Driving Center', 'Budhathoki Driving School',
            'Himalayan Motor Driving School', 'Kantipur Driving Centre', 'Manandhar Driving Center',
            'Valley Top Motor Driving Centre'];
        foreach ($names as $name) {
            DrivingSchool::create(['name' => $name, 'status' => 'Approved']);
        }
        // Admin-sourced school keeps its own values.
        DrivingSchool::where('name', 'Kantipur Driving Centre')->sole()->forceFill([
            'source_name' => 'Admin checked listing', 'source_url' => 'https://example.test/kantipur',
            'last_verified_at' => '2026-12-24'])->save();

        $this->seed(DemoScenarioSeeder::class);
        $this->seed(DemoScenarioSeeder::class);

        foreach ($names as $name) {
            $school = DrivingSchool::where('name', $name)->sole();
            $this->assertNotEmpty($school->source_name, $name);
            $this->assertNotEmpty($school->source_url, $name);
            $this->assertNotEmpty($school->address, $name);
            $this->assertNotEmpty($school->phone, $name);
        }
        $nepal = DrivingSchool::where('name', 'Nepal Driving Center')->sole();
        $this->assertSame('https://babal.review/entity/nepal-driving-center', $nepal->source_url);
        $this->assertSame('2026-12-25', $nepal->last_verified_at->format('Y-m-d'));
        $kantipur = DrivingSchool::where('name', 'Kantipur Driving Centre')->sole();
        $this->assertSame('Admin checked listing', $kantipur->source_name);
        $this->assertSame('2026-12-24', $kantipur->last_verified_at->format('Y-m-d'));
        $this->assertSame(6, DrivingSchool::whereDate('last_verified_at', '2026-12-25')->count());
    }

    public function test_offline_pack_downloads_public_content_only(): void
    {
        Question::create(['question' => 'What does a red light mean?', 'option1' => 'Stop',
            'option2' => 'Go', 'option3' => 'Wait', 'option4' => 'Turn', 'correctOption' => 'A',
            'category' => 'Traffic Signals', 'difficulty' => 'Easy', 'status' => 'Published']);
        Question::create(['question' => 'Draft secret question?', 'option1' => 'A',
            'option2' => 'B', 'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A',
            'category' => 'Traffic Signals', 'difficulty' => 'Easy', 'status' => 'Draft']);

        $json = $this->get(route('learn.offline-pack.json'))->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="learn-to-drive-offline-pack.json"');
        $json->assertJsonPath('questions.0.question', 'What does a red light mean?');
        $this->assertStringNotContainsString('Draft secret', $json->getContent());

        $this->get(route('learn.offline-pack'))->assertOk()
            ->assertSee('What does a red light mean?', false)
            ->assertDontSee('Draft secret', false);
        $this->get(route('learn.library.home'))->assertOk()->assertSee('Download the offline study pack');
    }

    public function test_notice_import_captures_original_publication_date(): void
    {
        $importer = app(DotmNoticeImporter::class);
        // Gregorian, Nepali BS (Devanagari digits), and no-date cases.
        $this->assertSame('2026-12-08', $importer->parseSourceDate('Published 2026-12-08')?->timezone('Asia/Kathmandu')->format('Y-m-d'));
        $this->assertSame('2025-12-23', $importer->parseSourceDate('मिति: २०८२-०९-०८')?->timezone('Asia/Kathmandu')->format('Y-m-d'));
        $this->assertNull($importer->parseSourceDate('No date here'));

        $html = '<ul><li><span>2082-09-08</span> <a href="/notice/1">चालक अनुमतिपत्र सम्बन्धी सूचना</a></li></ul>';
        $links = $importer->extractLinks($html, 'https://dotm.gov.np/');
        $this->assertCount(1, $links);
        $this->assertSame('2025-12-23', $links[0]['published_at']?->timezone('Asia/Kathmandu')->format('Y-m-d'));
    }

    public function test_approved_import_carries_original_date_into_notice(): void
    {
        $import = GovernmentNoticeImport::create([
            'source_name' => 'Department of Transport Management, Nepal',
            'source_url' => 'https://dotm.gov.np/notice/1', 'source_domain' => 'dotm.gov.np',
            'title' => 'चालक अनुमतिपत्र सूचना', 'content_hash' => hash('sha256', 'x'),
            'status' => 'Pending', 'fetched_at' => now(),
            'source_published_at' => now()->subDays(30),
        ]);
        $notice = Notice::create(['title' => $import->title, 'description' => 'd',
            'nepaliTitle' => $import->title, 'nepaliDescription' => 'd', 'status' => 'Draft',
            'government_notice_import_id' => $import->id, 'publish_at' => $import->source_published_at]);
        $this->assertTrue($notice->publish_at->isSameDay(now()->subDays(30)));
    }

    public function test_offline_progress_sync_is_per_user(): void
    {
        $user = \App\Models\User::factory()->create();
        $other = \App\Models\User::factory()->create();
        $this->actingAs($user)->postJson(route('learn.offline-progress.save'),
            ['progress' => ['answered' => [1 => 'A']]])->assertOk()->assertJson(['saved' => true]);
        $this->actingAs($user)->getJson(route('learn.offline-progress.show'))
            ->assertOk()->assertJsonPath('progress.answered.1', 'A');
        $this->actingAs($other)->getJson(route('learn.offline-progress.show'))
            ->assertOk()->assertJsonPath('progress', null);
    }
}
