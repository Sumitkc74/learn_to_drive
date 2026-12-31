<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DrivingLesson;
use App\Models\DrivingSchool;
use App\Models\LearningContentImport;
use App\Models\LessonBooking;
use App\Models\LessonVehicle;
use App\Models\PremiumPayment;
use App\Models\Question;
use App\Models\SchoolLessonPayment;
use App\Models\SchoolLessonPaymentAttempt;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/**
 * Admin list pages must stay flat as the page fills: tripling the
 * rows on one page may not add per-row (N+1) queries. Each test
 * counts queries with a few rows, adds more rows that still fit on
 * the same page, and counts again.
 */
class AdminListQueryCountTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::where('is_seed_admin', true)->firstOrFail();
        $this->actingAs($admin);

        return $admin;
    }

    private function queryCount(string $url): int
    {
        // Warm Blade compilation and settings caches so both counts
        // measure the page, not first-hit setup.
        $this->get($url)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function assertFlat(string $url, callable $addMoreRows): void
    {
        $before = $this->queryCount($url);
        $addMoreRows();
        $after = $this->queryCount($url);

        $this->assertLessThanOrEqual($before + 2, $after,
            "Query count grew from {$before} to {$after} for {$url} as rows were added to the same page (N+1?).");
    }

    public function test_users_list_query_count_stays_flat(): void
    {
        $this->admin();
        $make = fn (int $from, int $to) => collect(range($from, $to))->each(fn ($i) => User::factory()->create([
            'name' => "Perf User {$i}", 'email' => "perf-user-{$i}@gmail.com",
            'role' => 'User', 'is_active' => true,
        ]));
        $make(1, 6);

        $this->assertFlat(route('allUser', ['per_page' => 50]), fn () => $make(7, 22));
        $this->get(route('allUser', ['per_page' => 50]))->assertSee('Perf User 22');
    }

    public function test_schools_list_query_count_stays_flat(): void
    {
        $this->admin();
        $make = fn (int $from, int $to) => collect(range($from, $to))->each(fn ($i) => DrivingSchool::create([
            'name' => "Perf School {$i}", 'status' => 'Approved', 'last_verified_at' => now(),
        ]));
        $make(1, 6);

        // Schools paginate at 20, so 18 rows still fit one page.
        $this->assertFlat(route('admin.schools.index'), fn () => $make(7, 18));
        $this->get(route('admin.schools.index'))->assertSee('Perf School 18');
    }

    private function lessonFixtures(): array
    {
        $learner = User::factory()->create(['is_active' => true, 'name' => 'Perf Learner']);
        $instructor = User::factory()->create(['is_active' => true, 'name' => 'Perf Instructor']);
        $school = DrivingSchool::create(['name' => 'Perf Lesson School', 'status' => 'Approved', 'booking_mode' => 'live']);
        $vehicle = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Perf Alto', 'registration' => 'PERF-1', 'transmission' => 'Manual']);

        return [$learner, $vehicle];
    }

    private function makeLessons(User $learner, LessonVehicle $vehicle, int $from, int $to): void
    {
        foreach (range($from, $to) as $i) {
            $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id,
                'starts_at' => now()->addDays($i), 'ends_at' => now()->addDays($i)->addHour(),
                'price_npr' => 1500, 'meeting_point' => "Perf Gate {$i}"]);
            LessonBooking::create(['driving_lesson_id' => $lesson->id, 'learner_id' => $learner->id,
                'active_lesson_id' => $lesson->id, 'status' => 'Booked']);
            // Extra cancelled bookings must not be loaded for the list.
            LessonBooking::create(['driving_lesson_id' => $lesson->id, 'learner_id' => $learner->id, 'status' => 'Cancelled']);
        }
    }

    public function test_lessons_list_query_count_stays_flat(): void
    {
        $this->admin();
        [$learner, $vehicle] = $this->lessonFixtures();
        $this->makeLessons($learner, $vehicle, 1, 6);

        $this->assertFlat(route('admin.lessons.index', ['per_page' => 50]),
            fn () => $this->makeLessons($learner, $vehicle, 7, 22));
        $this->get(route('admin.lessons.index', ['per_page' => 50]))
            ->assertSee('Perf Learner')->assertSee('Perf Gate 22');
    }

    public function test_lesson_bookings_list_query_count_stays_flat(): void
    {
        $this->admin();
        [$learner, $vehicle] = $this->lessonFixtures();
        $this->makeLessons($learner, $vehicle, 1, 6);

        $this->assertFlat(route('admin.lesson-bookings.index', ['per_page' => 50]),
            fn () => $this->makeLessons($learner, $vehicle, 7, 22));
        $this->get(route('admin.lesson-bookings.index', ['per_page' => 50]))->assertSee('Perf Learner');
    }

    public function test_school_payments_list_query_count_stays_flat(): void
    {
        $this->admin();
        [$learner, $vehicle] = $this->lessonFixtures();
        $make = function (int $from, int $to) use ($learner, $vehicle) {
            foreach (range($from, $to) as $i) {
                $lesson = DrivingLesson::create(['lesson_vehicle_id' => $vehicle->id,
                    'starts_at' => now()->addDays($i), 'ends_at' => now()->addDays($i)->addHour(),
                    'price_npr' => 1500, 'meeting_point' => "Pay Gate {$i}"]);
                $booking = LessonBooking::create(['driving_lesson_id' => $lesson->id, 'learner_id' => $learner->id,
                    'active_lesson_id' => $lesson->id, 'status' => 'Booked']);
                $payment = new SchoolLessonPayment(['lesson_booking_id' => $booking->id, 'amount_paisa' => 150000,
                    'gateway' => 'khalti', 'live' => false, 'status' => 'Paid']);
                $payment->id = (string) Str::uuid();
                $payment->save();
                $attempt = new SchoolLessonPaymentAttempt(['school_lesson_payment_id' => $payment->id,
                    'gateway' => 'khalti', 'amount_paisa' => 150000, 'status' => 'Paid',
                    'transaction_id' => "dup-txn-{$i}", 'refund_requested_at' => now()]);
                $attempt->id = (string) Str::uuid();
                $attempt->save();
            }
        };
        $make(1, 6);

        // School payments paginate at 25, so 22 rows fit one page.
        $this->assertFlat(route('admin.school-payments'), fn () => $make(7, 22));
        $this->get(route('admin.school-payments'))->assertSee('dup-txn-22');
    }

    public function test_premium_payments_list_query_count_stays_flat(): void
    {
        $admin = $this->admin();
        $make = fn (int $from, int $to) => collect(range($from, $to))->each(fn ($i) => PremiumPayment::create([
            'id' => (string) Str::uuid(), 'user_id' => $admin->id, 'gateway' => 'khalti', 'live' => false,
            'merchant' => 'TEST', 'amount_paisa' => 49900, 'access_days' => 30, 'status' => 'Paid',
            'provider_id' => "pidx-perf-{$i}", 'paid_at' => now(), 'access_until' => now()->addDays(30),
        ]));
        $make(1, 6);

        $this->assertFlat(route('admin.premium-payments.index', ['per_page' => 50]), fn () => $make(7, 22));
    }

    public function test_support_list_query_count_stays_flat(): void
    {
        $admin = $this->admin();
        $make = fn (int $from, int $to) => collect(range($from, $to))->each(fn ($i) => SupportTicket::create([
            'user_id' => $admin->id, 'type' => 'General', 'subject' => "Perf ticket {$i}",
            'message' => 'Please help.', 'status' => 'New',
        ]));
        $make(1, 6);

        $this->assertFlat(route('support.index', ['per_page' => 50]), fn () => $make(7, 22));
        $this->get(route('support.index', ['per_page' => 50]))->assertSee('Perf ticket 22');
    }

    public function test_audit_log_list_query_count_stays_flat(): void
    {
        $admin = $this->admin();
        $make = fn (int $from, int $to) => collect(range($from, $to))->each(fn ($i) => AuditLog::create([
            'actor_id' => $admin->id, 'event' => 'updated', 'subject_type' => 'Question',
            'subject_id' => $i, 'subject_label' => "Perf item {$i}",
            'old_values' => ['status' => 'Draft'], 'new_values' => ['status' => 'Published'],
        ]));
        $make(1, 6);

        $this->assertFlat(route('auditLogs', ['per_page' => 50]), fn () => $make(7, 22));
        $this->get(route('auditLogs', ['per_page' => 50]))->assertSee('Perf item 22');
    }

    public function test_questions_list_query_count_stays_flat(): void
    {
        $this->admin();
        $make = function (int $from, int $to) {
            foreach (range($from, $to) as $i) {
                $question = Question::create([
                    'question' => "Perf question {$i}?", 'option1' => 'A', 'option2' => 'B',
                    'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A',
                    'category' => 'General', 'difficulty' => 'Easy', 'status' => 'Published',
                ]);
                Media::create([
                    'model_type' => Question::class, 'model_id' => $question->id,
                    'uuid' => (string) Str::uuid(), 'collection_name' => 'question-images',
                    'name' => "q{$i}", 'file_name' => "q{$i}.jpg", 'mime_type' => 'image/jpeg',
                    'disk' => 'protected-media', 'conversions_disk' => 'protected-media', 'size' => 1000,
                    'manipulations' => [], 'custom_properties' => [],
                    'generated_conversions' => [], 'responsive_images' => []]);
            }
        };
        $make(1, 6);

        $this->assertFlat(route('allQuestion', ['per_page' => 50]), fn () => $make(7, 22));
        $this->get(route('allQuestion', ['per_page' => 50]))->assertSee('Perf question 22?');
    }

    public function test_learning_content_list_query_count_stays_flat(): void
    {
        $this->admin();
        $make = fn (int $from, int $to) => collect(range($from, $to))->each(fn ($i) => LearningContentImport::create([
            'source_key' => 'kalanki', 'source_name' => 'Official collection',
            'source_url' => 'https://example.com/source-'.$i, 'asset_url' => 'https://example.com/file-'.$i.'.pdf',
            'url_hash' => hash('sha256', 'perf-import-'.$i), 'kind' => 'question-bank-document',
            'title' => "Perf resource {$i}", 'fetched_at' => now(),
        ]));
        $make(1, 6);

        $this->assertFlat(route('learningContent', ['per_page' => 50]), fn () => $make(7, 22));
        // The one-query aggregate must match the model's counts.
        $this->get(route('learningContent', ['per_page' => 50]))->assertSee('Perf resource 22')
            ->assertViewHas('screeningCounts', LearningContentImport::screeningCounts('Pending'));
    }
}
