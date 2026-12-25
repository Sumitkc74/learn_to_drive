<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\AppSetting;
use App\Models\User;
use Database\Seeders\RealContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfficialPoolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_official_pools_seed_500_per_category_with_subject_counts(): void
    {
        $this->seed(RealContentSeeder::class);

        foreach (['A/K', 'B'] as $category) {
            $pool = Question::where('source', 'dotm-2082-83')->where('licence_category', $category);
            $this->assertSame(500, (clone $pool)->count(), "Category $category pool must hold 500 questions.");
            $this->assertSame(130, (clone $pool)->where('category', 'Vehicle Operation')->count());
            $this->assertSame(90, (clone $pool)->where('category', 'Vehicle Acts and Rules')->count());
            $this->assertSame(80, (clone $pool)->where('category', 'Technical and Mechanical Knowledge')->count());
            $this->assertSame(30, (clone $pool)->where('category', 'Environmental Pollution')->count());
            $this->assertSame(60, (clone $pool)->where('category', 'Accident Awareness')->count());
            $this->assertSame(110, (clone $pool)->where('category', 'Traffic Signals')->count());
            // All 170 sign questions have diagrams (25 custom
            // illustrative). The 20 rows once held as fragments /
            // duplicates / conflicting keys were reviewed against
            // the official DoTM 2082/83 English PDFs (2026-12-25):
            // extraction had duplicated the next question into the
            // previous number and truncated fragments, so those
            // rows now carry the PDF wording for their number and
            // publish. Only B336 stays Draft: the PDF genuinely
            // repeats B79 there, so it is the later exact duplicate.
            // Full-pool re-check (2026-12-25) also holds A/K415
            // Draft: its PDF options are Green/Red/Red/Black.
            $draft = 1;
            $this->assertSame($draft, (clone $pool)->where('status', 'Draft')->count());
            $this->assertSame(500 - $draft, (clone $pool)->where('status', 'Published')->count());
        }
        $this->assertSame(0, Question::where('source', 'dotm-2082-83')->whereNotIn('correctOption', ['A', 'B', 'C', 'D'])->count());
        // No malformed row is ever served: published rows all have a
        // question and four distinct non-empty options.
        $published = Question::where('source', 'dotm-2082-83')->where('status', 'Published')->get();
        foreach ($published as $question) {
            $options = [$question->option1, $question->option2, $question->option3, $question->option4];
            $this->assertNotSame('', trim((string) $question->question), "Empty question published: {$question->licence_category}:{$question->source_number}");
            $this->assertCount(4, array_unique(array_map(fn ($o) => trim((string) $o), $options)), "Duplicate options published: {$question->licence_category}:{$question->source_number}");
        }

        $first = Question::where('source', 'dotm-2082-83')->where('licence_category', 'B')->where('source_number', 1)->first();
        $this->assertSame('D', $first->correctOption);
        $this->assertSame('pedestrian', $first->option4);

        $byNumber = fn (string $category, int $number) => Question::where('source', 'dotm-2082-83')
            ->where('licence_category', $category)->where('source_number', $number)->sole();
        // B204's full wording is in the official PDF; repaired.
        $this->assertSame('Published', $byNumber('B', 204)->status);
        $this->assertSame('How many times can the engine stop during the practical test for Category B before the test is terminated?', $byNumber('B', 204)->question);
        $this->assertSame('A', $byNumber('B', 204)->correctOption);
        // Rows extraction had overwritten with the next question now
        // carry their own PDF question; the following row keeps its.
        $this->assertSame('Which office handles vehicle ownership transfers?', $byNumber('B', 136)->question);
        $this->assertSame('C', $byNumber('B', 136)->correctOption);
        $this->assertSame('Published', $byNumber('B', 137)->status);
        $this->assertSame('A', $byNumber('B', 137)->correctOption);
        $this->assertSame('Published', $byNumber('B', 212)->status);
        $this->assertSame('Published', $byNumber('B', 213)->status);
        // Genuine repeat in the PDF: first copy serves, later held.
        $this->assertSame('Published', $byNumber('B', 79)->status);
        $this->assertSame('Draft', $byNumber('B', 336)->status);
        // Trailing page artifacts are cleaned and the rows publish.
        $this->assertSame("For how long can a driver's license be suspended?", $byNumber('B', 153)->question);
        $this->assertSame('Published', $byNumber('B', 153)->status);
        $this->assertSame('3 months imprisonment', $byNumber('B', 187)->option1);
        // Full-pool PDF re-check: shifted answer keys corrected
        // (licence renewal is the Transport Management Office).
        $this->assertSame('C', $byNumber('A/K', 55)->correctOption);
        $this->assertSame('B', $byNumber('A/K', 56)->correctOption);
        // Wrong-topic rows that duplicated a neighbour repaired.
        $this->assertSame('What happens if a driver violates traffic rules more than five times during the probationary period?', $byNumber('B', 138)->question);
        $this->assertSame('Can you feed injured persons immediately after an accident?', $byNumber('B', 379)->question);
        // Duplicate options in the PDF itself: held, not served.
        $this->assertSame('Draft', $byNumber('A/K', 415)->status);
    }

    public function test_mock_draws_25_from_chosen_licence_category_only(): void
    {
        $this->seed(RealContentSeeder::class);
        $user = User::factory()->create(['is_active' => true]);

        $response = $this->actingAs($user)->post(route('learn.practice.start'), [
            'mode' => 'mock', 'count' => 25, 'language' => 'en', 'licence_category' => 'B',
        ]);
        $response->assertRedirect();
        $attempt = \App\Models\LearnerPracticeAttempt::where('user_id',$user->id)->latest()->first();
        $this->assertCount(25, $attempt->questions);
        $ids = collect($attempt->questions)->pluck('id');
        $this->assertSame(25, Question::whereIn('id', $ids)->where('licence_category', 'B')->count());
    }

    public function test_practice_licence_filter_excludes_other_category(): void
    {
        $this->seed(RealContentSeeder::class);
        $user = User::factory()->create(['is_active' => true]);

        $this->actingAs($user)->post(route('learn.practice.start'), [
            'count' => 20, 'language' => 'en', 'licence_category' => 'A/K',
        ])->assertRedirect();
        $attempt = \App\Models\LearnerPracticeAttempt::where('user_id',$user->id)->latest()->first();
        $ids = collect($attempt->questions)->pluck('id');
        $this->assertSame(0, Question::whereIn('id', $ids)->where('licence_category', 'B')->count());
    }

    public function test_matched_sign_questions_publish_with_diagram_unmatched_stay_draft(): void
    {
        $this->seed(RealContentSeeder::class);

        $matched = Question::where('source', 'dotm-2082-83')
            ->where('question', 'like', '%this traffic sign%')
            ->where('status', 'Published')->get();
        $this->assertCount(170, $matched);
        foreach ($matched as $question) {
            $this->assertNotEmpty($question->getMedia('question-images'), "Question {$question->licence_category}:{$question->source_number} published without a diagram.");
            $this->assertNotNull($question->image_url);
        }

        $unmatched = Question::where('source', 'dotm-2082-83')
            ->where('question', 'like', '%this traffic sign%')
            ->where('status', 'Draft')->get();
        $this->assertCount(0, $unmatched);
        foreach ($unmatched as $question) {
            $this->assertEmpty($question->getMedia('question-images'));
        }

        // Spot-check the diagram matches the correct answer.
        $parking = Question::where('source', 'dotm-2082-83')->where('licence_category', 'B')->where('source_number', 416)->first();
        $this->assertSame('Nepal_road_sign_C3.svg', $parking->getFirstMedia('question-images')->file_name);
        $noEntry = Question::where('source', 'dotm-2082-83')->where('licence_category', 'B')->where('source_number', 438)->first();
        $this->assertSame('Nepal_road_sign_A3.svg', $noEntry->getFirstMedia('question-images')->file_name);
    }

    public function test_reseeding_sign_diagrams_is_idempotent_and_publishes_existing_drafts(): void
    {
        $this->seed(RealContentSeeder::class);
        $mediaCount = \Spatie\MediaLibrary\MediaCollections\Models\Media::count();

        // Simulate the live pre-diagram state for one matched row.
        $question = Question::where('source', 'dotm-2082-83')->where('licence_category', 'A/K')->where('source_number', 436)->first();
        $question->clearMediaCollection('question-images');
        $question->forceFill(['status' => 'Draft'])->saveQuietly();
        AppSetting::updateOrCreate(['key' => 'real_content_version'], ['value' => (string) (RealContentSeeder::VERSION - 1)]);

        $this->seed(RealContentSeeder::class);
        $question->refresh();
        $this->assertSame('Published', $question->status);
        $this->assertCount(1, $question->getMedia('question-images'));
        $this->assertSame($mediaCount, \Spatie\MediaLibrary\MediaCollections\Models\Media::count());

        // A further version-bump reseed duplicates nothing.
        AppSetting::updateOrCreate(['key' => 'real_content_version'], ['value' => (string) (RealContentSeeder::VERSION - 1)]);
        $this->seed(RealContentSeeder::class);
        $this->assertSame($mediaCount, \Spatie\MediaLibrary\MediaCollections\Models\Media::count());
        $this->assertSame(1000, Question::where('source', 'dotm-2082-83')->count());
    }

    public function test_mock_can_draw_sign_questions_with_rendered_diagrams(): void
    {
        $this->seed(RealContentSeeder::class);
        // Leave only published B sign questions drawable.
        Question::where('licence_category', 'B')
            ->where(fn ($q) => $q->where('category', '!=', 'Traffic Signals')
                ->orWhere('question', 'not like', '%this traffic sign%'))
            ->update(['status' => 'Draft']);
        Question::whereNull('licence_category')->update(['status' => 'Draft']);
        $user = User::factory()->create(['is_active' => true]);

        $this->actingAs($user)->post(route('learn.practice.start'), [
            'mode' => 'mock', 'count' => 25, 'language' => 'en', 'licence_category' => 'B',
        ])->assertRedirect();
        $attempt = \App\Models\LearnerPracticeAttempt::where('user_id', $user->id)->latest()->first();
        $this->assertCount(25, $attempt->questions);
        foreach ($attempt->questions as $snapshot) {
            $this->assertNotEmpty($snapshot['image_url'], 'Mock sign question snapshot has no diagram URL.');
        }

        $this->actingAs($user)->get(route('learn.practice.attempt', $attempt))
            ->assertOk()
            ->assertSee($attempt->questions[0]['image_url'], false);
    }
}
