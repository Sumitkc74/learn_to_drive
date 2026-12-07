<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\DrivingSchool;
use App\Models\ExamInformation;
use App\Models\Question;
use App\Models\TrafficSign;
use App\Models\Tutorial;
use Database\Seeders\RealContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

class RealContentSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_is_idempotent_and_publishes_valid_questions(): void
    {
        $this->seed(RealContentSeeder::class);
        $first = $this->counts();

        $this->assertGreaterThanOrEqual(40, $first['questions']);
        // Tutorials and exam information are admin-panel only since
        // Nov 29, 2026: the seeder must not create them.
        $this->assertSame(0, $first['tutorials']);
        $this->assertSame(0, $first['exam_information']);

        $this->seed(RealContentSeeder::class);
        $this->assertSame($first, $this->counts(), 'Seeding twice must not duplicate rows.');

        // App-written questions are all Published; official sign-image
        // questions seed as Draft (no diagram attached yet).
        $this->assertSame(0, Question::whereNull('source')->where('status', '!=', 'Published')->count());
        $this->assertSame(0, Question::whereNotIn('correctOption', ['A', 'B', 'C', 'D'])->count());
        $this->assertSame(0, Question::whereNull('source')->whereNotIn('category', ['General', 'Road Signs', 'Traffic Rules', 'Road Safety', 'Vehicle Knowledge'])->count());
        $this->assertSame(0, Question::whereNull('explanation')->orWhere('explanation', '')->count());

        // The bank is bilingual: 44 English questions plus their 44 Nepali
        // translations, one-to-one per category, all Published, plus 15
        // traffic-sign questions (official sign diagram attached as media)
        // in each language.
        $this->assertSame(1118, $first['questions']);
        $this->assertSame(118, Question::whereNull('source')->count());
        $this->assertSame(59, Question::whereNull('source')->where('language', 'en')->count());
        $this->assertSame(59, Question::whereNull('source')->where('language', 'ne')->count());
        $withDiagram = Question::where('category', 'Road Signs')->get()
            ->filter(fn ($question) => $question->getMedia('question-images')->isNotEmpty());
        $this->assertSame(30, $withDiagram->count(), 'Every traffic-sign question must carry its sign diagram as media.');
        foreach (['General', 'Road Signs', 'Traffic Rules', 'Road Safety', 'Vehicle Knowledge'] as $category) {
            $this->assertSame(
                Question::whereNull('source')->where('language', 'en')->where('category', $category)->count(),
                Question::whereNull('source')->where('language', 'ne')->where('category', $category)->count(),
                "Category $category must have the same number of English and Nepali questions."
            );
        }
        foreach (Question::whereNull('source')->where('language', 'ne')->pluck('question') as $text) {
            $this->assertMatchesRegularExpression('/\p{Devanagari}/u', $text, 'Every Nepali question must be written in Devanagari script.');
        }
    }

    public function test_correct_answer_positions_are_balanced_in_both_languages(): void
    {
        $this->seed(RealContentSeeder::class);

        foreach (['en', 'ne'] as $language) {
            $questions = Question::whereNull('source')->where('language', $language)->get();
            $this->assertSame(59, $questions->count());
            foreach (['A', 'B', 'C', 'D'] as $letter) {
                $count = $questions->where('correctOption', $letter)->count();
                $this->assertLessThanOrEqual(
                    0.4 * $questions->count(),
                    $count,
                    "Correct answers at $letter must not exceed 40% of the $language set."
                );
                $this->assertGreaterThan(0, $count, "Correct answers must appear at $letter in the $language set.");
            }
        }

        // The correct answer text is unchanged by the shuffle.
        $first = Question::where('question', 'On which side of the road must you drive in Nepal?')->first();
        $this->assertSame('The left-hand side', $first->{'option'.(ord($first->correctOption) - 64)});
    }

    public function test_version_bump_reshuffles_existing_seeded_rows_without_unpublishing(): void
    {
        $this->seed(RealContentSeeder::class);
        $question = Question::where('question', 'On which side of the road must you drive in Nepal?')->first();
        $balanced = [$question->option1, $question->option2, $question->option3, $question->option4, $question->correctOption];

        // Simulate the pre-shuffle live row: correct answer back at A.
        $options = [$question->option1, $question->option2, $question->option3, $question->option4];
        $correctText = $options[ord($question->correctOption) - 65];
        $options = array_values(array_diff($options, [$correctText]));
        array_unshift($options, $correctText);
        $question->forceFill([
            'option1' => $options[0], 'option2' => $options[1],
            'option3' => $options[2], 'option4' => $options[3],
            'correctOption' => 'A',
        ])->saveQuietly();
        AppSetting::updateOrCreate(['key' => 'real_content_version'], ['value' => (string) (RealContentSeeder::VERSION - 1)]);

        $this->seed(RealContentSeeder::class);

        $question->refresh();
        $this->assertSame($balanced, [$question->option1, $question->option2, $question->option3, $question->option4, $question->correctOption]);
        $this->assertSame('Published', $question->status, 'Reshuffling must not unpublish seeded questions.');
        $this->assertSame(1118, Question::count(), 'Reshuffling must not duplicate rows.');
    }

    public function test_seeder_does_not_seed_driving_schools(): void
    {
        $this->seed(RealContentSeeder::class);
        $this->seed(RealContentSeeder::class);

        // Real schools must register and be approved by an admin, never
        // be seeded as partners — the 4 Kathmandu schools were removed
        // from the seeder Nov 18, 2026.
        $this->assertSame(0, DrivingSchool::count());
        foreach (['Nepal Driving Center', 'Bagmati Driving Center', 'New Oxford Motor Driving Training Center', 'Shree Suman Motor Driving School'] as $name) {
            $this->assertDatabaseMissing('driving_schools', ['name' => $name]);
        }
    }

    public function test_seeder_creates_traffic_sign_library_records_with_diagrams(): void
    {
        $this->seed(RealContentSeeder::class);
        $this->seed(RealContentSeeder::class);

        $this->assertSame(15, TrafficSign::count(), 'Seeding twice must not duplicate signs.');
        $this->assertSame(15, TrafficSign::whereHas('media')->count(), 'Every seeded sign must carry its diagram as media, or the signs list and flashcards stay empty.');
        foreach (TrafficSign::all() as $sign) {
            $this->assertNotEmpty($sign->nepaliSignName, "Sign {$sign->name} must have a Nepali name for the Nepali UI.");
            $this->assertNotEmpty($sign->description);
        }
    }

    public function test_seeder_restores_missing_seeded_media_files_without_duplicating(): void
    {
        $this->seed(RealContentSeeder::class);
        $before = Media::count();
        $this->assertGreaterThan(0, $before, 'Seeded sign diagrams must exist as media records.');

        // Simulate Render's ephemeral disk being wiped: delete every
        // seeded media FILE, keep the database records.
        foreach (Media::all() as $media) {
            Storage::disk($media->disk)->delete($media->getPathRelativeToRoot());
        }
        foreach (Media::all() as $media) {
            $this->assertFalse(Storage::disk($media->disk)->exists($media->getPathRelativeToRoot()));
        }

        // The version is already current, so the row seeding is skipped —
        // but the media repair must still run on this boot.
        $this->seed(RealContentSeeder::class);
        $this->assertSame($before, Media::count(), 'Repair must not duplicate media records.');
        foreach (Media::all() as $media) {
            $this->assertTrue(Storage::disk($media->disk)->exists($media->getPathRelativeToRoot()), 'Missing seeded file was not restored.');
        }

        $this->seed(RealContentSeeder::class);
        $this->assertSame($before, Media::count(), 'A second run must not duplicate media records.');
    }

    public function test_repair_reattaches_a_stale_protected_media_question_image(): void
    {
        $this->seed(RealContentSeeder::class);
        $question = Question::whereHas('media', fn ($q) => $q->where('collection_name', 'question-images'))->first();
        $this->assertNotNull($question, 'A seeded sign question with an image is expected.');

        // Live state before the move: the row sits on the protected-media
        // disk and its file is gone (Render wiped the local disk).
        $question->getMedia('question-images')->first()->forceFill(['disk' => 'protected-media'])->save();
        Storage::fake('protected-media');
        Storage::fake('s3');
        config(['media-library.disk_name' => 's3']);

        // The boot repair must delete the stale row and re-attach the SVG
        // from the repo to protected-media (private R2 in production).
        $this->seed(RealContentSeeder::class);
        $this->assertSame(1, $question->fresh()->getMedia('question-images')->count());
        $repaired = $question->fresh()->getMedia('question-images')->first();
        $this->assertSame('protected-media', $repaired->disk);
        $this->assertTrue(Storage::disk('protected-media')->exists($repaired->getPathRelativeToRoot()));
        $this->assertSame(1, Media::where('model_type', $question->getMorphClass())->where('model_id', $question->id)->where('disk', 'protected-media')->count());
    }

    public function test_seeder_skips_when_version_is_current(): void
    {
        $this->seed(RealContentSeeder::class);
        $this->assertSame((string) RealContentSeeder::VERSION, AppSetting::read('real_content_version'));

        // With the version already current, a second run must not restore
        // a deleted row: boots skip the seeder entirely.
        Question::query()->limit(1)->delete();
        $count = Question::count();
        $this->seed(RealContentSeeder::class);
        $this->assertSame($count, Question::count());
    }

    /** @return array{questions: int, tutorials: int, exam_information: int} */
    private function counts(): array
    {
        return [
            'questions' => Question::count(),
            'tutorials' => Tutorial::count(),
            'exam_information' => ExamInformation::count(),
        ];
    }
}
