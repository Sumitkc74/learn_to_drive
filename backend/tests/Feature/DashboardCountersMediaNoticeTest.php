<?php
namespace Tests\Feature;

use App\Models\{AiUsageLog, LearnerPracticeAttempt, LearningContentImport, Notice, Question, User};
use App\Support\ReplaceMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage};
use Tests\TestCase;

class DashboardCountersMediaNoticeTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_premium_counts_access_not_only_role(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com', 'role' => 'PremiumUser', 'is_active' => true]);
        User::factory()->create(['name' => 'Bikash Thapa', 'email' => 'bikash.thapa@gmail.com', 'role' => 'User', 'is_active' => true, 'premium_until' => now()->addYears(100)]);
        User::factory()->create(['name' => 'Chitra Rai', 'email' => 'chitra.rai@gmail.com', 'role' => 'User', 'is_active' => true, 'premium_until' => now()->subDay()]);
        User::factory()->create(['name' => 'Deepak KC', 'email' => 'deepak.kc@gmail.com', 'role' => 'PremiumUser', 'is_active' => false]);

        $this->actingAs($admin)->get(route('adminDashboard'))
            ->assertOk()->assertViewHas('users', fn ($u) => $u['premium'] === 2);
        // The stat link lists the same users it counts.
        $this->actingAs($admin)->get(route('allUser', ['premium' => '1']))
            ->assertOk()->assertViewHas('users', fn ($u) => $u->total() === 2);
    }

    public function test_dashboard_ai_counters_distinguish_screenings_from_today_calls(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        LearningContentImport::create(['source_key' => 'old', 'source_name' => 'Official', 'source_url' => 'https://example.org', 'asset_url' => 'https://example.org/f.pdf', 'url_hash' => hash('sha256', 'old'), 'title' => 'Old', 'kind' => 'question-bank-document', 'fetched_at' => now()])->forceFill(['ai_status' => 'Failed'])->save();
        AiUsageLog::create(['day' => now('Asia/Kathmandu')->toDateString(), 'feature' => 'learner_chat', 'provider' => 'gemini', 'model' => 'test', 'status' => 'failed']);
        AiUsageLog::create(['day' => now('Asia/Kathmandu')->subDay()->toDateString(), 'feature' => 'learner_chat', 'provider' => 'gemini', 'model' => 'test', 'status' => 'failed']);

        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('importAlerts', fn ($a) => $a['failed_ai'] === 1 && $a['failed_ai_today'] === 1)
            ->assertSee('Failed AI screenings (all time, learning content and notices)')
            ->assertSee('Failed AI provider calls today');
    }

    public function test_replaced_question_image_retained_for_snapshot_owner_only(): void
    {
        Storage::fake('public'); Storage::fake('protected-media');
        $question = Question::create(['question' => 'Which sign? '.uniqid(), 'option1' => 'A', 'option2' => 'B',
            'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A', 'category' => 'General',
            'difficulty' => 'Easy', 'status' => 'Published']);
        $old = $question->addMedia(UploadedFile::fake()->createWithContent('old.png', 'old-bytes'))
            ->toMediaCollection('question-images');
        $owner = User::factory()->create(['is_active' => true]);
        $this->actingAs($owner)->post(route('learn.practice.start'), ['count' => 5])->assertRedirect();

        ReplaceMedia::inCollection($question, UploadedFile::fake()->createWithContent('new.png', 'new-bytes'), 'question-images');

        $this->assertSame('superseded-question-images', $old->refresh()->collection_name);
        $current = $question->getFirstMedia('question-images');
        $this->assertNotSame($old->id, $current->id);
        // Owner keeps snapshot access; others lose it even though the
        // question is still Published; current image stays public.
                $this->actingAs($owner)->get(route('media.published', $old))->assertOk();
        $question->update(['status' => 'Published']); // republished with new image
        $this->actingAs(User::factory()->create(['is_active' => true]))
            ->get(route('media.published', $old))->assertNotFound();
            }

    public function test_notice_data_fix_clears_only_future_scheduled(): void
    {
        $future = Notice::create(['title' => 'Future', 'description' => 'd', 'nepaliTitle' => 't', 'nepaliDescription' => 'd', 'status' => 'Published',
            'publish_at' => now()->addDay()]);
        $past = Notice::create(['title' => 'Past', 'description' => 'd', 'nepaliTitle' => 't', 'nepaliDescription' => 'd', 'status' => 'Published',
            'publish_at' => now()->subDay()]);
        DB::table('notices')->update(['notified_at' => now()]);

        $migration = require database_path('migrations/2026_12_06_000020_clear_future_notice_notified_at.php');
        $migration->up();

        $this->assertNull($future->refresh()->notified_at);
        $this->assertNotNull($past->refresh()->notified_at);
    }

    public function test_course_filter_bar_wraps_instead_of_squeezing(): void
    {
        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertStringContainsString('.filters{flex-wrap:wrap}', $css);
        $this->assertStringContainsString('.filters label{flex:1 1 160px;min-width:0}', $css);
    }
}
