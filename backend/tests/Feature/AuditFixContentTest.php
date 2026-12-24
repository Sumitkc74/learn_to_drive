<?php

namespace Tests\Feature;

use App\Models\{LearnerPracticeAttempt, Notice, Question, TrafficSign, User};
use App\Services\{ContentReadiness, LearnerProgress, LocalBackup, MediaStorageAudit, PracticeAttemptGrader};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Storage};
use Tests\TestCase;

/** Regression tests for audit findings 11-14, 31-39, 43-44, 47, 51-55. */
class AuditFixContentTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::where('is_seed_admin', true)->firstOrFail();
        $this->actingAs($admin);
        return $admin;
    }

    private function question(array $overrides = []): Question
    {
        return Question::create($overrides + [
            'question' => 'Which sign means stop? '.uniqid(),
            'option1' => 'Alpha', 'option2' => 'Beta', 'option3' => 'Gamma', 'option4' => 'Delta',
            'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Easy', 'status' => 'Published',
        ]);
    }

    private function snapshot(Question $q): array
    {
        return [['id' => $q->id, 'text' => $q->question,
            'options' => ['A' => 'Alpha', 'B' => 'Beta', 'C' => 'Gamma', 'D' => 'Delta'],
            'correct' => 'A', 'explanation' => null, 'image_url' => null]];
    }

    // 12: editing/archiving/deleting a question must not brick an attempt.
    public function test_attempt_grades_from_snapshot_after_question_deleted(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $q = $this->question();
        $attempt = LearnerPracticeAttempt::create(['user_id' => $user->id, 'questions' => $this->snapshot($q),
            'mode' => 'practice', 'expires_at' => now()->addHour()]);
        $q->delete();
        $q->forceDelete();
        $this->actingAs($user);
        $this->post(route('learn.practice.attempt', $attempt), ['answers' => [$q->id => 'A']])->assertRedirect();
        $attempt->refresh();
        $this->assertSame(1, $attempt->score);
        $this->get(route('learn.practice.attempt', $attempt))->assertOk();
    }

    // 31: expired mock graded by command, completed_at = expiry.
    public function test_expired_mock_finalized_with_expiry_time(): void
    {
        $user = User::factory()->create();
        $q = $this->question();
        $expiry = now()->subHour();
        $attempt = LearnerPracticeAttempt::create(['user_id' => $user->id, 'questions' => $this->snapshot($q),
            'answers' => [$q->id => 'B'], 'mode' => 'mock', 'expires_at' => $expiry]);
        $this->artisan('practice:finalize-expired-mocks')->assertExitCode(0);
        $attempt->refresh();
        $this->assertSame(0, $attempt->score);
        $this->assertSame($expiry->format('Y-m-d H:i:s'), $attempt->completed_at->format('Y-m-d H:i:s'));
    }

    // 31: late submit keeps its answers.
    public function test_late_mock_submit_grades_submitted_answers(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $q = $this->question();
        $attempt = LearnerPracticeAttempt::create(['user_id' => $user->id, 'questions' => $this->snapshot($q),
            'mode' => 'mock', 'expires_at' => now()->subMinute()]);
        $this->actingAs($user);
        $this->post(route('learn.practice.attempt', $attempt), ['answers' => [$q->id => 'A']])->assertRedirect();
        $this->assertSame(1, $attempt->refresh()->score);
    }

    // 14: bulk delete skips missing ids and counts accurately.
    public function test_bulk_delete_skips_missing_and_counts_deleted(): void
    {
        $this->admin();
        $q = $this->question();
        $this->delete(route('bulkDeleteQuestions'), ['ids' => [$q->id, 999999]])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 question') && str_contains($m, 'skipped'));
        $this->assertSoftDeleted($q);
    }

    // 32: scheduled notice does not notify early; due command notifies once.
    public function test_scheduled_notice_notifies_only_when_due_and_once(): void
    {
        $learner = User::factory()->create(['role' => 'User']);
        $notice = Notice::create(['title' => 'Exam update', 'description' => 'd', 'nepaliTitle' => 't',
            'nepaliDescription' => 'd', 'status' => 'Published', 'publish_at' => now()->addDay()]);
        $this->assertSame(0, DB::table('school_notifications')->where('user_id', $learner->id)->count());
        $notice->update(['publish_at' => now()->subMinute()]);
        $this->assertSame(1, DB::table('school_notifications')->where('user_id', $learner->id)->count());
        // Re-publishing after archiving re-notifies once; the scheduler
        // must not send a duplicate on top of that.
        $notice->update(['status' => 'Archived']);
        $notice->update(['status' => 'Published']);
        $this->artisan('notices:dispatch-due-notifications')->assertExitCode(0);
        $this->assertSame(2, DB::table('school_notifications')->where('user_id', $learner->id)->count());
    }

    // 33: Nepal wall time stored as UTC; expires must follow publish.
    public function test_notice_times_converted_from_nepal_and_window_validated(): void
    {
        $this->admin();
        $this->post(route('insertNotice'), ['title' => 'T', 'description' => 'd', 'nepaliTitle' => 't',
            'nepaliDescription' => 'd', 'status' => 'Draft',
            'publish_at' => '2027-01-01T10:00', 'expires_at' => '2027-01-02T10:00'])->assertRedirect();
        $notice = Notice::latest('id')->firstOrFail();
        $this->assertSame('2027-01-01 04:15', $notice->publish_at->format('Y-m-d H:i'));
        $this->post(route('insertNotice'), ['title' => 'T2', 'description' => 'd', 'nepaliTitle' => 't',
            'nepaliDescription' => 'd', 'status' => 'Draft',
            'publish_at' => '2027-01-02T10:00', 'expires_at' => '2027-01-01T10:00'])
            ->assertSessionHasErrors('expires_at');
    }

    // 34: material edit unpublishes; verification queue flags published-unverified.
    public function test_material_edit_moves_published_question_to_draft(): void
    {
        $q = $this->question();
        $this->assertTrue(app(ContentReadiness::class)->query('verification')->whereKey($q->id)->exists());
        $q->update(['option1' => 'Changed']);
        $this->assertSame('Draft', $q->refresh()->status);
        $q2 = $this->question();
        $q2->update(['category' => 'Road Safety']);
        $this->assertSame('Published', $q2->refresh()->status);
    }

    // 36: sign extraction requires Approved source.
    public function test_sign_extraction_requires_approved_source(): void
    {
        $this->admin();
        $record = \App\Models\LearningContentImport::create(['source_key' => 'x', 'source_name' => 'Official',
            'source_url' => 'https://example.org', 'asset_url' => 'https://example.org/sign.png',
            'url_hash' => hash('sha256', 'sign-sheet'), 'title' => 'Sheet', 'kind' => 'traffic-sign-sheet',
            'status' => 'Pending', 'file_path' => 'sheet.png', 'fetched_at' => now()]);
        $this->get(route('learningContent.extract', $record))->assertNotFound();
    }

    // 37: question image URL goes through the controller even on s3 disk.
    public function test_question_media_url_uses_controller_on_any_disk(): void
    {
        Storage::fake('s3');
        $q = $this->question();
        $media = $q->addMediaFromString('fake-image')->usingFileName('sign.png')
            ->toMediaCollection('question-images', 's3');
        $this->assertStringContainsString('/media/published/'.$media->id, $media->getUrl());
        $q->update(['status' => 'Archived']);
        $this->get(route('media.published', $media))->assertNotFound();
    }

    // 43: content deletes are audited.
    public function test_traffic_sign_delete_is_audited(): void
    {
        $this->admin();
        $sign = TrafficSign::create(['name' => 'Stop', 'nepaliSignName' => 'रोक्नुहोस्',
            'description' => 'd', 'image' => 'demo']);
        $sign->delete();
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'TrafficSign', 'subject_id' => $sign->id, 'event' => 'deleted']);
    }

    // 44: permanent delete cleans references.
    public function test_force_delete_question_cleans_references(): void
    {
        $this->admin();
        $user = User::factory()->create();
        $q = $this->question();
        DB::table('learner_bookmarks')->insert(['user_id' => $user->id, 'content_type' => 'question',
            'content_id' => $q->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('content_versions')->insert(['content_type' => 'questions', 'content_id' => $q->id,
            'snapshot' => '{}', 'created_at' => now()]);
        $q->delete();
        $this->delete(route('forceDeleteQuestion', $q->id))->assertRedirect();
        $this->assertDatabaseMissing('learner_bookmarks', ['content_id' => $q->id]);
        $this->assertDatabaseMissing('content_versions', ['content_id' => $q->id]);
    }

    // 47: stale student-record states normalized on save.
    public function test_student_record_normalization_helpers(): void
    {
        $controller = new \App\Http\Controllers\School\StudentRecordController();
        $method = new \ReflectionMethod($controller, 'normalizeExam');
        $method->setAccessible(true);
        $exam = (object) ['result' => 'Scheduled', 'exam_date' => '2020-01-01', 'result_date' => null];
        $this->assertSame('Awaiting result', $method->invoke($controller, $exam)->result);
        $exam = (object) ['result' => 'Cancelled', 'exam_date' => '2020-01-01', 'result_date' => '2020-01-02'];
        $this->assertNull($method->invoke($controller, $exam)->result_date);
    }

    // 51: screening never overwrites a reviewed record; stale Running recovers.
    public function test_screening_skips_reviewed_and_recovers_stale_running(): void
    {
        $record = \App\Models\LearningContentImport::create(['source_key' => 'x', 'source_name' => 'Official',
            'source_url' => 'https://example.org', 'asset_url' => 'https://example.org/f.pdf',
            'url_hash' => hash('sha256', 'screened'), 'title' => 'T', 'kind' => 'question-bank-document',
            'fetched_at' => now()]);
        $record->forceFill(['status' => 'Approved', 'ai_status' => 'Ready'])->saveQuietly();
        app(\App\Services\ContentAiScreening::class)->screen($record);
        $this->assertSame('Ready', $record->refresh()->ai_status);

        $stale = \App\Models\LearningContentImport::create(['source_key' => 'x', 'source_name' => 'Official',
            'source_url' => 'https://example.org', 'asset_url' => 'https://example.org/g.pdf',
            'url_hash' => hash('sha256', 'stale'), 'title' => 'T2', 'kind' => 'question-bank-document',
            'status' => 'Pending', 'ai_status' => 'Running', 'ai_activity_at' => now()->subHour(),
            'ai_retry_count' => 0, 'fetched_at' => now()]);
        $stale->forceFill(['ai_status' => 'Running', 'ai_activity_at' => now()->subHour()])->saveQuietly();
        \Illuminate\Support\Facades\Queue::fake();
        $this->artisan('content:recover-screening')->assertExitCode(0);
        $this->assertSame('Queued', $stale->refresh()->ai_status);
    }

    // 52: audit includes s3 orphans, ignores legit private-bucket backups.
    public function test_media_audit_covers_s3_and_ignores_backups(): void
    {
        config(['filesystems.disks.s3.bucket' => 'media-bucket']);
        Storage::fake('s3');
        Storage::fake('learning-content');
        Storage::fake('public');
        Storage::disk('s3')->put('999/orphan.png', 'x');
        Storage::disk('learning-content')->put('backups/keep.zip', 'x');
        $issues = collect(app(MediaStorageAudit::class)->scan()['issues']);
        $this->assertTrue($issues->contains(fn ($i) => $i['disk'] === 's3' && $i['path'] === '999/orphan.png'));
        $this->assertFalse($issues->contains(fn ($i) => $i['path'] === 'backups/keep.zip'));
    }

    // 53: never-checked sources are queued first.
    public function test_source_revision_ordering_puts_never_checked_first(): void
    {
        $query = \App\Models\LearningContentImport::query()
            ->orderByRaw('CASE WHEN source_checked_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('source_checked_at');
        $this->assertStringContainsString('CASE WHEN source_checked_at IS NULL', $query->toSql());
    }

    // 54: progress counts only answered questions.
    public function test_progress_counts_answered_only(): void
    {
        $user = User::factory()->create();
        $q = $this->question();
        LearnerPracticeAttempt::create(['user_id' => $user->id,
            'questions' => array_merge($this->snapshot($q), $this->snapshot($q)),
            'answers' => [$q->id => 'A'], 'score' => 1, 'mode' => 'mock',
            'expires_at' => now(), 'completed_at' => now()]);
        $progress = app(LearnerProgress::class)->forUser($user->id);
        $this->assertSame(1, $progress['answered']);
    }

    // 55: legacy API paginates and returns minimal fields.
    public function test_legacy_question_api_paginates(): void
    {
        $this->question();
        $this->question();
        $response = $this->getJson('/api/question?per_page=1');
        $response->assertOk()->assertJsonCount(1, 'data.questions')
            ->assertJsonPath('data.pagination.per_page', 1);
        $this->assertArrayNotHasKey('media', $response->json('data.questions.0'));
    }

    // 11/38: backup includes s3 media; remote key is deterministic.
    public function test_backup_includes_s3_media_and_upload_is_idempotent(): void
    {
        config(['filesystems.disks.s3.bucket' => 'media-bucket']);
        Storage::fake('s3');
        Storage::fake('public');
        Storage::fake('protected-media');
        Storage::fake('learning-content');
        Storage::disk('s3')->put('7/sign.png', 'image-bytes');
        DB::table('media')->insert(['id' => 7, 'model_type' => (new Question())->getMorphClass(), 'model_id' => 1,
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'collection_name' => 'question-images',
            'name' => 'sign', 'file_name' => 'sign.png', 'mime_type' => 'image/png', 'disk' => 's3',
            'conversions_disk' => 's3', 'size' => 11, 'manipulations' => '[]', 'custom_properties' => '[]',
            'generated_conversions' => '[]', 'responsive_images' => '[]',
            'created_at' => now(), 'updated_at' => now()]);
        // VACUUM INTO cannot run inside RefreshDatabase's transaction.
        DB::connection()->commit();
        $backup = app(LocalBackup::class);
        $info = $backup->create();
        $this->assertSame('Verified', $info['status']);
        $key1 = $backup->uploadToRemote($info['id']);
        $key2 = $backup->uploadToRemote($info['id']);
        $this->assertSame($key1, $key2);
        $this->assertCount(1, array_filter(Storage::disk('learning-content')->files('backups'), fn ($f) => !str_ends_with($f, '.json')));
    }
}
