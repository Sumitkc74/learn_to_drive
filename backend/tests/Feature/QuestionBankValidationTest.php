<?php

namespace Tests\Feature;

use App\Models\{LearnerPracticeAttempt, Question, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage};
use Tests\TestCase;

class QuestionBankValidationTest extends TestCase
{
    use RefreshDatabase;

    private function question(array $overrides = []): Question
    {
        return Question::create(array_merge([
            'question' => 'Which action is safe at a junction?',
            'option1' => 'Stop and look', 'option2' => 'Rush through',
            'option3' => 'Ignore others', 'option4' => 'Speed up',
            'correctOption' => 'A', 'explanation' => 'Wait until it is safe.',
            'status' => 'Published', 'category' => 'General', 'difficulty' => 'Easy',
        ], $overrides));
    }

    private function attachImage(Question $question, string $name = 'sign.svg'): void
    {
        $question->addMedia(UploadedFile::fake()->createWithContent($name, '<svg/>'))
            ->toMediaCollection('question-images');
    }

    public function test_image_dependence_is_detected_from_text_not_category(): void
    {
        $this->assertTrue(Question::textRequiresImage('What does this traffic sign indicate?'));
        $this->assertTrue(Question::textRequiresImage('What does traffic sign A1 mean?'));
        $this->assertTrue(Question::textRequiresImage('ट्राफिक चिन्ह A1 को अर्थ के हो?'));
        $this->assertTrue(Question::textRequiresImage('What is shown in the diagram?'));
        // Described in words: answerable without a diagram.
        $this->assertFalse(Question::textRequiresImage('What does a red-bordered triangular road sign mean?'));
        $this->assertFalse(Question::textRequiresImage('When does a traffic sign apply to you?'));
    }

    public function test_practice_never_serves_a_published_sign_question_without_its_diagram(): void
    {
        Storage::fake('protected-media');
        Storage::fake('public');
        $imageless = $this->question([
            'question' => 'What does this traffic sign indicate?',
            'category' => 'Road Signs',
        ]);
        $withImage = $this->question([
            'question' => 'What does traffic sign A1 mean?',
            'category' => 'Road Signs',
            'option1' => 'Give way ahead',
        ]);
        $this->attachImage($withImage);
        $textOnly = $this->question([
            'question' => 'What does a red-bordered triangular road sign mean?',
            'category' => 'Road Signs',
            'option1' => 'Warning: a hazard lies ahead',
        ]);

        $this->actingAs(User::factory()->create(['is_active' => true]))
            ->post(route('learn.practice.start'), ['count' => 5])->assertRedirect();
        $attempt = LearnerPracticeAttempt::firstOrFail();
        $ids = array_column($attempt->questions, 'id');
        $this->assertNotContains($imageless->id, $ids);
        $this->assertContains($withImage->id, $ids);
        $this->assertContains($textOnly->id, $ids);

        // The diagram carries meaningful alt text that repeats the
        // question without leaking the correct answer.
        $saved = collect($attempt->questions)->firstWhere('id', $withImage->id);
        $this->assertNotEmpty($saved['image_url']);
        $this->assertStringContainsString('What does traffic sign A1 mean?', $saved['image_alt']);
        $this->assertStringNotContainsString('Give way ahead', $saved['image_alt']);
        $this->get(route('learn.practice.attempt', $attempt))
            ->assertOk()
            ->assertSee('alt="'.e($saved['image_alt']).'"', false);
    }

    public function test_guest_samples_render_the_diagram_with_alt_text(): void
    {
        Storage::fake('protected-media');
        Storage::fake('public');
        $sign = $this->question([
            'question' => 'What does this traffic sign indicate?',
            'category' => 'Road Signs',
        ]);
        $this->attachImage($sign);
        $this->question([
            'question' => 'What does this traffic sign mean?',
            'category' => 'Road Signs',
            'option1' => 'A different meaning',
        ]);

        $this->get(route('learn.practice'))->assertOk()
            ->assertSee('alt="'.e($sign->imageAltText()).'"', false)
            ->assertDontSee('What does this traffic sign mean?');
    }

    public function test_validate_passes_a_clean_bank_and_is_read_only(): void
    {
        Storage::fake('protected-media');
        Storage::fake('public');
        $en = $this->question(['question' => 'What does traffic sign A1 mean?', 'category' => 'Road Signs']);
        $this->attachImage($en);
        $ne = $this->question([
            'question' => 'ट्राफिक चिन्ह A1 को अर्थ के हो?', 'category' => 'Road Signs',
            'option1' => 'रोक्नुहोस्', 'option2' => 'जानुहोस्', 'option3' => 'हेर्नुहोस्', 'option4' => 'दौड्नुहोस्',
            'explanation' => 'पूर्ण रूपमा रोकिनुहोस्।',
        ]);
        $this->attachImage($ne);

        $before = Question::count();
        $this->artisan('questions:validate')->assertExitCode(0)
            ->expectsOutputToContain('Question bank validation passed.');
        $this->assertSame($before, Question::count());
    }

    public function test_validate_reports_each_problem_kind_and_fails(): void
    {
        Storage::fake('protected-media');
        Storage::fake('public');
        // Duplicate (normalized text + same correct answer).
        $this->question(['question' => 'When must you stop at a crossing?']);
        $this->question(['question' => 'when must you stop at a crossing']);
        // Image-dependent but no diagram, published.
        $this->question(['question' => 'What does this traffic sign indicate?', 'category' => 'Road Signs']);
        // Invalid correct answer.
        $this->question(['question' => 'Which colour means go?', 'correctOption' => 'E']);
        // Language column disagrees with the script.
        $mismatch = $this->question(['question' => 'कुन रङले जानुहोस् भन्छ?', 'explanation' => 'हरियो।']);
        DB::table('questions')->where('id', $mismatch->id)->update(['language' => 'en']);
        // Sign code with a diagram but no Nepali counterpart: warning only.
        $lonely = $this->question(['question' => 'What does traffic sign A9 mean?', 'category' => 'Road Signs']);
        $this->attachImage($lonely);

        $this->artisan('questions:validate', ['--limit' => 0])->assertExitCode(1)
            ->expectsOutputToContain('[duplicate]')
            ->expectsOutputToContain('[missing_image]')
            ->expectsOutputToContain('[invalid_answer]')
            ->expectsOutputToContain('[translation]')
            ->expectsOutputToContain('[missing_counterpart]')
            ->expectsOutputToContain('Question bank validation FAILED.');
    }

    public function test_validate_flags_fragment_questions(): void
    {
        // Extraction tail with no interrogative (the official B204).
        $this->question(['question' => 'Category B before the test is terminated?']);
        // Mid-citation opening and option-marker bleed.
        $this->question(['question' => '2049 B.S., what is meant by "public place"?']);
        $this->question(['question' => '(B) If the marked line is touched (C) Both']);
        // Complete questions are not fragments: yes/no opening,
        // fill-in colon, and a short complete question.
        $this->question(['question' => 'Is a helmet required for a pillion rider?']);
        $this->question(['question' => 'Road designated for the operation of public vehicles:']);
        $this->question(['question' => 'What is a wiper?']);

        $exit = \Illuminate\Support\Facades\Artisan::call('questions:validate', ['--json' => true]);
        $this->assertSame(1, $exit);
        $report = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);
        $fragments = array_values(array_filter($report['errors'], fn ($e) => $e['type'] === 'fragment'));
        $this->assertCount(3, $fragments);
        $this->assertStringContainsString('Category B before the test is terminated?', $fragments[0]['question']);
    }

    public function test_validate_repeated_sign_wording_with_different_options_is_not_a_duplicate(): void
    {
        Storage::fake('protected-media');
        Storage::fake('public');
        // The official pools repeat this wording with different
        // distractors for the same diagram: distinct questions.
        $a = $this->question(['question' => 'What does this traffic sign indicate?', 'category' => 'Road Signs',
            'option1' => 'No entry', 'option2' => 'No parking', 'option3' => 'Parking area', 'option4' => 'Hospital',
            'correctOption' => 'C']);
        $this->attachImage($a, 'parking.svg');
        $b = $this->question(['question' => 'What does this traffic sign indicate?', 'category' => 'Road Signs',
            'option1' => 'Stop', 'option2' => 'Go straight', 'option3' => 'Parking area', 'option4' => 'Turn left',
            'correctOption' => 'C']);
        $this->attachImage($b, 'parking.svg');

        $this->artisan('questions:validate')->assertExitCode(0)
            ->expectsOutputToContain('Question bank validation passed.');
    }

    public function test_validate_duplicate_held_as_draft_only_warns(): void
    {
        // Exact duplicate resolved by holding the later copy as
        // Draft: reported as a warning, validation still passes.
        $this->question(['question' => 'When must you stop at a crossing?']);
        $this->question(['question' => 'When must you stop at a crossing?', 'status' => 'Draft']);

        $this->artisan('questions:validate', ['--limit' => 0])->assertExitCode(0)
            ->expectsOutputToContain('[duplicate]')
            ->expectsOutputToContain('Question bank validation passed.');
        $this->artisan('questions:validate', ['--strict' => true])->assertExitCode(1);
    }

    public function test_validate_draft_problems_warn_and_only_fail_under_strict(): void
    {
        $this->question([
            'question' => 'What does this traffic sign indicate?',
            'category' => 'Road Signs', 'status' => 'Draft',
        ]);

        $this->artisan('questions:validate')->assertExitCode(0)
            ->expectsOutputToContain('[missing_image]');
        $this->artisan('questions:validate', ['--strict' => true])->assertExitCode(1);
    }
}
