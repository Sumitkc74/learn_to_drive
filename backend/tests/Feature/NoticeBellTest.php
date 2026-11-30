<?php
namespace Tests\Feature;

use App\Models\{GovernmentNoticeImport, Notice, NoticeRead, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NoticeBellTest extends TestCase
{
    use RefreshDatabase;

    private function notice(array $overrides = []): Notice
    {
        return Notice::create(array_merge([
            'title' => 'Exam schedule update',
            'description' => 'The written exam schedule has changed for next month.',
            'nepaliTitle' => 'परीक्षा सूचना',
            'nepaliDescription' => 'विवरण',
            'status' => 'Published',
        ], $overrides));
    }

    private function import(): GovernmentNoticeImport
    {
        return GovernmentNoticeImport::create(['source_name' => 'Official', 'source_domain' => 'dotm.gov.np', 'source_url' => 'https://dotm.gov.np/notice', 'title' => 'Notice', 'content_hash' => hash('sha256', 'notice-' . uniqid()), 'status' => 'Pending', 'fetched_at' => now()]);
    }

    private function learner(): User
    {
        return User::factory()->create(['is_active' => true]);
    }

    private function notify(int $userId, string $message, array $over = []): int
    {
        return DB::table('school_notifications')->insertGetId(array_merge([
            'user_id' => $userId, 'message' => $message, 'kind' => 'notice',
            'link' => null, 'read_at' => null,
            'created_at' => now(), 'updated_at' => now(),
        ], $over));
    }

    public function test_bell_shows_unread_badge_for_signed_in_user(): void
    {
        $user = $this->learner();
        $this->notify($user->id, 'Your driving lesson is booked. View My driving bookings.');
        $this->actingAs($user)->get(route('learn.account'))->assertOk()
            ->assertSee('notice-badge')
            ->assertSee('Your driving lesson is booked. View My driving bookings.');
    }

    public function test_dropdown_lists_latest_five_notifications_unread_first(): void
    {
        $user = $this->learner();
        $this->notify($user->id, 'Old read', ['read_at' => now()->subDays(2), 'created_at' => now()->subDays(2)]);
        $this->notify($user->id, 'New read', ['read_at' => now()->subHour(), 'created_at' => now()->subHour()]);
        $this->notify($user->id, 'Old unread', ['created_at' => now()->subDays(3)]);
        $this->actingAs($user)->get(route('learn.account'))->assertOk()
            ->assertSeeInOrder(['Old unread', 'New read', 'Old read']);
        for ($i = 1; $i <= 6; $i++) $this->notify($user->id, 'Extra ' . $i);
        $this->actingAs($user)->get(route('learn.account'))->assertOk()
            ->assertSee('Extra 6')->assertSee('Extra 2')->assertDontSee('Extra 1');
    }

    public function test_opening_a_notification_marks_it_read_and_badge_drops(): void
    {
        $user = $this->learner();
        $id = $this->notify($user->id, 'Premium access is active.', ['link' => route('learn.premium')]);
        $this->actingAs($user)->get(route('learn.notifications.open', $id))->assertRedirect(route('learn.premium'));
        $this->assertNotNull(DB::table('school_notifications')->find($id)->read_at);
        $this->actingAs($user)->get(route('learn.account'))->assertOk()->assertDontSee('notice-badge');
    }

    public function test_mark_all_as_read_clears_badge_without_a_banner(): void
    {
        $user = $this->learner();
        $this->notify($user->id, 'First notice');
        $this->notify($user->id, 'Second notice');
        $this->actingAs($user)->post(route('learn.notifications.read-all'))
            ->assertRedirect()->assertSessionMissing('success');
        $this->assertSame(0, DB::table('school_notifications')->where('user_id', $user->id)->whereNull('read_at')->count());
        $this->actingAs($user)->get(route('learn.account'))->assertOk()->assertDontSee('notice-badge');
    }

    public function test_guest_sees_relevant_notices_without_badge(): void
    {
        $this->notice();
        $this->notice(['title' => 'Office hours update', 'description' => 'The office opens at 10am on Sundays.', 'nepaliTitle' => 'कार्यालय समय', 'nepaliDescription' => 'विवरण', 'government_notice_import_id' => $this->import()->id]);
        $this->get(route('learn.home'))->assertOk()
            ->assertSee('notice-bell')->assertSee('Exam schedule update')
            ->assertDontSee('Office hours update')->assertDontSee('notice-badge');
    }

    public function test_read_state_is_per_user(): void
    {
        $first = $this->learner();
        $second = $this->learner();
        $firstId = $this->notify($first->id, 'Your lesson is booked.');
        $this->notify($second->id, 'Your lesson is booked.');
        $this->actingAs($first)->get(route('learn.notifications.open', $firstId))->assertRedirect();
        $this->actingAs($second)->get(route('learn.account'))->assertOk()->assertSee('notice-badge');
        $this->actingAs($first)->get(route('learn.account'))->assertOk()->assertDontSee('notice-badge');
    }

    public function test_draft_and_expired_notices_are_not_in_the_guest_bell(): void
    {
        $this->notice(['title' => 'Draft notice', 'status' => 'Draft']);
        $this->notice(['title' => 'Expired notice', 'expires_at' => now()->subDay()]);
        $this->get(route('learn.home'))->assertOk()
            ->assertDontSee('Draft notice')->assertDontSee('Expired notice')
            ->assertSee('No notices yet.');
    }

    public function test_mark_all_as_read_requires_sign_in(): void
    {
        $this->post(route('learn.notifications.read-all'))->assertRedirect(route('learn.login'));
    }

    public function test_signed_in_bell_does_not_show_plain_notices(): void
    {
        $this->notice(['title' => 'Office hours update', 'description' => 'The office opens at 10am on Sundays.', 'nepaliTitle' => 'कार्यालय समय', 'nepaliDescription' => 'विवरण', 'government_notice_import_id' => $this->import()->id]);
        $this->actingAs($this->learner())->get(route('learn.account'))->assertOk()
            ->assertSee('No notifications yet.')->assertDontSee('Office hours update');
    }

    public function test_opening_a_notice_still_marks_it_read(): void
    {
        $notice = $this->notice();
        $user = $this->learner();
        $this->actingAs($user)->get(route('learn.detail', ['notice', $notice->id]))->assertOk();
        $this->assertDatabaseHas('notice_reads', ['user_id' => $user->id, 'notice_id' => $notice->id]);
    }

    public function test_notifications_index_lists_the_feed(): void
    {
        $user = $this->learner();
        $this->notify($user->id, 'First feed item');
        $this->notify($user->id, 'Second feed item');
        $this->actingAs($user)->get(route('learn.notifications'))->assertOk()
            ->assertSee('First feed item')->assertSee('Second feed item');
    }
}
