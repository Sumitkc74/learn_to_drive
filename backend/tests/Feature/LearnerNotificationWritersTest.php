<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Models\{GovernmentNoticeImport, Notice, PremiumPayment, SupportTicket, User};
use App\Services\PremiumGateway;
class LearnerNotificationWritersTest extends TestCase {
    use RefreshDatabase;
    private function import(): GovernmentNoticeImport {
        return GovernmentNoticeImport::create(['source_name' => 'Official', 'source_domain' => 'dotm.gov.np', 'source_url' => 'https://dotm.gov.np/notice', 'title' => 'Notice', 'content_hash' => hash('sha256', 'notice-' . uniqid()), 'status' => 'Pending', 'fetched_at' => now()]);
    }
    private function learner(array $over = []): User {
        return User::factory()->create(array_merge(['is_active' => true], $over));
    }
    private function pending(User $user, string $ref = 'TXN-1'): PremiumPayment {
        return PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'gateway' => 'manual', 'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'provider_id' => $ref, 'manual_method' => 'esewa', 'manual_sender' => '9800000001']);
    }
    private function rows(int $userId): array {
        return DB::table('school_notifications')->where('user_id', $userId)->get()->all();
    }
    public function test_premium_grant_notifies_the_learner(): void {
        config(['payments.lifetime' => true]);
        $user = $this->learner(); $p = $this->pending($user);
        (new PremiumGateway)->grantManual($p, 'TXN-1');
        $this->assertSame('Paid', $p->fresh()->status);
        $rows = $this->rows($user->id);
        $this->assertCount(1, $rows);
        $this->assertSame('premium', $rows[0]->kind);
        $this->assertSame('Premium access is active. Your study chatbot and revision modules are unlocked.', $rows[0]->message);
        $this->assertSame(route('learn.premium'), $rows[0]->link);
    }
    public function test_manual_reject_notifies_the_learner_with_the_reason(): void {
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $user = $this->learner(); $p = $this->pending($user);
        $this->actingAs($admin)->post(route('admin.payments.manual-reject', $p), ['reason' => 'Reference not found.'])->assertRedirect();
        $rows = $this->rows($user->id);
        $this->assertCount(1, $rows);
        $this->assertSame('payment', $rows[0]->kind);
        $this->assertStringContainsString('Your manual payment was rejected.', $rows[0]->message);
        $this->assertStringContainsString('Reference not found.', $rows[0]->message);
        $this->assertSame(route('learn.payments'), $rows[0]->link);
    }
    public function test_admin_ticket_reply_notifies_the_owner(): void {
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $user = $this->learner();
        $ticket = SupportTicket::create(['user_id' => $user->id, 'type' => 'Question', 'subject' => 'How do I upgrade?', 'status' => 'New', 'message' => 'Please help.']);
        $this->actingAs($admin)->post(route('support.update', $ticket), ['status' => 'In Progress', 'message' => 'We are looking into it.'])->assertRedirect();
        $rows = $this->rows($user->id);
        $this->assertCount(1, $rows);
        $this->assertSame('ticket', $rows[0]->kind);
        $this->assertSame('The admin team replied to your support request.', $rows[0]->message);
        $this->assertSame(route('learn.support.show', $ticket), $rows[0]->link);
    }
    public function test_admin_status_only_change_sends_nothing(): void {
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $user = $this->learner();
        $ticket = SupportTicket::create(['user_id' => $user->id, 'type' => 'Question', 'subject' => 'How do I upgrade?', 'status' => 'New', 'message' => 'Please help.']);
        $this->actingAs($admin)->post(route('support.update', $ticket), ['status' => 'In Progress'])->assertRedirect();
        $this->assertCount(0, $this->rows($user->id));
    }
    public function test_publishing_an_exam_notice_notifies_learners(): void {
        $first = $this->learner(); $second = $this->learner();
        $notice = Notice::create(['title' => 'Written exam dates announced', 'description' => 'The exam schedule is out.', 'nepaliTitle' => 'परीक्षा सूचना', 'nepaliDescription' => 'विवरण', 'status' => 'Draft', 'government_notice_import_id' => $this->import()->id]);
        $notice->update(['status' => 'Published']);
        $this->assertCount(1, $this->rows($first->id));
        $this->assertCount(1, $this->rows($second->id));
        $row = $this->rows($first->id)[0];
        $this->assertSame('notice', $row->kind);
        $this->assertSame('Written exam dates announced', $row->message);
        $this->assertSame(route('learn.detail', ['notice', $notice->id]), $row->link);
    }
    public function test_publishing_a_plain_notice_notifies_nobody(): void {
        $this->learner();
        $notice = Notice::create(['title' => 'Office hours update', 'description' => 'The office opens at 10am on Sundays.', 'nepaliTitle' => 'कार्यालय समय', 'nepaliDescription' => 'विवरण', 'status' => 'Draft', 'government_notice_import_id' => $this->import()->id]);
        $notice->update(['status' => 'Published']);
        $this->assertSame(0, DB::table('school_notifications')->count());
    }
    public function test_publishing_an_announcement_notifies_learners(): void {
        $user = $this->learner();
        $notice = Notice::create(['title' => 'New revision modules are live', 'description' => 'Try the new practice sets.', 'nepaliTitle' => 'नयाँ मोड्युल', 'nepaliDescription' => 'विवरण', 'status' => 'Draft']);
        $notice->update(['status' => 'Published']);
        $this->assertCount(1, $this->rows($user->id));
    }
    public function test_republishing_an_archived_notice_renotifies(): void {
        $user = $this->learner();
        $notice = Notice::create(['title' => 'Written exam dates announced', 'description' => 'The exam schedule is out.', 'nepaliTitle' => 'परीक्षा सूचना', 'nepaliDescription' => 'विवरण', 'status' => 'Draft', 'government_notice_import_id' => $this->import()->id]);
        $notice->update(['status' => 'Published']);
        $this->assertCount(1, $this->rows($user->id));
        $notice->update(['status' => 'Archived']);
        $notice->update(['status' => 'Published']);
        // Republishing is a material change: learners are re-notified.
        $this->assertCount(2, $this->rows($user->id));
    }
    public function test_notice_fan_out_skips_admins_and_inactive_users(): void {
        $learner = $this->learner();
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $inactive = $this->learner(['is_active' => false]);
        $notice = Notice::create(['title' => 'Written exam dates announced', 'description' => 'The exam schedule is out.', 'nepaliTitle' => 'परीक्षा सूचना', 'nepaliDescription' => 'विवरण', 'status' => 'Draft', 'government_notice_import_id' => $this->import()->id]);
        $notice->update(['status' => 'Published']);
        $this->assertCount(1, $this->rows($learner->id));
        $this->assertCount(0, $this->rows($admin->id));
        $this->assertCount(0, $this->rows($inactive->id));
    }
}
