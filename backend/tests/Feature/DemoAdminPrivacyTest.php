<?php

namespace Tests\Feature;

use App\Models\{AiUsageLog, AuditLog, ContentReviewEvent, DrivingLesson, DrivingSchool, LearningContentImport, LessonBooking, LessonVehicle, PremiumChatTurn, PremiumPayment, Question, SchoolLessonPayment, SchoolLessonPaymentAttempt, SchoolMembership, SupportTicket, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Demo admin privacy: the read side of DemoReadOnly. Dashboard,
 * search and the users list are scoped to the visitor's demo copy
 * (this fixture's legacy demo admin has no session, so its copy is
 * itself only); the remaining lists show real records with names,
 * emails, phones, chat messages and audit identities masked before
 * rendering. Write controls are hidden and a read-only banner is
 * persistent. A real admin still sees everything.
 */
class DemoAdminPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $real;
    private User $actor;
    private User $demoAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->real = User::factory()->create([
            'name' => 'Asha Secretname', 'email' => 'asha.secret@example.org',
            'phoneNumber' => '9812345678', 'is_active' => true,
        ]);
        $this->actor = User::factory()->create([
            'name' => 'Owner Secretname', 'email' => 'owner.secret@example.org', 'role' => 'Admin',
        ]);
        $this->demoAdmin = User::factory()->create([
            'name' => 'Demo Admin', 'email' => 'demo-admin@demo.learntodrive.invalid',
            'role' => 'Admin', 'is_demo' => true, 'is_active' => true,
        ]);
    }

    private function assertNoRealPii($response): void
    {
        $response->assertDontSee('Asha Secretname')
            ->assertDontSee('asha.secret@example.org')
            ->assertDontSee('9812345678')
            ->assertDontSee('Owner Secretname')
            ->assertDontSee('owner.secret@example.org');
    }

    public function test_users_list_and_detail_are_scoped_to_visitor_copy_with_banner_and_no_write_controls(): void
    {
        $this->actingAs($this->demoAdmin)->get(route('allUser'))->assertOk()
            ->assertSee('Demo admin')
            ->assertSee('Dashboard, search and users show your own demo copy')
            ->assertSee('ltd-demo-readonly', false)
            ->assertViewHas('users', fn ($users) => $users->total() === 1
                && $users->items()[0]->id === $this->demoAdmin->id)
            ->assertDontSee('User #'.$this->real->id)
            ->assertDontSee('Add User')
            ->assertDontSee('> Edit', false)
            ->assertDontSee('Delete this user?')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        // Searching by a real email must not confirm the account exists.
        $this->actingAs($this->demoAdmin)->get(route('allUser', ['search' => 'asha.secret@example.org']))
            ->assertOk()->assertViewHas('users', fn ($users) => $users->total() === 0);

        // A real account outside the copy does not exist for them.
        $this->actingAs($this->demoAdmin)->get(route('showUser', $this->real->id))->assertNotFound();
        // (Its own Admin record stays 403 via canBeManagedBy, as for
        // any non-seed admin; visitor-learner detail is covered in
        // DemoPlanTest.)

        // Write forms themselves are refused, not just unlinked.
        $this->actingAs($this->demoAdmin)->get(route('addUser'))->assertForbidden();
        $this->actingAs($this->demoAdmin)->get(route('editUser', $this->real->id))->assertForbidden();

        // Masking is in-memory only: the stored record is untouched.
        $this->assertSame('Asha Secretname', $this->real->fresh()->name);
        $this->assertSame('asha.secret@example.org', $this->real->fresh()->email);

        // A real admin still sees the real details and controls, no banner.
        $this->actingAs($this->actor)->get(route('allUser'))->assertOk()
            ->assertSee('Asha Secretname')->assertSee('asha.secret@example.org')
            ->assertSee('9812345678')->assertSee('Add User')
            ->assertDontSee('show your own demo copy');
    }

    public function test_ai_usage_and_chat_failures_are_masked(): void
    {
        AiUsageLog::create([
            'day' => now('Asia/Kathmandu')->toDateString(), 'feature' => 'learner_chat',
            'user_id' => $this->real->id, 'provider' => 'gemini', 'model' => 'gemini-test',
            'status' => 'failed', 'total_tokens' => 42,
            'error' => 'Provider rejected asha.secret@example.org / 9812345678',
        ]);
        PremiumChatTurn::create([
            'user_id' => $this->real->id, 'message' => 'My private question about fees',
            'status' => 'Failed', 'error' => 'Timeout for asha.secret@example.org',
        ]);

        $this->actingAs($this->demoAdmin)->get(route('admin.ai-usage'))->assertOk()
            ->assertSee('User #'.$this->real->id)
            ->assertSee('user-'.$this->real->id.'@masked.invalid')
            ->assertSee('gemini-test')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        // Dashboard lists are visitor-copy only: the real failed
        // chat is absent entirely, not merely masked.
        $this->actingAs($this->demoAdmin)->get(route('adminDashboard'))->assertOk()
            ->assertSee('Failed Study Chats')
            ->assertSee('No failed study chats.')
            ->assertViewHas('chatFailures', fn ($turns) => $turns->isEmpty())
            ->assertDontSee('My private question about fees')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        // Real admin keeps the operational detail.
        $this->actingAs($this->actor)->get(route('adminDashboard'))->assertOk()
            ->assertSee('My private question about fees');
    }

    public function test_bookings_and_lessons_mask_learner_and_instructor(): void
    {
        $instructor = User::factory()->create([
            'name' => 'Instructor Secretname', 'email' => 'instructor.secret@example.org',
        ]);
        $school = DrivingSchool::create(['name' => 'Privacy Driving School', 'status' => 'Approved', 'booking_mode' => 'live']);
        $vehicle = LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Privacy Car', 'registration' => 'BA1PA1111', 'transmission' => 'Manual',
        ]);
        $lesson = DrivingLesson::create([
            'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(3)->setTime(9, 0), 'ends_at' => now()->addDays(3)->setTime(10, 0),
            'price_npr' => 1000, 'meeting_point' => 'Kathmandu', 'cancelled' => false,
        ]);
        LessonBooking::create([
            'driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id,
            'learner_id' => $this->real->id, 'status' => 'Booked', 'booking_mode' => 'live',
        ]);

        $this->actingAs($this->demoAdmin)->get(route('admin.lesson-bookings.index'))->assertOk()
            ->assertSee('User #'.$this->real->id)
            ->assertSee('Privacy Driving School')
            ->assertDontSee('Instructor Secretname')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        $this->actingAs($this->demoAdmin)->get(route('admin.lessons.index'))->assertOk()
            ->assertSee('User #'.$this->real->id)
            ->assertDontSee('Instructor Secretname')
            ->assertDontSee('Cancel lesson')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        $this->actingAs($this->actor)->get(route('admin.lesson-bookings.index'))->assertOk()
            ->assertSee('Asha Secretname')->assertSee('asha.secret@example.org');
    }

    public function test_audit_log_and_recent_activity_are_masked(): void
    {
        AuditLog::create([
            'actor_id' => $this->actor->id, 'event' => 'updated', 'subject_type' => 'User',
            'subject_id' => $this->real->id, 'subject_label' => 'Asha Secretname',
            'old_values' => ['email' => 'asha.secret@example.org'],
            'new_values' => ['email' => 'asha.secret@example.org'],
            'ip_address' => '203.0.113.9',
        ]);

        $this->actingAs($this->demoAdmin)->get(route('auditLogs'))->assertOk()
            ->assertSee('User #'.$this->real->id)
            ->assertSee('User #'.$this->actor->id)
            ->assertDontSee('203.0.113.9')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        // Searching the audit log by a real name finds nothing.
        $this->actingAs($this->demoAdmin)->get(route('auditLogs', ['search' => 'Asha Secretname']))
            ->assertOk()->assertViewHas('logs', fn ($logs) => $logs->total() === 0);

        $this->actingAs($this->demoAdmin)->get(route('adminDashboard'))->assertOk()
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        $this->actingAs($this->actor)->get(route('auditLogs'))->assertOk()
            ->assertSee('Asha Secretname')->assertSee('Owner Secretname');
    }

    public function test_banner_write_hiding_search_and_server_enforcement(): void
    {
        // Banner + hiding hooks on an unrelated admin page; no AI widget.
        $this->actingAs($this->demoAdmin)->get(route('allQuestion'))->assertOk()
            ->assertSee('ltd-demo-banner', false)
            ->assertSee('other lists mask personal details, and changes are disabled.')
            ->assertDontSee('adminChatToggle', false)
            ->assertDontSee('AI Assistant');

        // Global search must not surface users to a demo admin.
        $this->actingAs($this->demoAdmin)->get(route('adminSearch', ['q' => 'Asha']))
            ->assertOk()->assertDontSee('asha.secret@example.org');

        // DemoReadOnly server enforcement still blocks writes.
        $this->actingAs($this->demoAdmin)
            ->post(route('admin.schools.store'), ['name' => 'Demo School'])
            ->assertForbidden();
        $this->assertSame(0, DrivingSchool::count());

        // GET downloads that would hand over personal data are refused.
        $this->actingAs($this->demoAdmin)->get(route('backups.download', 'any-id'))->assertForbidden();
        $payment = PremiumPayment::create([
            'id' => (string) Str::uuid(), 'user_id' => $this->real->id, 'gateway' => 'manual',
            'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Pending',
        ]);
        $this->actingAs($this->demoAdmin)->get(route('admin.payments.screenshot', $payment))->assertForbidden();
    }

    public function test_premium_payments_are_masked_and_not_searchable_by_sender_or_reference(): void
    {
        PremiumPayment::create([
            'id' => (string) Str::uuid(), 'user_id' => $this->real->id, 'gateway' => 'manual',
            'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Pending',
            'manual_method' => 'esewa', 'manual_sender' => '9812345678',
            'manual_sender_name' => 'Asha Secretname', 'provider_id' => 'SECRET-REF-123',
            'transaction_id' => 'SECRET-TXN-456', 'manual_note' => 'Paid by Asha Secretname',
            'manual_screenshot_path' => 'proofs/secret.png',
            'excluded_from_revenue_at' => now(), 'excluded_from_revenue_reason' => 'Owner Asha Secretname test',
        ]);

        $this->actingAs($this->demoAdmin)->get(route('admin.premium-payments.index'))->assertOk()
            ->assertSee('User #'.$this->real->id)
            ->assertSee('user-'.$this->real->id.'@masked.invalid')
            ->assertSee('Masked sender')
            ->assertSee('Hidden in demo view.')
            ->assertDontSee('SECRET-REF-123')->assertDontSee('SECRET-TXN-456')
            ->assertDontSee('View proof')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        // Searching by sender/reference must not confirm the payment.
        foreach (['9812345678', 'SECRET-REF-123', 'Asha Secretname'] as $term) {
            $this->actingAs($this->demoAdmin)->get(route('admin.premium-payments.index', ['search' => $term]))
                ->assertOk()->assertViewHas('payments', fn ($payments) => $payments->total() === 0);
        }

        // Stored record untouched; real admin still sees everything.
        $this->assertSame('9812345678', PremiumPayment::first()->manual_sender);
        $this->actingAs($this->actor)->get(route('admin.premium-payments.index'))->assertOk()
            ->assertSee('Asha Secretname')->assertSee('SECRET-REF-123')->assertSee('View proof');
    }

    public function test_support_tickets_are_masked_and_not_searchable_by_words_or_email(): void
    {
        $ticket = SupportTicket::create([
            'user_id' => $this->real->id, 'type' => 'Complaint', 'status' => 'New',
            'subject' => 'Refund for Asha Secretname', 'message' => 'My private complaint, call 9812345678',
        ]);
        $ticket->replies()->create([
            'user_id' => $this->actor->id, 'author_role' => 'Admin',
            'message' => 'Reply quoting asha.secret@example.org',
        ]);
        $public = SupportTicket::create([
            'user_id' => null, 'requester_email' => 'public.secret@example.org',
            'type' => 'Data deletion', 'status' => 'New',
            'subject' => 'Delete my data', 'message' => 'Please delete everything',
        ]);

        $this->actingAs($this->demoAdmin)->get(route('support.index'))->assertOk()
            ->assertSee('User #'.$this->real->id)
            ->assertSee('Subject hidden in demo view.')
            ->assertDontSee('Refund for Asha')->assertDontSee('public.secret@example.org')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        foreach (['Asha Secretname', 'asha.secret@example.org', 'public.secret@example.org', 'private complaint'] as $term) {
            $this->actingAs($this->demoAdmin)->get(route('support.index', ['search' => $term]))
                ->assertOk()->assertViewHas('tickets', fn ($tickets) => $tickets->total() === 0);
        }

        $this->actingAs($this->demoAdmin)->get(route('support.show', $ticket))->assertOk()
            ->assertSee('Message hidden in demo view.')
            ->assertDontSee('My private complaint')->assertDontSee('Reply quoting')
            ->tap(fn ($r) => $this->assertNoRealPii($r));
        $this->actingAs($this->demoAdmin)->get(route('support.show', $public))->assertOk()
            ->assertSee('masked@masked.invalid')
            ->assertDontSee('public.secret@example.org')->assertDontSee('Please delete everything');

        $this->assertSame('Refund for Asha Secretname', $ticket->fresh()->subject);
        $this->actingAs($this->actor)->get(route('support.show', $ticket))->assertOk()
            ->assertSee('Asha Secretname')->assertSee('My private complaint');
    }

    public function test_school_edit_contact_and_owner_are_masked_and_not_searchable(): void
    {
        $school = DrivingSchool::create([
            'name' => 'Privacy Driving School', 'status' => 'Pending', 'address' => 'Kathmandu',
            'email' => 'school.secret@example.org', 'phone' => '9851234567',
            'rates_declined_at' => now(), 'rates_declined_by' => $this->real->id,
            'rates_declined_reason' => 'Owner Asha Secretname declined',
        ]);
        SchoolMembership::create([
            'driving_school_id' => $school->id, 'user_id' => $this->real->id, 'role' => 'Owner',
        ]);

        $this->actingAs($this->demoAdmin)->get(route('admin.schools.edit', $school))->assertOk()
            ->assertSee('Privacy Driving School')
            ->assertSee('User #'.$this->real->id)
            ->assertSee('masked@masked.invalid')
            ->assertDontSee('school.secret@example.org')->assertDontSee('9851234567')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        foreach (['school.secret@example.org', '9851234567'] as $term) {
            $this->actingAs($this->demoAdmin)->get(route('admin.schools.index', ['search' => $term]))
                ->assertOk()->assertViewHas('schools', fn ($schools) => $schools->total() === 0);
        }
        // Name search still works for the demo admin.
        $this->actingAs($this->demoAdmin)->get(route('admin.schools.index', ['search' => 'Privacy Driving']))
            ->assertOk()->assertViewHas('schools', fn ($schools) => $schools->total() === 1);

        $this->assertSame('school.secret@example.org', $school->fresh()->email);
        $this->actingAs($this->actor)->get(route('admin.schools.edit', $school))->assertOk()
            ->assertSee('school.secret@example.org')->assertSee('9851234567')
            ->assertSee('Asha Secretname');
    }

    public function test_school_lesson_payments_mask_learner_and_transaction_references(): void
    {
        $school = DrivingSchool::create(['name' => 'Privacy Driving School', 'status' => 'Approved', 'booking_mode' => 'live']);
        $vehicle = LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $this->actor->id,
            'name' => 'Privacy Car', 'registration' => 'BA1PA1111', 'transmission' => 'Manual',
        ]);
        $lesson = DrivingLesson::create([
            'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(3)->setTime(9, 0), 'ends_at' => now()->addDays(3)->setTime(10, 0),
            'price_npr' => 1000, 'meeting_point' => 'Kathmandu', 'cancelled' => false,
        ]);
        $booking = LessonBooking::create([
            'driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id,
            'learner_id' => $this->real->id, 'status' => 'Booked', 'booking_mode' => 'live',
        ]);
        $payment = SchoolLessonPayment::forceCreate([
            'id' => (string) Str::uuid(), 'lesson_booking_id' => $booking->id,
            'amount_paisa' => 100000, 'gateway' => 'esewa', 'live' => true, 'status' => 'Paid',
            'merchant' => 'SECRET-MERCHANT', 'provider_id' => 'SECRET-PROVIDER-1',
            'transaction_id' => 'SECRET-TXN-1', 'refund_reference' => 'SECRET-REFUND-1',
            'checkout_url' => 'https://example.org/checkout/SECRET-TOKEN',
            'excluded_from_revenue_at' => now(),
            'excluded_from_revenue_reason' => 'Owner Asha Secretname test',
        ]);
        SchoolLessonPaymentAttempt::forceCreate([
            'id' => (string) Str::uuid(), 'school_lesson_payment_id' => $payment->id,
            'gateway' => 'esewa', 'live' => true, 'amount_paisa' => 100000, 'status' => 'Paid',
            'merchant' => 'SECRET-MERCHANT', 'provider_id' => 'SECRET-PROVIDER-2',
            'transaction_id' => 'SECRET-TXN-2', 'refund_reference' => 'SECRET-REFUND-2',
            'checkout_url' => 'https://example.org/checkout/SECRET-TOKEN-2',
            'refund_requested_at' => now(),
        ]);

        $this->actingAs($this->demoAdmin)->get(route('admin.school-payments'))->assertOk()
            ->assertSee('Privacy Driving School')
            ->assertSee('User #'.$this->real->id)
            ->assertSee('Hidden in demo view.')
            ->assertDontSee('SECRET-TXN-1')->assertDontSee('SECRET-TXN-2')
            ->assertDontSee('SECRET-PROVIDER-1')->assertDontSee('SECRET-PROVIDER-2')
            ->assertDontSee('SECRET-REFUND-1')->assertDontSee('SECRET-REFUND-2')
            ->assertDontSee('SECRET-MERCHANT')->assertDontSee('SECRET-TOKEN')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        // Stored records untouched; real admin still sees everything.
        $this->assertSame('SECRET-TXN-1', $payment->fresh()->transaction_id);
        $this->assertSame('SECRET-TXN-2', SchoolLessonPaymentAttempt::first()->transaction_id);
        $this->actingAs($this->actor)->get(route('admin.school-payments'))->assertOk()
            ->assertSee('Asha Secretname')->assertSee('SECRET-TXN-2');
    }

    public function test_learning_content_creator_reviewer_assignee_and_notes_are_masked(): void
    {
        $resource = LearningContentImport::create([
            'source_key' => 'sample', 'source_name' => 'Official Source',
            'source_url' => 'https://example.org', 'asset_url' => 'https://example.org/a.pdf',
            'url_hash' => hash('sha256', 'demo-privacy'), 'title' => 'Privacy Resource',
            'kind' => 'question-bank-document', 'fetched_at' => now(),
        ]);
        $resource->forceFill([
            'status' => 'Approved', 'created_by' => $this->actor->id,
            'reviewed_by' => $this->actor->id, 'reviewed_at' => now(),
            'assigned_to' => $this->actor->id,
            'review_notes' => 'Checked by Owner Secretname, call 9812345678',
        ])->save();

        $this->actingAs($this->demoAdmin)->get(route('learningContent'))->assertOk()
            ->assertSee('Privacy Resource')
            ->assertSee('User #'.$this->actor->id)
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        $this->actingAs($this->demoAdmin)->get(route('learningContent.show', $resource))->assertOk()
            ->assertSee('User #'.$this->actor->id)
            ->assertSee('Hidden in demo view.')
            ->assertDontSee('Checked by Owner')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        $this->assertSame('Checked by Owner Secretname, call 9812345678', $resource->fresh()->review_notes);
        $this->actingAs($this->actor)->get(route('learningContent'))->assertOk()
            ->assertSee('Owner Secretname');
        $this->actingAs($this->actor)->get(route('learningContent.show', $resource))->assertOk()
            ->assertSee('Owner Secretname')->assertSee('Checked by Owner Secretname');
    }

    public function test_question_review_history_actor_and_note_are_masked(): void
    {
        $question = Question::create([
            'question' => 'What does a red light mean?', 'option1' => 'Stop',
            'option2' => 'Rush', 'option3' => 'Ignore', 'option4' => 'Speed',
            'correctOption' => 'A', 'explanation' => 'Wait until safe.',
            'status' => 'Published', 'category' => 'General', 'difficulty' => 'Easy',
        ]);
        $event = ContentReviewEvent::create([
            'content_type' => 'question', 'content_id' => $question->id,
            'from_state' => 'draft', 'to_state' => 'in_review',
            'actor_id' => $this->actor->id,
            'note' => 'Owner Secretname asked Asha Secretname to recheck',
            'created_at' => now(),
        ]);

        $this->actingAs($this->demoAdmin)->get(route('admin.questions.reviewHistory', $question->id))->assertOk()
            ->assertSee('in_review')
            ->assertSee('User #'.$this->actor->id)
            ->assertSee('Hidden in demo view.')
            ->assertDontSee('asked Asha')
            ->tap(fn ($r) => $this->assertNoRealPii($r));

        $this->assertSame('Owner Secretname asked Asha Secretname to recheck', $event->fresh()->note);
        $this->actingAs($this->actor)->get(route('admin.questions.reviewHistory', $question->id))->assertOk()
            ->assertSee('Owner Secretname')->assertSee('asked Asha Secretname to recheck');
    }

    public function test_chat_evaluation_run_controls_hidden_for_demo_admin(): void
    {
        $this->actingAs($this->demoAdmin)->get(route('admin.chat-evaluation'))
            ->assertOk()
            ->assertSee('Read-only demo: evaluation runs are disabled')
            ->assertDontSee('id="runReal"', false)
            ->assertDontSee('id="runStub"', false)
            ->assertDontSee('id="resumeRun"', false);
        $this->actingAs($this->actor)->get(route('admin.chat-evaluation'))
            ->assertOk()->assertSee('id="runReal"', false);
    }
}
