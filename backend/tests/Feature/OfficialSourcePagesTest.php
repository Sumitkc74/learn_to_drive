<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Question;
use Database\Seeders\RealContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * source_page for the official DoTM 2082-83 pools: the physical PDF
 * page (1-indexed) of each question in the official English PDFs
 * (59 pages each; questions on physical pages 4-58, printed footer
 * page = physical - 3). Data comes from
 * database/seeders/data/official-source-pages.json, extracted and
 * exactly-once-verified per question number by
 * scripts/extract-official-source-pages.py.
 */
class OfficialSourcePagesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array<int, int>> */
    private function sourcePages(): array
    {
        $data = json_decode(
            file_get_contents(database_path('seeders/data/official-source-pages.json')),
            true
        );
        $this->assertSame('physical_pdf_page', $data['page_basis']);
        $this->assertSame(3, $data['printed_offset']);
        foreach (['A/K', 'B'] as $category) {
            $this->assertSame(59, $data['sources'][$category]['pdf_pages']);
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{64}$/',
                $data['sources'][$category]['sha256']
            );
        }

        return $data['pages'];
    }

    public function test_source_page_data_covers_500_per_category_in_range(): void
    {
        $pages = $this->sourcePages();

        // Spot checks read directly from the PDFs: Q1 opens printed
        // page 1 (physical 4) and Q499/Q500 close printed page 55
        // (physical 58) in both documents; section-start questions
        // match the contents page (printed + 3); A/K 277 is on
        // printed page 32 (physical 35), B 277 on physical 31.
        $spots = [
            'A/K' => [1 => 4, 131 => 20, 221 => 30, 277 => 35, 301 => 38,
                331 => 41, 391 => 47, 499 => 58, 500 => 58],
            'B' => [1 => 4, 131 => 18, 221 => 27, 277 => 31, 301 => 35,
                331 => 38, 391 => 45, 499 => 58, 500 => 58],
        ];
        foreach (['A/K', 'B'] as $category) {
            $this->assertCount(500, $pages[$category], "Category $category");
            foreach ($pages[$category] as $index => $page) {
                $this->assertIsInt($page);
                $this->assertGreaterThanOrEqual(4, $page, "$category Q".($index + 1));
                $this->assertLessThanOrEqual(58, $page, "$category Q".($index + 1));
                if ($index > 0) {
                    $this->assertGreaterThanOrEqual(
                        $pages[$category][$index - 1],
                        $page,
                        "$category pages must not decrease at Q".($index + 1)
                    );
                }
            }
            foreach ($spots[$category] as $number => $page) {
                $this->assertSame($page, $pages[$category][$number - 1],
                    "$category Q$number physical page");
            }
        }
    }

    public function test_seeded_official_questions_all_carry_source_page(): void
    {
        $this->seed(RealContentSeeder::class);
        $pages = $this->sourcePages();

        $pool = Question::where('source', 'dotm-2082-83');
        $this->assertSame(1000, (clone $pool)->count());
        $this->assertSame(0, (clone $pool)->whereNull('source_page')->count());
        $this->assertSame(4, (int) (clone $pool)->min('source_page'));
        $this->assertSame(58, (int) (clone $pool)->max('source_page'));

        // Every seeded row matches the extracted data for its number.
        foreach ((clone $pool)->get() as $question) {
            $this->assertSame(
                $pages[$question->licence_category][$question->source_number - 1],
                (int) $question->source_page,
                "{$question->licence_category} Q{$question->source_number}"
            );
        }
    }

    public function test_reseed_backfills_a_missing_source_page(): void
    {
        $this->seed(RealContentSeeder::class);
        $question = Question::where('source', 'dotm-2082-83')
            ->where('licence_category', 'A/K')->where('source_number', 277)->sole();
        $this->assertSame(35, (int) $question->source_page);

        // Simulate a row seeded before source pages existed.
        $question->forceFill(['source_page' => null])->saveQuietly();
        AppSetting::updateOrCreate(
            ['key' => 'real_content_version'],
            ['value' => (string) (RealContentSeeder::VERSION - 1)]
        );
        $this->seed(RealContentSeeder::class);

        $this->assertSame(35, (int) $question->fresh()->source_page);
        $this->assertSame(1000, Question::where('source', 'dotm-2082-83')->count());
    }
}
