<?php

namespace Tests\Feature;

use App\Models\{DrivingSchool, GovernmentNoticeImport, Notice, Question, SupportTicket, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, DB};
use Tests\TestCase;

class NoticeFreshnessFiltersSchoolSourceReportTest extends TestCase
{
    use RefreshDatabase;

    private function notice(array $attributes = []): Notice
    {
        return Notice::create($attributes + [
            'title' => 'Licence notice', 'description' => 'Details',
            'nepaliTitle' => 'सूचना', 'nepaliDescription' => 'विवरण',
            'status' => 'Published',
        ]);
    }

    private function syncRun(string $status, $finishedAt): void
    {
        DB::table('content_source_runs')->insert([
            'source' => 'government-notices', 'status' => $status,
            'added' => 0, 'known' => 0,
            'started_at' => $finishedAt, 'finished_at' => $finishedAt,
        ]);
    }

    public function test_last_synced_is_last_successful_check_not_latest_edit_or_failure(): void
    {
        $notice = $this->notice();
        $notice->forceFill(['updated_at' => now()])->saveQuietly();
        $this->syncRun('Success', now()->subDays(2));
        $this->syncRun('Failed', now());

        $response = $this->get(route('learn.library', 'notice'))->assertOk();
        $response->assertViewHas('lastSynced', fn ($value) => $value
            && $value->format('Y-m-d') === now()->subDays(2)->format('Y-m-d'));
        $response->assertViewHas('noticeStale', false);
        $response->assertSee('Notices last synced '.now()->subDays(2)->timezone('Asia/Kathmandu')->format('d M Y'));
        $response->assertDontSee('may be out of date');
    }

    public function test_stale_warning_after_seven_days_without_success(): void
    {
        $this->notice();
        $this->syncRun('Success', now()->subDays(8));
        $this->syncRun('Failed', now());

        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertViewHas('noticeStale', true)
            ->assertSee('These notices may be out of date.');

        $admin = User::factory()->create(['role' => 'Admin']);
        $this->actingAs($admin)->get(route('governmentNotices'))->assertOk()
            ->assertSee('Government notices may be out of date');
    }

    public function test_government_notice_fetch_is_scheduled_daily(): void
    {
        Artisan::call('schedule:list');
        $this->assertStringContainsString('notices:fetch-government', Artisan::output());
    }

    public function test_office_and_district_filters_and_location_text_fallback(): void
    {
        $pokhara = $this->notice(['title' => 'Pokhara licence printing',
            'transport_office' => 'Transport Management Office, Pokhara', 'district' => 'Kaski']);
        $this->notice(['title' => 'Butwal licence printing',
            'transport_office' => 'Transport Management Office, Butwal', 'district' => 'Rupandehi']);
        $derived = $this->notice(['title' => 'Dharan trial notice',
            'description' => 'Sunsari transport office update']);

        $ids = fn ($response) => $response->viewData('items')->pluck('id')->all();
        $response = $this->get(route('learn.library', ['type' => 'notice', 'office' => 'Transport Management Office, Pokhara']))
            ->assertOk()->assertSee('All transport offices')->assertSee('All districts');
        $this->assertSame([$pokhara->id], $ids($response));
        $response = $this->get(route('learn.library', ['type' => 'notice', 'district' => 'Rupandehi']))->assertOk();
        $this->assertCount(1, $ids($response));
        $this->assertNotContains($pokhara->id, $ids($response));
        // No recorded office/district: the location text search still finds it.
        $response = $this->get(route('learn.library', ['type' => 'notice', 'location' => 'Sunsari']))->assertOk();
        $this->assertSame([$derived->id], $ids($response));
    }

    public function test_original_publication_and_import_dates_are_labelled_separately(): void
    {
        $import = GovernmentNoticeImport::create([
            'source_name' => 'Department of Transport Management, Nepal',
            'source_url' => 'https://dotm.gov.np/notice/1', 'source_domain' => 'dotm.gov.np',
            'title' => 'Imported notice', 'content_hash' => 'hash-1', 'status' => 'Approved',
            'fetched_at' => now()->subDays(3), 'source_published_at' => now()->subDays(30),
        ]);
        $notice = $this->notice(['title' => 'Imported notice',
            'government_notice_import_id' => $import->id,
            'source_name' => $import->source_name, 'publish_at' => $import->source_published_at]);

        $original = now()->subDays(30)->timezone('Asia/Kathmandu')->format('j M Y');
        $imported = now()->subDays(3)->timezone('Asia/Kathmandu')->format('j M Y');
        $this->get(route('learn.detail', ['notice', $notice->id]))->assertOk()
            ->assertSee('Originally published by the government')
            ->assertSee($original)
            ->assertSee('Imported to Learn to Drive')
            ->assertSee($imported);
        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertSee('Originally published by the government on '.$original)
            ->assertSee('Imported to Learn to Drive on '.$imported);
    }

    public function test_school_source_and_last_verified_display_and_null_state(): void
    {
        $school = DrivingSchool::create(['name' => 'Sourced School', 'status' => 'Approved',
            'source_name' => 'School website', 'source_url' => 'https://example.com/school',
            'last_verified_at' => now()->subDays(5)]);
        $bare = DrivingSchool::create(['name' => 'Bare School', 'status' => 'Approved']);

        $verified = now()->subDays(5)->timezone('Asia/Kathmandu')->format('j M Y');
        $this->get(route('learn.schools.show', $school))->assertOk()
            ->assertSee('Listing source: School website')
            ->assertSee('Last verified on '.$verified)
            ->assertSee('Report incorrect school information');
        $this->get(route('learn.schools.show', $bare))->assertOk()
            ->assertSee('Listing source not recorded yet.')
            ->assertSee('Last verified date not recorded yet.');
        $this->get(route('learn.schools'))->assertOk()
            ->assertSee('Listing source: School website')
            ->assertSee('Listing source not recorded yet.');
    }

    public function test_admin_can_record_school_source_and_notice_office(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $school = DrivingSchool::create(['name' => 'Editable School', 'status' => 'Approved']);
        $this->actingAs($admin)->patch(route('admin.schools.update', $school), [
            'name' => 'Editable School', 'status' => 'Approved',
            'source_name' => 'Visited in person', 'source_url' => 'https://example.com/visit',
            'last_verified_at' => '2026-12-20',
        ])->assertRedirect();
        $school->refresh();
        $this->assertSame('Visited in person', $school->source_name);
        $this->assertSame('2026-12-20', $school->last_verified_at->format('Y-m-d'));

        $notice = $this->notice();
        $this->actingAs($admin)->post(route('updateNotice', $notice->id), [
            'title' => $notice->title, 'description' => 'Details',
            'nepaliTitle' => 'सूचना', 'nepaliDescription' => 'विवरण',
            'status' => 'Published',
            'transport_office' => 'Transport Management Office, Pokhara', 'district' => 'Kaski',
        ])->assertRedirect();
        $this->assertSame('Kaski', $notice->fresh()->district);
    }

    public function test_guest_can_report_question_school_and_notice(): void
    {
        $question = Question::create(['question' => 'What does red mean?', 'option1' => 'Stop',
            'option2' => 'Go', 'option3' => 'Slow', 'option4' => 'Turn', 'correctOption' => 'A',
            'explanation' => 'Stop.', 'status' => 'Published', 'category' => 'General', 'difficulty' => 'Easy']);
        $school = DrivingSchool::create(['name' => 'Reportable School', 'status' => 'Approved']);
        $pending = DrivingSchool::create(['name' => 'Pending School', 'status' => 'Pending']);
        $notice = $this->notice();

        foreach ([['question', $question->id], ['school', $school->id], ['notice', $notice->id]] as [$type, $id]) {
            $this->get(route('learn.report', [$type, $id]))->assertOk()
                ->assertSee('You do not need an account to send a report.');
            $this->post(route('learn.report', [$type, $id]),
                ['message' => 'This looks incorrect.', 'email' => 'guest@example.com'])
                ->assertRedirect(route('learn.report', [$type, $id]))
                ->assertSessionHas('success');
        }
        $this->assertSame(3, SupportTicket::where('type', 'Content report')
            ->whereNull('user_id')->where('requester_email', 'guest@example.com')->count());

        // Unpublished content cannot be reported.
        $this->get(route('learn.report', ['school', $pending->id]))->assertNotFound();

        // Admin sees the guest reports in the support list.
        $admin = User::factory()->create(['role' => 'Admin']);
        $this->actingAs($admin)->get(route('support.index', ['type' => 'Content report']))
            ->assertOk()->assertSee('guest@example.com')->assertSee('Report: Reportable School');
    }

    public function test_signed_in_report_still_lands_in_support_inbox(): void
    {
        $learner = User::factory()->create(['is_active' => true]);
        $notice = $this->notice();
        $this->actingAs($learner)
            ->post(route('learn.report', ['notice', $notice->id]), ['message' => 'Wrong date.'])
            ->assertRedirect();
        $ticket = SupportTicket::firstOrFail();
        $this->assertSame($learner->id, $ticket->user_id);
        $this->assertNull($ticket->requester_email);
    }
}
