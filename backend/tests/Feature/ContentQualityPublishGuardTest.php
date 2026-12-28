<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\User;
use App\Services\ContentApprovalWorkflow;
use App\Services\ContentReadiness;
use Database\Seeders\RealContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Content-quality batch: the 17 published "duplicate or invalid
 * options" were all legitimate combined options ("Both (A) and
 * (B)") flagged as extraction bleed, the 1 draft is A/K415's genuine
 * Red/Red duplicate correctly held as Draft, and the 28 published
 * "missing sign/diagram images" included Road Signs questions
 * described in words (optional illustration; 16 seeded) counted
 * together with any genuinely required diagram.
 * These tests pin the detector fix, the required/optional split,
 * and the publishing safeguards on every publish path.
 */
class ContentQualityPublishGuardTest extends TestCase
{
    use RefreshDatabase;

    private function question(array $attributes = []): Question
    {
        return Question::create($attributes + [
            'question' => 'What should a driver do at a red light?',
            'option1' => 'Stop', 'option2' => 'Wait', 'option3' => 'Turn', 'option4' => 'Proceed',
            'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Easy',
            'status' => 'Draft', 'explanation' => 'Stop at red.',
        ]);
    }

    private function admin(): User
    {
        $admin = User::where('is_seed_admin', true)->firstOrFail();
        $this->actingAs($admin);

        return $admin;
    }

    public function test_combined_options_are_valid_but_bleed_and_self_reference_are_not(): void
    {
        $readiness = app(ContentReadiness::class);
        $combined = fn (string $option3) => new Question([
            'question' => 'Which vehicles are emergency vehicles?',
            'option1' => 'Ambulance', 'option2' => 'Fire truck',
            'option3' => $option3, 'option4' => 'None of the above',
            'correctOption' => 'C', 'category' => 'General',
        ]);

        // Official-pool convention, every casing/spacing seen live.
        foreach (['Both (A) and (B)', 'Both (a) and (b)', 'Both (B) and (A)'] as $option) {
            $this->assertSame([], $readiness->optionIssues($combined($option)), $option);
        }
        $allOf = new Question([
            'question' => 'Which are emergency vehicles?',
            'option1' => 'Ambulance', 'option2' => 'Fire truck',
            'option3' => 'Police vehicle', 'option4' => 'All of (A), (B) and (C)',
            'correctOption' => 'D', 'category' => 'General',
        ]);
        $this->assertSame([], $readiness->optionIssues($allOf));

        // Extraction bleed and broken combined references still flag.
        $this->assertNotSame([], $readiness->optionIssues($combined('Turn left (D) None of the above')));
        $this->assertNotSame([], $readiness->optionIssues($combined('Both (A) and (C)'))); // refers to itself
        $this->assertNotSame([], $readiness->optionIssues($combined('Both (A) and (A)'))); // same option twice
        $this->assertNotSame([], $readiness->optionIssues($combined('Both (A) and (B) 595.'))); // stray number

        // Genuine duplicates still flag, exact or normalized.
        $duplicate = $combined('Red');
        $duplicate->option1 = 'Green';
        $duplicate->option2 = 'Red';
        $duplicate->option4 = 'Black';
        $this->assertNotSame([], $readiness->optionIssues($duplicate));
        $normalized = $combined('stop.');
        $normalized->option1 = 'Stop';
        $this->assertNotSame([], $readiness->optionIssues($normalized));
    }

    public function test_required_and_optional_images_are_separate_queues(): void
    {
        $readiness = app(ContentReadiness::class);
        $required = $this->question([
            'question' => 'What does this traffic sign indicate?',
            'category' => 'Road Signs', 'status' => 'Published',
        ]);
        $optional = $this->question([
            'question' => 'What does a red-bordered triangular road sign mean?',
            'category' => 'Road Signs', 'status' => 'Published',
        ]);
        $plain = $this->question(['status' => 'Published']);

        $this->assertSame('required', $readiness->imageRequirement($required));
        $this->assertSame('optional', $readiness->imageRequirement($optional));
        $this->assertSame('none', $readiness->imageRequirement($plain));
        // Legacy category spellings count as the same sign category;
        // the official pools' 'Traffic Signals' subject does not.
        foreach ([' road signs ', 'Road Sign', 'Traffic Signs'] as $category) {
            $this->assertSame('optional', $readiness->imageRequirement(new Question([
                'question' => 'What does a blue circular road sign mean?', 'category' => $category,
            ])), $category);
        }
        $this->assertSame('none', $readiness->imageRequirement(new Question([
            'question' => 'What does a triangular traffic sign indicate?', 'category' => 'Traffic Signals',
        ])));

        $counts = $readiness->summary();
        $this->assertSame(1, $counts['image_published']);
        $this->assertSame(1, $counts['image_optional_published']);
        $this->assertSame([$required->id], $readiness->query('image')->pluck('id')->all());
        $this->assertSame([$optional->id], $readiness->query('image_optional')->pluck('id')->all());

        // Only the required one blocks publishing.
        $this->assertNotSame([], $readiness->publishIssues($required));
        $this->assertSame([], $readiness->publishIssues($optional));
    }

    public function test_approval_workflow_publish_is_blocked_by_invalid_options_and_missing_diagram(): void
    {
        $workflow = app(ContentApprovalWorkflow::class);
        $approve = function (Question $question) use ($workflow) {
            $workflow->transition($question, 'in_review', null);
            $workflow->transition($question, 'approved', null);

            return $question;
        };

        $duplicate = $approve($this->question(['option2' => '(B) stop.']));
        try {
            $workflow->publish($duplicate, null);
            $this->fail('Duplicate options must block publishing.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('cannot be published yet', $e->errors()['status'][0]);
        }
        $this->assertSame('Draft', $duplicate->fresh()->status);

        $imageless = $approve($this->question([
            'question' => 'What does this traffic sign indicate?', 'category' => 'Road Signs',
        ]));
        try {
            $workflow->publish($imageless, null);
            $this->fail('A missing required diagram must block publishing.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('needs its sign/diagram image', $e->errors()['status'][0]);
        }
        $this->assertSame('Draft', $imageless->fresh()->status);

        // Optional illustration and combined options publish fine.
        $optional = $approve($this->question([
            'question' => 'What does a blue circular road sign mean?',
            'category' => 'Road Signs', 'option3' => 'Both (A) and (B)',
        ]));
        $workflow->publish($optional, null);
        $this->assertSame('Published', $optional->fresh()->status);
    }

    public function test_admin_form_cannot_publish_invalid_or_imageless_questions_but_can_draft_them(): void
    {
        $this->admin();
        $payload = [
            'question' => 'What should a driver do at a red light?',
            'option1' => 'Stop', 'option2' => 'stop.', 'option3' => 'Turn', 'option4' => 'Proceed',
            'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Easy',
            'explanation' => 'Stop at red.', 'status' => 'Published',
        ];
        // Normalized duplicate the exact-match form rules miss.
        $this->post(route('insertQuestion'), $payload)->assertSessionHasErrors('status');
        $this->assertSame(0, Question::count());

        $this->post(route('insertQuestion'), array_merge($payload, ['status' => 'Draft']))
            ->assertRedirect('/admin/questions');
        $draft = Question::sole();
        $this->assertSame('Draft', $draft->status);

        // Publishing that draft through the edit form is blocked too.
        $this->post(route('updateQuestion', $draft->id), $payload)->assertSessionHasErrors('status');
        $this->assertSame('Draft', $draft->fresh()->status);

        // A deictic sign question cannot publish without its diagram.
        $sign = array_merge($payload, [
            'question' => 'What does this traffic sign indicate?',
            'option2' => 'Wait', 'category' => 'Road Signs',
        ]);
        $this->post(route('insertQuestion'), $sign)->assertSessionHasErrors('status');
        $this->assertSame(1, Question::count());

        // The same category described in words publishes without one.
        $this->post(route('insertQuestion'), array_merge($sign, [
            'question' => 'What does a red octagonal STOP sign mean?',
        ]))->assertRedirect('/admin/questions');
        $this->assertSame('Published', Question::where('question', 'like', '%octagonal%')->sole()->status);
    }

    public function test_import_cannot_publish_invalid_or_imageless_rows(): void
    {
        $this->admin();
        $csv = implode("\n", [
            'question,option_a,option_b,option_c,option_d,correct_option,category,difficulty,explanation,status',
            'What does this traffic sign indicate?,Stop,Wait,Turn,Proceed,A,Road Signs,Easy,,Published',
            'Which are emergency vehicles?,Ambulance,Fire truck,Both (A) and (B),None,C,General,Easy,,Published',
        ])."\n";
        $file = UploadedFile::fake()->createWithContent('questions.csv', $csv);

        $this->post(route('questionImport.store'), ['question_file' => $file])
            ->assertSessionHasErrors('question_file');
        // The whole import is rejected while any row is invalid.
        $this->assertSame(0, Question::count());

        // Same rows with the imageless one as Draft import cleanly.
        $csv = implode("\n", [
            'question,option_a,option_b,option_c,option_d,correct_option,category,difficulty,explanation,status',
            'What does this traffic sign indicate?,Stop,Wait,Turn,Proceed,A,Road Signs,Easy,,Draft',
            'Which are emergency vehicles?,Ambulance,Fire truck,Both (A) and (B),None,C,General,Easy,,Published',
        ])."\n";
        $this->post(route('questionImport.store'), [
            'question_file' => UploadedFile::fake()->createWithContent('questions.csv', $csv),
        ])->assertRedirect(route('allQuestion'));
        $this->assertSame('Draft', Question::where('question', 'like', '%this traffic sign%')->sole()->status);
        $this->assertSame('Published', Question::where('question', 'like', '%emergency%')->sole()->status);
    }

    public function test_restoring_a_trashed_invalid_published_question_returns_it_as_draft(): void
    {
        $this->admin();
        // Legacy row: published before the safeguard existed.
        $question = $this->question(['status' => 'Published', 'option2' => 'Stop']);
        $question->delete();

        $this->patch(route('restoreQuestion', $question->id))->assertRedirect(route('questionTrash'));
        $this->assertSame('Draft', $question->fresh()->status);
        $this->assertNull($question->fresh()->deleted_at);
    }

    public function test_verification_progress_groups_by_category_and_source(): void
    {
        $readiness = app(ContentReadiness::class);
        $verified = $this->question(['status' => 'Published']);
        $verified->forceFill([
            'answer_verified_at' => now(), 'answer_verified_by' => 1,
            'answer_review_hash' => ContentReadiness::answerHash($verified),
        ])->saveQuietly();
        $this->question(['question' => 'What does a green light mean?', 'status' => 'Published']);
        $this->question([
            'question' => 'Official pool question?', 'category' => 'Traffic Signals',
            'status' => 'Published', 'source' => 'dotm-2082-83', 'licence_category' => 'B',
            'source_number' => 1,
        ]);
        // Archived rows are outside the progress scope.
        $this->question(['question' => 'Archived question?', 'status' => 'Archived']);

        $progress = $readiness->verificationProgress();
        $general = collect($progress['by_category'])->firstWhere('key', 'General');
        $this->assertSame(2, $general['total']);
        $this->assertSame(1, $general['verified']);
        $this->assertSame(50.0, $general['percent_verified']);
        $this->assertSame(2, $general['published']);
        $this->assertSame(1, $general['published_verified']);

        $official = collect($progress['by_source'])->firstWhere('key', 'dotm-2082-83 (B)');
        $this->assertSame(1, $official['total']);
        $this->assertSame(0, $official['verified']);
        $authored = collect($progress['by_source'])->firstWhere('key', 'Authored / no source');
        $this->assertSame(2, $authored['total']);
    }

    public function test_seeded_bank_has_no_published_option_or_required_image_defects(): void
    {
        // No Storage::fake here: faking the media disks leaks into
        // later seeder tests in the same run (RealContentSeederTest
        // seeds against the real test disks for the same reason).
        $this->seed(RealContentSeeder::class);

        $counts = app(ContentReadiness::class)->summary();
        // The 17 combined-option rows are valid; only A/K415's
        // genuine Red/Red duplicate remains, held as Draft.
        $this->assertSame(0, $counts['options_published']);
        $this->assertSame(1, $counts['options_draft']);
        $held = Question::where('source', 'dotm-2082-83')
            ->where('licence_category', 'A/K')->where('source_number', 415)->sole();
        $this->assertSame('Draft', $held->status);
        // Every required diagram is attached; the 16 authored Road
        // Signs text questions (8 EN + 8 NE) are optional only.
        $this->assertSame(0, $counts['image_published']);
        $this->assertSame(0, $counts['image_draft']);
        $this->assertSame(16, $counts['image_optional_published']);
        $this->assertSame(1116, $counts['published']);
        $this->assertSame(2, $counts['drafts']);
    }
}
