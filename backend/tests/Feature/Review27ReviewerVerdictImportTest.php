<?php
namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Review Jan 1 2027 (Track B): reviewer-verdict import marks only
 * agree rows formally verified, dry-run by default; disputed rows
 * are never bulk-marked.
 */
class Review27ReviewerVerdictImportTest extends TestCase
{
    use RefreshDatabase;

    private function question(array $overrides = []): Question
    {
        return Question::create(array_merge([
            'question' => 'What does a red light mean?',
            'option1' => 'Stop', 'option2' => 'Go', 'option3' => 'Park',
            'option4' => 'Speed', 'correctOption' => 'A',
            'status' => 'Published', 'category' => 'Signals', 'difficulty' => 'Easy',
            'source' => 'dotm-2082-83', 'licence_category' => 'B', 'source_number' => 1,
        ], $overrides));
    }

    private function csv(array $lines): string
    {
        $path = tempnam(sys_get_temp_dir(), 'verdicts-').'.csv';
        file_put_contents($path, "licence_category,source_number,question,correct_option,key_verdict,wording_verdict,notes\n"
            .implode("\n", $lines)."\n");
        return $path;
    }

    public function test_dry_run_marks_nothing_and_apply_marks_only_agree(): void
    {
        $agree = $this->question();
        $disputed = $this->question(['question' => 'Disputed official key?',
            'source_number' => 2]);
        $unsure = $this->question(['question' => 'Unsure key?', 'source_number' => 3]);
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $csv = $this->csv([
            'B,1,"What does a red light mean?",A,agree,ok,',
            'B,2,"Disputed official key?",A,disagree,ok,official key wrong',
            'B,3,"Unsure key?",A,unsure,,',
        ]);
        try {
            $this->artisan('questions:import-reviewer-verdicts', ['file' => $csv])
                ->assertSuccessful()
                ->expectsOutputToContain('1 eligible agree, 2 disputed')
                ->expectsOutputToContain('Dry-run: nothing was marked verified');
            $this->assertNull($agree->fresh()->answer_verified_at);

            // Apply without provenance/actor is refused.
            $this->artisan('questions:import-reviewer-verdicts',
                ['file' => $csv, '--apply' => true])->assertFailed();
            $this->assertNull($agree->fresh()->answer_verified_at);

            $this->artisan('questions:import-reviewer-verdicts', [
                'file' => $csv, '--apply' => true,
                '--reviewer' => 'Aditya Sewa, independent, no AI',
                '--verified-by' => $admin->email,
            ])->assertSuccessful()
                ->expectsOutputToContain('Marked 1 question(s) formally verified');

            $agree->refresh();
            $this->assertNotNull($agree->answer_verified_at);
            $this->assertSame($admin->id, $agree->answer_verified_by);
            $this->assertNotEmpty($agree->answer_review_hash);
            $this->assertNull($disputed->fresh()->answer_verified_at,
                'disputed rows are never bulk-marked');
            $this->assertNull($unsure->fresh()->answer_verified_at);
            $log = AuditLog::where('event', 'question.reviewer_verdicts_imported')->first();
            $this->assertNotNull($log);
            $this->assertSame('Aditya Sewa, independent, no AI', $log->new_values['reviewer']);
            $this->assertSame(2, $log->new_values['disputed_not_marked']);
        } finally {
            @unlink($csv);
        }
    }

    public function test_drift_and_wording_dispute_are_skipped_not_verified(): void
    {
        $drifted = $this->question();
        $wording = $this->question(['question' => 'Awkward wording?', 'source_number' => 2]);
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $csv = $this->csv([
            // Verdict recorded against older wording/key: drift.
            'B,1,"What does a red light mean exactly?",B,agree,ok,',
            // Key agreed but wording judged unclear: not formal verification.
            'B,2,"Awkward wording?",A,agree,unclear,',
            // No such question.
            'B,999,"Missing?",A,agree,ok,',
        ]);
        try {
            $this->artisan('questions:import-reviewer-verdicts', [
                'file' => $csv, '--apply' => true,
                '--reviewer' => 'Reviewer', '--verified-by' => (string) $admin->id,
            ])->assertSuccessful()
                ->expectsOutputToContain('0 eligible agree, 1 disputed')
                ->expectsOutputToContain('wording drift since review');
            $this->assertNull($drifted->fresh()->answer_verified_at);
            $this->assertNull($wording->fresh()->answer_verified_at);
        } finally {
            @unlink($csv);
        }
    }

    public function test_official_key_disputed_derives_from_reviewer_note(): void
    {
        $disputed = $this->question(['explanation' =>
            'From the DoTM collection. Reviewer note: the official answer above is kept for the exam. An ammeter measures current.']);
        $plain = $this->question(['question' => 'Plain?', 'source_number' => 9,
            'explanation' => 'From the DoTM collection.']);
        $this->assertTrue($disputed->officialKeyDisputed());
        $this->assertFalse($plain->officialKeyDisputed());
    }
}
