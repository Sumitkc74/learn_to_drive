<?php
namespace Tests\Feature;

use App\Models\Question;
use App\Services\QuestionBankAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Review 25 (4): stable bank key + live-only/outdated/duplicate audit (fixtures; live DB unavailable). */
class Review25QuestionBankAuditTest extends TestCase
{
    use RefreshDatabase;

    private function seeded(): array
    {
        return [
            ['question' => 'What does a red light mean?', 'options' => ['Stop', 'Go', 'Park', 'Speed'],
                'correct' => 'A', 'source' => 'dotm-2082-83', 'licence_category' => 'B', 'source_number' => 1],
            ['question' => 'Authored question?', 'options' => ['One', 'Two', 'Three', 'Four'],
                'correct' => 'B', 'source' => null, 'licence_category' => null, 'source_number' => null],
            ['question' => 'Missing seeded question?', 'options' => ['One', 'Two', 'Three', 'Four'],
                'correct' => 'C', 'source' => 'dotm-2082-83', 'licence_category' => 'B', 'source_number' => 2],
        ];
    }

    private function live(array $overrides = []): array
    {
        return array_merge(['id' => 1, 'question' => 'What does a red light mean?',
            'option1' => 'Stop', 'option2' => 'Go', 'option3' => 'Park', 'option4' => 'Speed',
            'correctOption' => 'A', 'status' => 'Published', 'source' => 'dotm-2082-83',
            'licence_category' => 'B', 'source_number' => 1, 'bank_key' => 'src:dotm-2082-83:B:1'],
            $overrides);
    }

    public function test_stable_key_source_based_and_content_ignores_option_order(): void
    {
        $this->assertSame('src:dotm-2082-83:B:1', QuestionBankAudit::stableKey($this->live()));
        $a = ['question' => 'Q?', 'options' => ['One', 'Two', 'Three', 'Four'], 'correct' => 'B'];
        $b = ['question' => 'q', 'options' => ['Two', 'One', 'Four', 'Three'], 'correct' => 'A'];
        $this->assertSame(QuestionBankAudit::stableKey($a), QuestionBankAudit::stableKey($b),
            'shuffled options with the same correct text keep the content key');
        $c = ['question' => 'Q?', 'options' => ['One', 'Two', 'Three', 'Four'], 'correct' => 'A'];
        $this->assertNotSame(QuestionBankAudit::stableKey($a), QuestionBankAudit::stableKey($c),
            'a different correct answer is different content');
    }

    public function test_audit_classifies_live_only_outdated_duplicates_and_missing(): void
    {
        $live = [
            $this->live(), // matched official
            // Authored seeded row, options shuffled by the seeder: matched by content.
            ['id' => 2, 'question' => 'Authored question?', 'option1' => 'Two', 'option2' => 'One',
                'option3' => 'Four', 'option4' => 'Three', 'correctOption' => 'A', 'status' => 'Published',
                'source' => null, 'licence_category' => null, 'source_number' => null, 'bank_key' => null],
            // Live-only row (the ~60): no seeded key, no seeded content.
            ['id' => 3, 'question' => 'Live only question?', 'option1' => 'One', 'option2' => 'Two',
                'option3' => 'Three', 'option4' => 'Four', 'correctOption' => 'A', 'status' => 'Published',
                'source' => null, 'licence_category' => null, 'source_number' => null, 'bank_key' => 'stale'],
            // Duplicate of the live-only row.
            ['id' => 4, 'question' => 'Live only question?', 'option1' => 'One', 'option2' => 'Two',
                'option3' => 'Three', 'option4' => 'Four', 'correctOption' => 'A', 'status' => 'Draft',
                'source' => null, 'licence_category' => null, 'source_number' => null, 'bank_key' => null],
        ];
        $report = app(QuestionBankAudit::class)->audit($live, $this->seeded());
        $this->assertSame(4, $report['counts']['live']);
        $this->assertSame(2, $report['counts']['matched']);
        $this->assertSame(2, $report['counts']['live_only']);
        $this->assertSame([3, 4], array_column($report['live_only'], 'id'));
        $this->assertSame(1, $report['counts']['seeded_missing']);
        $this->assertSame('src:dotm-2082-83:B:2', $report['seeded_missing'][0]['bank_key']);
        $this->assertSame(1, $report['counts']['duplicate_content_groups']);
        $this->assertSame([3, 4], $report['duplicate_content'][0]['ids']);
        $this->assertSame(2, $report['counts']['missing_bank_key']);
        $this->assertSame(1, $report['counts']['stale_bank_key']);

        // Same source key, drifted answer key: outdated, not live-only.
        $drifted = [$this->live(['correctOption' => 'B'])];
        $report = app(QuestionBankAudit::class)->audit($drifted, $this->seeded());
        $this->assertSame(1, $report['counts']['outdated']);
        $this->assertSame(0, $report['counts']['live_only']);
        $this->assertSame(['correct_answer'], $report['outdated'][0]['fields']);
    }

    public function test_seeded_manifest_covers_official_and_authored_bank(): void
    {
        $manifest = app(QuestionBankAudit::class)->seededManifest();
        // 1,000 official pool rows + authored EN/NE/sign rows.
        $this->assertGreaterThanOrEqual(1118, count($manifest));
        $official = array_filter($manifest, fn ($row) => ($row['source'] ?? null) === 'dotm-2082-83');
        $this->assertCount(1000, $official);
        $keys = array_map(fn ($row) => QuestionBankAudit::stableKey($row), $official);
        $this->assertCount(1000, array_unique($keys), 'official bank keys are unique per licence+number');
    }

    public function test_command_with_fixture_and_bank_key_backfill(): void
    {
        $question = Question::create(['question' => 'What does a red light mean?',
            'option1' => 'Stop', 'option2' => 'Go', 'option3' => 'Park', 'option4' => 'Speed',
            'correctOption' => 'A', 'status' => 'Published', 'category' => 'Signals', 'difficulty' => 'Easy',
            'source' => 'dotm-2082-83', 'licence_category' => 'B', 'source_number' => 1]);
        $this->assertSame('src:dotm-2082-83:B:1', $question->fresh()->bank_key,
            'saving derives the stable bank key');

        // Simulate a pre-migration row, then backfill via the command.
        DB::table('questions')->where('id', $question->id)->update(['bank_key' => null]);
        $fixture = tempnam(sys_get_temp_dir(), 'seeded-').'.json';
        file_put_contents($fixture, json_encode($this->seeded()));
        try {
            $this->artisan('questions:audit-bank', ['--seeded' => $fixture, '--backfill-keys' => true])
                ->assertSuccessful()
                ->expectsOutputToContain('1 matched')
                ->expectsOutputToContain('bank_key backfilled/updated on 1 question(s)');
        } finally {
            @unlink($fixture);
        }
        $this->assertSame('src:dotm-2082-83:B:1', $question->fresh()->bank_key);
        $this->assertSame('Published', $question->fresh()->status, 'audit never unpublishes');
    }
}
