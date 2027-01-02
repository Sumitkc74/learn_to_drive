<?php
namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Review Jan 1 2027 (Track B): questions:audit-bank --csv export audit. */
class Review27QuestionAuditCsvTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_export_audited_against_seeded_fixture_without_db_rows(): void
    {
        $seeded = tempnam(sys_get_temp_dir(), 'seeded-').'.json';
        file_put_contents($seeded, json_encode([
            ['question' => 'Seeded question?', 'options' => ['One', 'Two', 'Three', 'Four'],
                'correct' => 'A', 'source' => 'dotm-2082-83',
                'licence_category' => 'B', 'source_number' => 1],
        ]));
        $csv = tempnam(sys_get_temp_dir(), 'export-').'.csv';
        file_put_contents($csv, "\u{FEFF}question,option_a,option_b,option_c,option_d,correct_option,category,difficulty,explanation,status\n"
            ."\"Seeded question?\",Two,One,Three,Four,B,General,Easy,,Published\n"
            ."\"Live only question?\",One,Two,Three,Four,A,General,Easy,,Published\n"
            ."\"Live only draft?\",One,Two,Three,Four,A,General,Easy,,Draft\n");
        try {
            // Shuffled options with the same correct text still match
            // the seeded row by content; the other two are live-only.
            $this->artisan('questions:audit-bank', ['--csv' => $csv, '--seeded' => $seeded])
                ->assertSuccessful()
                ->expectsOutputToContain('3 live, 1 seeded, 1 matched, 2 live-only')
                ->expectsOutputToContain('Live-only by status: Published 1, Draft 1')
                ->expectsOutputToContain('Read-only audit: no rows were changed');
            $this->artisan('questions:audit-bank', ['--csv' => '/nonexistent.csv'])
                ->assertFailed();
        } finally {
            @unlink($seeded);
            @unlink($csv);
        }
    }
}
