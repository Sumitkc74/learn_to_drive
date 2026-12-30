<?php

namespace Tests\Feature;

use App\Models\{DrivingSchool, LearnerPracticeAttempt, Question, TrafficSign, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChecklistVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function question(array $overrides = []): Question
    {
        return Question::create($overrides + [
            'question' => 'Which action is safe? '.uniqid(),
            'option1' => 'Stop', 'option2' => 'Rush', 'option3' => 'Ignore', 'option4' => 'Speed',
            'correctOption' => 'A', 'explanation' => 'Stop is safe.',
            'status' => 'Published', 'category' => 'General', 'difficulty' => 'Easy', 'language' => 'en',
        ]);
    }

    public function test_official_pool_data_has_no_fragments_or_artifacts(): void
    {
        $rows = json_decode(file_get_contents(database_path('seeders/data/official-pools.json')), true);
        $this->assertCount(1000, $rows);
        $duplicateOptions = [];
        foreach ($rows as $row) {
            $id = $row['licence_category'].':'.$row['number'];
            $this->assertGreaterThanOrEqual(15, mb_strlen(trim($row['question'])), $id);
            $this->assertDoesNotMatchRegularExpression('/^[a-z]/u', trim($row['question']), $id);
            $this->assertDoesNotMatchRegularExpression('/Q\.?No?\.|Correct (?:Question|Answer)/',
                $row['question'].' '.implode(' ', $row['options']), $id);
            if (count(array_unique($row['options'])) !== 4) {
                $duplicateOptions[] = $id;
            }
            $this->assertContains($row['correct'], ['A', 'B', 'C', 'D'], $id);
        }
        // A/K415's options in the official DoTM PDF itself are
        // Green/Red/Red/Black (checked 2026-12-25), so the seeder
        // holds it Draft and it is never served. The raw pool keeps
        // the PDF wording; inventing a fourth option would falsify
        // the official question. Exactly this one row may duplicate.
        $this->assertSame(['A/K:415'], $duplicateOptions);
    }

    public function test_practice_session_avoids_duplicate_questions(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        foreach (range(1, 3) as $i) {
            $this->question(['question' => 'What is the function of the accelerator?']);
        }
        foreach (range(1, 6) as $i) {
            $this->question(['question' => "Unique safety question number $i?"]);
        }
        $this->actingAs($user)->post(route('learn.practice.start'), ['count' => 5]);
        $attempt = LearnerPracticeAttempt::sole();
        $texts = array_column($attempt->questions, 'text');
        $this->assertSame($texts, array_values(array_unique($texts)));
    }

    public function test_expired_mock_is_graded_from_saved_draft(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $q = $this->question();
        $attempt = LearnerPracticeAttempt::create([
            'user_id' => $user->id, 'mode' => 'mock',
            'questions' => [['id' => $q->id, 'text' => $q->question,
                'options' => ['A' => 'Stop', 'B' => 'Rush', 'C' => 'Ignore', 'D' => 'Speed'],
                'correct' => 'A', 'explanation' => 'Stop is safe.', 'image_url' => null]],
            'answers' => [$q->id => 'A'],
            'expires_at' => now()->subMinute(),
        ]);
        $this->actingAs($user)->get(route('learn.practice.attempt', $attempt))->assertOk();
        $attempt->refresh();
        $this->assertNotNull($attempt->completed_at);
        $this->assertSame(1, (int) $attempt->score);
    }

    public function test_agenda_label_and_school_location_price_filters(): void
    {
        $this->makePartner(DrivingSchool::create(['name' => 'Alpha School', 'address' => 'Chabahil, Kathmandu',
            'status' => 'Approved', 'booking_mode' => 'practice', 'package_14_price_paisa' => 800000]));
        $this->makePartner(DrivingSchool::create(['name' => 'Beta School', 'address' => 'Baneshwor, Kathmandu',
            'status' => 'Approved', 'booking_mode' => 'practice', 'package_14_price_paisa' => 1500000]));
        $this->get(route('learn.schools', ['location' => 'Chabahil']))
            ->assertOk()->assertSee('Alpha School')->assertDontSee('Beta School');
        $this->get(route('learn.schools', ['min_price' => 10000]))
            ->assertOk()->assertSee('Beta School')->assertDontSee('Alpha School');
        $this->get(route('learn.lessons', ['view' => 'calendar']))
            ->assertOk()->assertSee('Agenda');
    }

    public function test_library_search_ranks_exact_title_first(): void
    {
        TrafficSign::create(['name' => 'No stopping ahead', 'description' => 'x', 'nepaliSignName' => 'x', 'image' => '']);
        TrafficSign::create(['name' => 'Stop', 'description' => 'x', 'nepaliSignName' => 'x', 'image' => '']);
        $response = $this->get(route('learn.library.search', ['q' => 'Stop']))->assertOk();
        $this->assertLessThan(
            strpos($response->getContent(), 'No stopping ahead'),
            strpos($response->getContent(), '>Stop<') ?: strpos($response->getContent(), 'Stop'));
    }

    public function test_practice_page_modes_and_mock_criteria(): void
    {
        $this->question();
        $this->get(route('learn.practice'))->assertOk()
            ->assertSee('Regular practice')
            ->assertSee('Mock examination')
            ->assertSee('Traffic sign flashcards')
            ->assertSee('Pass mark 60% (15 of 25)')
            ->assertSee('This is a study mock, not the official exam.')
            ->assertSee('All categories mixes both official pools with app-written general questions.')
            ->assertSee('excludes the other category');
    }

    public function test_mock_result_shows_pass_and_fail_verdict_at_sixty_percent(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $questions = collect(range(1, 25))->map(fn ($i) => [
            'id' => $i, 'text' => "Question $i?",
            'options' => ['A' => 'Stop', 'B' => 'Rush', 'C' => 'Ignore', 'D' => 'Speed'],
            'correct' => 'A', 'explanation' => 'Stop is safe.', 'image_url' => null,
        ])->all();
        $answers = collect(range(1, 25))->mapWithKeys(fn ($i) => [$i => 'A'])->all();

        $pass = LearnerPracticeAttempt::create([
            'user_id' => $user->id, 'mode' => 'mock', 'questions' => $questions,
            'answers' => $answers, 'score' => 15,
            'completed_at' => now(), 'expires_at' => now()->addMinutes(30),
        ]);
        $this->actingAs($user)->get(route('learn.practice.attempt', $pass))->assertOk()
            ->assertSee('Mock result: Pass. You scored 15 of 25 (60%). The pass mark is 60% (15 of 25).')
            ->assertSee('This is a study mock, not an official result.');

        $fail = LearnerPracticeAttempt::create([
            'user_id' => $user->id, 'mode' => 'mock', 'questions' => $questions,
            'answers' => $answers, 'score' => 14,
            'completed_at' => now(), 'expires_at' => now()->addMinutes(30),
        ]);
        $this->actingAs($user)->get(route('learn.practice.attempt', $fail))->assertOk()
            ->assertSee('Mock result: Not yet. You scored 14 of 25 (56%). The pass mark is 60% (15 of 25).');
    }
}
