<?php
namespace Tests\Feature;
use App\Models\{LearnerPracticeAttempt, Notice, Tutorial, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class LearnerFeedbackBatchTest extends TestCase {
    use RefreshDatabase;
    private function notice(string $title, $publishAt = null): Notice {
        return Notice::create(['title' => $title, 'description' => 'Details for ' . $title, 'nepaliTitle' => 'सूचना', 'nepaliDescription' => 'विवरण', 'status' => 'Published', 'publish_at' => $publishAt ?? now()]);
    }
    public function test_notices_list_shows_25_rows_per_page(): void {
        for ($i = 1; $i <= 26; $i++) $this->notice('Notice ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT));
        $this->get('/learn/library/notice')->assertOk()
            ->assertSee('notice-list-row')->assertDontSee('class="card"', false)
            ->assertSee('Notice 26')->assertSee('Notice 02')->assertDontSee('Notice 01');
        $this->get('/learn/library/notice?page=2')->assertOk()->assertSee('Notice 01');
    }
    public function test_notices_list_groups_by_publish_date(): void {
        $this->notice('Today notice', now());
        $this->notice('Older notice', now()->subDays(3));
        $content = $this->get('/learn/library/notice')->assertOk()->getContent();
        $this->assertSame(1, substr_count($content, '<h2 class="notice-date-group">Announcement published · ' . now()->timezone('Asia/Kathmandu')->format('d M Y')));
        $this->assertSame(1, substr_count($content, '<h2 class="notice-date-group">Announcement published · ' . now()->subDays(3)->timezone('Asia/Kathmandu')->format('d M Y')));
    }
    public function test_other_library_types_still_use_cards_and_12_per_page(): void {
        for ($i = 1; $i <= 13; $i++) Tutorial::create(['title' => 'Tutorial ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'description' => 'Learn', 'videoLink' => 'https://example.test/' . $i]);
        $this->get('/learn/library/tutorial')->assertOk()
            ->assertSee('<div class="grid" id="library-results">', false)->assertSee('Tutorial 13')->assertSee('Tutorial 02')->assertDontSee('Tutorial 01');
    }
    public function test_practice_history_shows_big_score_and_progress_bar(): void {
        $user = User::factory()->create(['is_active' => true]);
        LearnerPracticeAttempt::create(['user_id' => $user->id, 'questions' => [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4], ['id' => 5]], 'score' => 2, 'completed_at' => now(), 'expires_at' => now()]);
        $this->actingAs($user)->get(route('learn.account'))->assertOk()
            ->assertSee('practice-history-row')
            ->assertSee('2 / 5 correct')
            ->assertSee('width:40%')
            ->assertSee('View results →');
    }
}
