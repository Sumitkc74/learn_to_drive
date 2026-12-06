<?php
namespace Tests\Feature;

use App\Models\{ClassPackage, DrivingLesson, DrivingSchool, LearnerPracticeAttempt,
    LessonBooking, LessonVehicle, Notice, PackageAppointment, Question, User};
use App\Services\LessonWaitlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage};
use Tests\TestCase;

/** Group D: content integrity, package completion race, waitlist eligibility. */
class MediumContentFixTest extends TestCase
{
    use RefreshDatabase;

    private function questionWithImage(): array
    {
        $question = Question::create(['question' => 'Which sign means stop? '.uniqid(),
            'option1' => 'Alpha', 'option2' => 'Beta', 'option3' => 'Gamma', 'option4' => 'Delta',
            'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Easy', 'status' => 'Published']);
        $media = $question->addMedia(UploadedFile::fake()->createWithContent('sign.png', 'image-bytes'))
            ->toMediaCollection('question-images');
        return [$question, $media];
    }

    private function snapshot(Question $q, array $extra = []): array
    {
        return [array_merge(['id' => $q->id, 'text' => $q->question,
            'options' => ['A' => 'Alpha', 'B' => 'Beta', 'C' => 'Gamma', 'D' => 'Delta'],
            'correct' => 'A', 'explanation' => null, 'image_url' => null], $extra)];
    }

    // Snapshot image survives the question being unpublished by a
    // material edit, for the attempt owner only.
    public function test_snapshot_image_served_to_attempt_owner_after_unpublish(): void
    {
        Storage::fake('public'); Storage::fake('protected-media');
        [$question, $media] = $this->questionWithImage();
        $owner = User::factory()->create(['is_active' => true]);
        $other = User::factory()->create(['is_active' => true]);

        $this->actingAs($owner)->post(route('learn.practice.start'), ['count' => 5])->assertRedirect();
        $attempt = LearnerPracticeAttempt::where('user_id', $owner->id)->firstOrFail();
        $this->assertSame($media->id, $attempt->questions[0]['image_media_id']);

        // Material edit unpublishes to Draft.
        $question->update(['option1' => 'Changed']);
        $this->assertSame('Draft', $question->refresh()->status);

        $this->actingAs($other)->get(route('media.published', $media))->assertNotFound();
        $this->actingAs($owner)->get(route('media.published', $media))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        // The attempt page itself still renders with the image.
        $this->actingAs($owner)->get(route('learn.practice.attempt', $attempt))
            ->assertOk()->assertSee('/media/published/'.$media->id, false);
    }

    // Older attempts snapshot only the URL; that still identifies the
    // media the owner may keep viewing after archival.
    public function test_legacy_url_only_snapshot_image_served_to_owner(): void
    {
        Storage::fake('public'); Storage::fake('protected-media');
        [$question, $media] = $this->questionWithImage();
        $owner = User::factory()->create(['is_active' => true]);
        LearnerPracticeAttempt::create(['user_id' => $owner->id,
            'questions' => $this->snapshot($question, ['image_url' => route('media.published', $media->id)]),
            'mode' => 'practice', 'expires_at' => now()->addHour()]);
        $question->update(['status' => 'Archived']);
        $this->actingAs($owner)->get(route('media.published', $media))->assertOk();
        $this->actingAs(User::factory()->create(['is_active' => true]))
            ->get(route('media.published', $media))->assertNotFound();
    }

    // Answers arriving long after mock expiry do not count; the draft
    // saved before expiry is graded instead.
    public function test_mock_answers_after_grace_are_not_graded(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $q = $this->questionWithImage()[0];
        $attempt = LearnerPracticeAttempt::create(['user_id' => $user->id,
            'questions' => $this->snapshot($q), 'answers' => [$q->id => 'B'],
            'mode' => 'mock', 'expires_at' => now()->subMinutes(10)]);
        $this->actingAs($user)->post(route('learn.practice.attempt', $attempt),
            ['answers' => [$q->id => 'A']])->assertRedirect();
        $attempt->refresh();
        $this->assertSame(0, $attempt->score);
        $this->assertSame('B', $attempt->answers[$q->id]);
    }

    public function test_mock_answers_within_grace_are_graded(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $q = $this->questionWithImage()[0];
        $attempt = LearnerPracticeAttempt::create(['user_id' => $user->id,
            'questions' => $this->snapshot($q), 'answers' => [$q->id => 'B'],
            'mode' => 'mock', 'expires_at' => now()->subSeconds(30)]);
        $this->actingAs($user)->post(route('learn.practice.attempt', $attempt),
            ['answers' => [$q->id => 'A']])->assertRedirect();
        $this->assertSame(1, $attempt->refresh()->score);
    }

    // Material edit and republish re-notify; a no-op save does not.
    public function test_notice_material_edit_and_republish_renotify(): void
    {
        $learner = User::factory()->create(['is_active' => true, 'role' => 'User']);
        $count = fn () => DB::table('school_notifications')->where('user_id', $learner->id)->count();
        $notice = Notice::create(['title' => 'Exam update', 'description' => 'd',
            'nepaliTitle' => 't', 'nepaliDescription' => 'd', 'status' => 'Published']);
        $this->assertSame(1, $count());
        $notice->update(['title' => 'Exam update']); // no-op
        $this->assertSame(1, $count());
        $notice->update(['title' => 'Exam update: new date']); // material
        $this->assertSame(2, $count());
        $notice->update(['status' => 'Draft']); // unpublish
        $this->assertSame(2, $count());
        $this->assertNull($notice->refresh()->notified_at);
        $notice->update(['status' => 'Published']); // republish
        $this->assertSame(3, $count());
        $this->artisan('notices:dispatch-due-notifications')->assertExitCode(0);
        $this->assertSame(3, $count());
    }

    // A future-scheduled notice is not marked notified and notifies
    // when it comes due.
    public function test_future_scheduled_notice_notifies_when_due(): void
    {
        $learner = User::factory()->create(['is_active' => true, 'role' => 'User']);
        $notice = Notice::create(['title' => 'Exam update', 'description' => 'd',
            'nepaliTitle' => 't', 'nepaliDescription' => 'd', 'status' => 'Published',
            'publish_at' => now()->addDay()]);
        $this->assertNull($notice->refresh()->notified_at);
        $this->assertSame(0, DB::table('school_notifications')->where('user_id', $learner->id)->count());
        $this->travel(2)->days();
        $this->artisan('notices:dispatch-due-notifications')->assertExitCode(0);
        $this->assertSame(1, DB::table('school_notifications')->where('user_id', $learner->id)->count());
        $this->assertNotNull($notice->refresh()->notified_at);
    }

    // refreshCompletion must not overwrite a concurrent cancellation.
    public function test_package_completion_does_not_overwrite_cancellation(): void
    {
        $school = DrivingSchool::create(['name' => 'Race School', 'status' => 'Approved']);
        $learner = User::factory()->create(['is_active' => true]);
        $package = ClassPackage::create(['user_id' => $learner->id, 'driving_school_id' => $school->id,
            'days' => 14, 'start_date' => now()->subDays(20)->toDateString(), 'daily_time' => '09:00',
            'session_minutes' => 60, 'price_paisa' => 0, 'status' => 'Active']);
        PackageAppointment::create(['class_package_id' => $package->id,
            'appointment_date' => now()->subDay()->toDateString(),
            'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour(), 'status' => 'Booked']);

        // Cancelled behind this instance's back (the race).
        DB::table('class_packages')->where('id', $package->id)->update(['status' => 'Cancelled']);
        $package->refreshCompletion();
        $this->assertSame('Cancelled', $package->fresh()->status);
        $this->assertSame('Cancelled', $package->status);

        // A genuinely Active package still completes.
        DB::table('class_packages')->where('id', $package->id)->update(['status' => 'Active']);
        $package->status = 'Active';
        $package->refreshCompletion();
        $this->assertSame('Completed', $package->fresh()->status);
    }

    // Busy, inactive and instructor waiters are skipped (keeping their
    // place); the next eligible waiter is offered the seat.
    public function test_waitlist_offer_skips_ineligible_waiters(): void
    {
        $school = DrivingSchool::create(['name' => 'Queue School', 'status' => 'Approved']);
        $instructor = User::factory()->create(['is_active' => true]);
        $busy = User::factory()->create(['is_active' => true]);
        $inactive = User::factory()->create(['is_active' => false]);
        $eligible = User::factory()->create(['is_active' => true]);
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Car', 'registration' => 'MED-1', 'transmission' => 'Manual']);
        $starts = now()->addDays(2);
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $car->id, 'starts_at' => $starts,
            'ends_at' => $starts->copy()->addHour(), 'price_npr' => 1000, 'meeting_point' => 'School']);
        // Busy waiter already has an overlapping booking elsewhere.
        $otherLesson = DrivingLesson::create(['lesson_vehicle_id' => $car->id, 'starts_at' => $starts,
            'ends_at' => $starts->copy()->addHour(), 'price_npr' => 1000, 'meeting_point' => 'School']);
        LessonBooking::create(['driving_lesson_id' => $otherLesson->id, 'learner_id' => $busy->id,
            'active_lesson_id' => $otherLesson->id, 'status' => 'Booked']);

        $queued = [];
        foreach ([$busy, $inactive, $instructor, $eligible] as $i => $waiter) {
            $queued[$waiter->id] = now()->subHours(4 - $i);
            DB::table('lesson_waitlist')->insert(['driving_lesson_id' => $lesson->id, 'user_id' => $waiter->id,
                'status' => 'Waiting', 'queued_at' => $queued[$waiter->id],
                'created_at' => now(), 'updated_at' => now()]);
        }

        $this->assertTrue(LessonWaitlist::released($lesson->id));
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $eligible->id, 'status' => 'Offered']);
        foreach ([$busy, $inactive, $instructor] as $skipped) {
            $row = DB::table('lesson_waitlist')->where('user_id', $skipped->id)->first();
            $this->assertSame('Waiting', $row->status);
            $this->assertSame($queued[$skipped->id]->format('Y-m-d H:i:s'), $row->queued_at);
            $this->assertDatabaseMissing('school_notifications',
                ['user_id' => $skipped->id, 'kind' => 'waitlist-offer']);
        }
        $this->assertDatabaseHas('school_notifications',
            ['user_id' => $eligible->id, 'kind' => 'waitlist-offer']);
    }

    // A token issued before suspension cannot use the legacy API.
    public function test_suspended_account_rejected_on_legacy_api(): void
    {
        $active = User::factory()->create(['is_active' => true]);
        $this->withToken($active->createToken('legacy')->plainTextToken)
            ->getJson('/api/user')->assertOk();
        // Token issued before suspension (the account is inactive now).
        $suspended = User::factory()->create(['is_active' => false]);
        $this->app['auth']->forgetGuards(); // fresh request, no cached user
        $this->withToken($suspended->createToken('legacy')->plainTextToken)
            ->getJson('/api/user')->assertForbidden();
    }
}
